<?php

namespace MM\Meros\Crm\Tests\Unit;

use Illuminate\Database\Capsule\Manager as Capsule;
use MM\Meros\Contracts\Features\Integrations\Concerns\QueriesExternalRecords;
use MM\Meros\Contracts\Features\Data\DataContainer;
use MM\Meros\Contracts\Features\Integrations\Integration;
use MM\Meros\Contracts\Features\Integrations\Interfaces\CRM;
use MM\Meros\Contracts\Features\Integrations\Interfaces\ExternalRecords;
use MM\Meros\Contracts\Features\Integrations\ResolvesLookupOptions;
use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Admin\SettingsField;
use MM\Meros\Crm\App\Integrations\Salesforce;
use MM\Meros\Crm\App\Components\Fields\SalesforceLookup;
use MM\Meros\Crm\Facades\Salesforce as SalesforceFacade;
use MM\Meros\App\Components\Fields\Checkbox;
use MM\Meros\App\Components\Fields\Repeater;
use MM\Meros\App\Components\Fields\Text;
use MM\Meros\App\Components\Fields\Url;
use MM\Meros\Facades\Support\Registers;
use MM\Meros\Facades\Components\Fields as FieldsFacade;
use MM\Meros\Registers\Admin\Settings;
use MM\Meros\Registers\Components\Fields;
use MM\Meros\Support\Registers as RegistersRegistry;
use MM\Meros\Testing\FeatureProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CRMIntegrationTest extends TestCase {
    protected function setUp(): void {
        require_once dirname(__DIR__) . '/Support/SalesforceFlowTestFixtures.php';
    }

    public function testSalesforceConfigureRegistersCustomSettings(): void {
        Registers::swap(new RegistersRegistry());
        new Settings();
        $fields = new Fields();
        FieldsFacade::swap($fields);
        $provider = new FeatureProvider(__DIR__);
        foreach ([Text::class, Url::class, Repeater::class, Checkbox::class] as $field) {
            $fields->checkout($provider)->register($field);
        }

        $integration = \integration([]);
        $integration->setProvider($provider);
        $settings = (new ReflectionProperty(Integration::class, 'settings'))->getValue($integration);
        $settings->setProvider($provider);
        (new ReflectionProperty(DataContainer::class, 'itemClass'))->setValue($settings, Setting::class);
        (new ReflectionMethod(Salesforce::class, 'configure'))->invoke($integration);

        self::assertSame(['base_url', 'sf_invokable_flows'], array_map(fn (Setting $setting) => $setting->getName(), $settings->getItems()));
        self::assertSame('url', $settings->getItems()[0]->getField()->getType());
        self::assertSame('repeater', $settings->getItems()[1]->getField()->getType());
    }

    public function testSalesforceRegistersConnectionFieldsBeforeOperations(): void {
        $integration = \integration([]);
        (new ReflectionProperty(Integration::class, 'environments'))->setValue($integration, ['production' => 'Production']);
        (new ReflectionProperty(Integration::class, 'currentEnvironmentSettingName'))->setValue($integration, 'test_salesforce_current_environment');
        $settings = (new ReflectionProperty(Integration::class, 'settings'))->getValue($integration);
        $GLOBALS['filters']['admin_init'] = [];
        foreach ([
            'test_salesforce_current_environment',
            'base_url_production',
            'sf_invokable_flows_production',
            'queryable_objects_production',
            'client_id_production',
            'client_secret_production',
        ] as $name) {
            $setting = (new ReflectionClass(Setting::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty(\MM\Meros\Contracts\Features\Data\DataItem::class, 'name'))->setValue($setting, $name);
            (new ReflectionMethod(\MM\Meros\Contracts\Feature::class, 'identifier'))->invoke($setting, 'name', 'snake');
            (new ReflectionProperty(Setting::class, 'settingsField'))->setValue($setting, SettingsField::make($setting));
            $settings->__pushItem($setting);
        }

        (new ReflectionMethod(Integration::class, 'applySettingsOrder'))->invoke($integration);
        $callbacks = $GLOBALS['filters']['admin_init'][10];
        $names = array_map(function (array $callback): string {
            $setting = (new ReflectionProperty(SettingsField::class, 'setting'))->getValue($callback[0]);
            return $setting->getName();
        }, array_values($callbacks));
        self::assertSame([
            'test_salesforce_current_environment',
            'base_url_production',
            'client_id_production',
            'client_secret_production',
            'sf_invokable_flows_production',
            'queryable_objects_production',
        ], $names);
    }

    public function testSalesforceUsesSharedObjectSelectionAndRecordOperations(): void {
        $integration = \integration([
            [200, '{"records":[{"Id":"id-1"}]}'],
            [201, '{"id":"id-2","success":true}'],
            [204, ''],
        ]);
        self::assertInstanceOf(CRM::class, $integration);
        self::assertInstanceOf(ExternalRecords::class, $integration);
        self::assertSame(['Contact' => 'Contact', 'Invoice__c' => 'Invoice__c'], $integration->getQueryableObjectsList());
        self::assertSame([['name' => 'Email']], $integration->objectFields('subscriber')->get(false));
        self::assertNull($integration->queryableObject('missing')->get());
        self::assertNull($integration->find('QueryableObject', 'missing'));
        self::assertSame([['Id' => 'id-1']], $integration->subscribers()->where('Email', 'a@example.test')->get(false));
        self::assertSame('id-2', $integration->contacts()->create(['Email' => 'a@example.test'])->id);
        self::assertTrue($integration->record('Contact', 'id-1')->update(['Email' => 'b@example.test']));
        self::assertCount(3, $integration->client->requests);
        self::assertStringContainsString('Email', $integration->client->requests[0]['payload']['q']);

        try {
            $integration->unknown()->update(['Email' => 'c@example.test']);
            self::fail('Unknown selectors must fail explicitly.');
        } catch (\BadMethodCallException) {
        }
        self::assertCount(3, $integration->client->requests);
        self::assertNotEmpty($integration->errors);
    }

    public function testSalesforceLookupUsesExternalQueriesAndFind(): void {
        $integration = \integration([
            [200, '{"records":[{"Id":"id-1","Name":"Ada"}]}'],
            [200, '{"Id":"id-1","Name":"Ada"}'],
        ]);
        self::assertInstanceOf(ResolvesLookupOptions::class, $integration);
        self::assertInstanceOf(CRM::class, $integration);
        SalesforceFacade::swap($integration);

        try {
            $lookup = (new ReflectionClass(SalesforceLookup::class))->newInstanceWithoutConstructor();
            $lookup->model(SalesforceFacade::class);
            $lookup->key('Id');
            $lookup->labelledBy('Name');
            $lookup->limit(5);

            self::assertSame(['id-1' => 'Ada'], $lookup->resolve('Ada'));
            self::assertStringContainsString("FROM Contact WHERE Name LIKE '%Ada%' LIMIT 5", $integration->client->requests[0]['payload']['q']);
            self::assertSame('Ada', SalesforceFacade::find('contact', 'id-1')->Name);
            self::assertStringContainsString('/sobjects/Contact/id-1', $integration->client->requests[1]['url']);
        } finally {
            SalesforceFacade::clearResolvedInstance();
        }
    }

    public function testSalesforceQueriesLoadConnectionsOnlyWhenExecuted(): void {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $database = $capsule->getConnection();
        $database->enableQueryLog();

        $fixture = \integration([]);
        $salesforce = (new ReflectionClass(UnconnectedSalesforce::class))->newInstanceWithoutConstructor();
        foreach (['settings', 'merosSettings', 'name', 'enabled'] as $name) {
            $property = new ReflectionProperty(Integration::class, $name);
            $property->setValue($salesforce, $property->getValue($fixture));
        }
        (new ReflectionMethod(Integration::class, 'identifier'))->invoke($salesforce, 'name', 'snake');

        $query = $salesforce->contacts()->where('Email', 'a@example.test');
        self::assertSame([], $database->getQueryLog());
        self::assertNull($query->get());
        self::assertSame('OAuth connection table missing', $salesforce->errors[0]);
        self::assertSame('Salesforce integration not ready', $salesforce->errors[1]);
    }

    public function testAnotherCRMUsesTheSameFluentContract(): void {
        $salesforce = \integration([]);
        $integration = (new ReflectionClass(ExampleCRM::class))->newInstanceWithoutConstructor();
        foreach (['settings', 'merosSettings', 'name', 'enabled'] as $name) {
            $property = new ReflectionProperty(Integration::class, $name);
            $property->setValue($integration, $property->getValue($salesforce));
        }
        (new ReflectionMethod(Integration::class, 'identifier'))->invoke($integration, 'name', 'snake');

        self::assertSame('crm', $integration->getCategory());
        self::assertSame([['name' => 'Email']], $integration->objectFields('subscriber')->get(false));
        self::assertSame('Contact', $integration->records('contacts')->where('Email', 'a')->limit(10)->get(false)[0]['object']);
        self::assertSame(['Email' => 'a'], (array) $integration->contacts()->create(['Email' => 'a']));
        self::assertTrue($integration->record('Contact', 'id-1')->update(['Email' => 'b']));
        self::assertSame(['object' => 'Contact'], $integration->records('Contact')->first(false));

        $settings = (new ReflectionProperty(Integration::class, 'settings'))->getValue($integration);
        (new ReflectionProperty(DataContainer::class, 'cachedValue'))->setValue($settings, [
            'queryable_objects_default' => [
                ['object_name' => 'Contact', 'object_nickname' => 'Subscriber Profile', 'object_fields' => 'All'],
            ],
        ]);
        self::assertSame([['object' => 'SubscriberProfile']], $integration->subscriberProfiles()->get(false));
    }

    public function testExternalRecordsCanBeUsedWithoutTheCRMCategory(): void {
        $salesforce = \integration([]);
        $integration = (new ReflectionClass(ExampleExternalRecords::class))->newInstanceWithoutConstructor();
        foreach (['settings', 'merosSettings', 'name', 'enabled'] as $name) {
            $property = new ReflectionProperty(Integration::class, $name);
            $property->setValue($integration, $property->getValue($salesforce));
        }
        (new ReflectionMethod(Integration::class, 'identifier'))->invoke($integration, 'name', 'snake');

        self::assertInstanceOf(ExternalRecords::class, $integration);
        self::assertNotInstanceOf(CRM::class, $integration);
        self::assertSame('general', $integration->getCategory());
        self::assertSame([['object' => 'Contact']], $integration->records('Contact')->get(false));
        self::assertSame(['Email' => 'a'], (array) $integration->records('Contact')->create(['Email' => 'a']));
        self::assertTrue($integration->record('Contact', 'id-1')->update(['Email' => 'b']));
    }

    public function testQueriesKeepTheirOwnSelectionsAndFilters(): void {
        $integration = \integration([
            [200, '{"records":[{"Id":"first"}]}'],
            [200, '{"records":[{"Id":"second"}]}'],
        ]);
        $contacts = $integration->records('Contact')->where('Email', 'first@example.test')->limit(1);
        $invoices = $integration->records('Invoice__c')->where('Name', 'second');

        self::assertSame([['Id' => 'first']], $contacts->get(false));
        self::assertSame([['Id' => 'second']], $invoices->get(false));
        self::assertStringContainsString("FROM Contact WHERE Email = 'first@example.test' LIMIT 1", $integration->client->requests[0]['payload']['q']);
        self::assertStringContainsString("FROM Invoice__c WHERE Name = 'second'", $integration->client->requests[1]['payload']['q']);
    }

    public function testFirstOnSelectedRecordUsesThatRecord(): void {
        $integration = \integration([[200, '{"Id":"selected"}']]);
        self::assertSame(['Id' => 'selected'], $integration->record('Contact', 'selected')->first(false));
        self::assertStringContainsString('/sobjects/Contact/selected', $integration->client->requests[0]['url']);
    }

    public function testSalesforceRetriesWithTheRefreshedToken(): void {
        $integration = \integration([
            [401, '[{"errorCode":"INVALID_SESSION_ID"}]'],
            [200, '{"records":[{"Id":"id-1"}]}'],
        ]);
        self::assertSame([['Id' => 'id-1']], $integration->records('Contact')->get(false));
        self::assertSame('old-token', $integration->failedAccessToken);
        self::assertSame('Bearer old-token', $integration->client->requests[0]['headers']['Authorization']);
        self::assertSame('Bearer new-token', $integration->client->requests[1]['headers']['Authorization']);
        self::assertSame(1, $integration->refreshes);
    }

    public function testObjectDiscoveryWorksWithoutConfiguredObjects(): void {
        $integration = \integration([[200, '{"sobjects":[{"name":"Contact"}]}']]);
        $settings = (new ReflectionProperty(Integration::class, 'settings'))->getValue($integration);
        (new ReflectionProperty(DataContainer::class, 'cachedValue'))->setValue($settings, ['queryable_objects_default' => null]);
        self::assertSame([['name' => 'Contact']], $integration->objects()->get(false));
    }

    public function testProviderMustReturnArraysWhenCollectionIsDisabled(): void {
        $salesforce = \integration([]);
        $integration = (new ReflectionClass(InvalidResultCRM::class))->newInstanceWithoutConstructor();
        foreach (['settings', 'merosSettings', 'name', 'enabled'] as $name) {
            $property = new ReflectionProperty(Integration::class, $name);
            $property->setValue($integration, $property->getValue($salesforce));
        }
        (new ReflectionMethod(Integration::class, 'identifier'))->invoke($integration, 'name', 'snake');
        $this->expectException(\UnexpectedValueException::class);
        $integration->records('Contact')->first();
    }
}

class UnconnectedSalesforce extends Salesforce {
    public array $errors = [];

    protected function logError(string $title, string $message = '', ?int $code = null): void {
        $this->errors[] = $title;
    }
}

class ExampleExternalRecords extends Integration implements ExternalRecords {
    use QueriesExternalRecords;

    /**
     * @param string $objectName
     * @return array|null
     */
    protected function loadExternalObjectFields(string $objectName): ?array {
        return [];
    }

    /**
     * @param array $query
     * @param bool|array $collect
     * @return object|array|null
     */
    protected function getExternalRecords(array $query, bool|array $collect): object|array|null {
        $records = [['object' => $query['object']]];
        return $collect === false ? $records : collect($records);
    }

    /**
     * @param array $query
     * @param array $data
     * @return object|null
     */
    protected function createExternalRecord(array $query, array $data): ?object {
        return (object) $data;
    }

    /**
     * @param array $query
     * @param array $data
     * @return bool
     */
    protected function updateExternalRecord(array $query, array $data): bool {
        return $query['recordId'] !== null;
    }
}

class ExampleCRM extends ExampleExternalRecords implements CRM {}

class InvalidResultCRM extends ExampleCRM {
    /**
     * @param array $query
     * @param bool|array $collect
     * @return object|array|null
     */
    protected function getExternalRecords(array $query, bool|array $collect): object|array|null {
        return (object) ['Id' => 'invalid'];
    }
}
