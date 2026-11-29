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
use MM\Meros\Contracts\Features\Components\FieldGroup;
use MM\Meros\Contracts\Features\Components\FieldRow;
use MM\Meros\Contracts\Features\Content\Interfaces\FormHost;
use MM\Meros\Crm\App\Integrations\Salesforce;
use MM\Meros\Crm\App\Components\Fields\SalesforceLookup;
use MM\Meros\Facades\Integrations as IntegrationsFacade;
use MM\Meros\Facades\Support\Ajax;
use MM\Meros\Registers\Data\Integrations as IntegrationsRegister;
use MM\Meros\App\Components\Fields\Checkbox;
use MM\Meros\App\Components\Fields\Lookup;
use MM\Meros\App\Components\Fields\PostsLookup;
use MM\Meros\App\Components\Fields\Repeater;
use MM\Meros\App\Components\Fields\Select;
use MM\Meros\App\Components\Fields\Text;
use MM\Meros\App\Components\Fields\Url;
use MM\Meros\App\Models\Post;
use MM\Meros\Facades\Support\Registers;
use MM\Meros\Facades\Components\Fields as FieldsFacade;
use MM\Meros\Facades\Components\Forms as FormsFacade;
use MM\Meros\Registers\Admin\Settings;
use MM\Meros\Registers\Components\Fields;
use MM\Meros\Registers\Components\Forms;
use MM\Meros\Support\FormBuilder;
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
        $register = $this->createMock(IntegrationsRegister::class);
        $register->expects(self::exactly(2))->method('connect')->with('salesforce')->willReturn($integration);
        IntegrationsFacade::swap($register);
        Ajax::swap(new class {
            public function getUrl(): string { return '/ajax'; }
            public function getActionNonce(string $action): string { return 'nonce'; }
        });

        try {
            $lookup = SalesforceLookup::__make_from_registered(new FeatureProvider(__DIR__), [
                'object' => 'subscriber',
                'filters' => [['field' => 'Email', 'operator' => '=', 'value' => 'ada@example.test']],
                'limit' => 5,
            ]);

            self::assertSame(['id-1' => 'Ada'], $lookup->resolve('Ada'));
            self::assertStringContainsString("Email = 'ada@example.test'", $integration->client->requests[0]['payload']['q']);
            self::assertStringContainsString("Name LIKE '%Ada%' LIMIT 5", $integration->client->requests[0]['payload']['q']);
            $lookup->default('id-1');
            $options = (new ReflectionProperty(\MM\Meros\App\Components\Fields\Select::class, 'options'))->getValue($lookup);
            self::assertSame('Ada', $options['id-1']);
            self::assertStringContainsString('/sobjects/Contact/id-1', $integration->client->requests[1]['url']);
        } finally {
            IntegrationsFacade::clearResolvedInstance();
            Ajax::clearResolvedInstance();
        }
    }

    public function testSalesforceLookupReportsQueryFailures(): void {
        $integration = \integration([]);
        $register = $this->createMock(IntegrationsRegister::class);
        $register->method('connect')->with('salesforce')->willReturn($integration);
        IntegrationsFacade::swap($register);

        try {
            $lookup = (new ReflectionClass(SalesforceLookup::class))->newInstanceWithoutConstructor();
            (new ReflectionMethod(SalesforceLookup::class, 'configure'))->invoke($lookup);
            $lookup->object('unknown');
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Lookup query failed to retrieve options.');
            $lookup->resolve('Ada');
        } finally {
            IntegrationsFacade::clearResolvedInstance();
        }
    }

    public function testSalesforceLookupHydratesStoredDefault(): void {
        $integration = \integration([[200, '{"Id":"id-1","Name":"Ada"}']]);
        $register = $this->createMock(IntegrationsRegister::class);
        $register->expects(self::once())->method('connect')->with('salesforce')->willReturn($integration);
        IntegrationsFacade::swap($register);
        Ajax::swap(new class {
            public function getUrl(): string { return '/ajax'; }
            public function getActionNonce(string $action): string { return 'nonce'; }
        });

        try {
            $lookup = SalesforceLookup::__make_from_registered(new FeatureProvider(__DIR__), [
                'object' => 'subscriber',
                'defaultValue' => 'id-1',
            ]);
            $options = (new ReflectionProperty(Select::class, 'options'))->getValue($lookup);
            self::assertSame('Ada', $options['id-1']);
            self::assertStringContainsString('/sobjects/Contact/id-1', $integration->client->requests[0]['url']);
        } finally {
            IntegrationsFacade::clearResolvedInstance();
            Ajax::clearResolvedInstance();
        }
    }

    public function testSalesforceLookupBuilderLoadsQueryableObjects(): void {
        $integration = \integration([]);
        $register = $this->createMock(IntegrationsRegister::class);
        $register->expects(self::once())->method('connect')->with('salesforce')->willReturn($integration);
        IntegrationsFacade::swap($register);
        Registers::swap(new RegistersRegistry());
        $fields = new Fields();
        FieldsFacade::swap($fields);
        $provider = new FeatureProvider(__DIR__);
        foreach ([Text::class, Select::class, Repeater::class] as $field) {
            $fields->checkout($provider)->register($field);
        }

        try {
            $group = FieldGroup::__make($provider);
            (new ReflectionMethod(SalesforceLookup::class, 'addBuilderControls'))->invoke(null, $group);
            $objectField = current(array_filter($group->getFields(), fn ($field) => $field->getName() === 'object'));
            self::assertInstanceOf(Select::class, $objectField);
            $options = (new ReflectionProperty(Select::class, 'options'))->getValue($objectField);
            self::assertSame(['Contact' => 'Contact', 'Invoice__c' => 'Invoice__c'], $options);
        } finally {
            IntegrationsFacade::clearResolvedInstance();
            FieldsFacade::clearResolvedInstance();
            Registers::clearResolvedInstance();
        }
    }

    public function testSalesforceLookupFieldTypesRoundTripThroughForms(): void {
        Registers::swap(new RegistersRegistry());
        $fields = new Fields();
        FieldsFacade::swap($fields);
        FormsFacade::swap(new Forms());
        Ajax::swap(new class {
            public function getUrl(): string { return '/ajax'; }
            public function getActionNonce(string $action): string { return 'nonce'; }
        });
        $provider = new FeatureProvider(__DIR__);
        $fields->checkout($provider)->register(SalesforceLookup::class, 'lookup_salesforce');

        try {
            $field = $fields->checkout($provider)->makeFrom('lookup_salesforce', ['name' => 'contact']);
            $definition = $field->toStorageArray();
            self::assertSame('lookup_salesforce', $definition['type']);
            $row = FieldRow::make($provider, [$definition]);
            self::assertInstanceOf(SalesforceLookup::class, $row->getFields()[0]);

            $host = $this->createMock(FormHost::class);
            $host->method('getProvider')->willReturn($provider);
            $host->method('getFormSettings')->willReturn([]);
            $host->method('hasFormTemplate')->willReturn(false);
            $post = new Post();
            $post->ID = 123;
            $post->post_type = 'form-template';
            $post->post_title = 'Example';
            $post->post_content = '';
            $builder = new FormBuilder($host);
            $form = $builder->makeFormInstance($post, [
                ['fields' => [$definition]],
            ], useStoredRows: false);
            self::assertInstanceOf(SalesforceLookup::class, $form->getFields()[0]);
            self::assertSame('lookup_salesforce', $form->getFields()[0]->getType());
        } finally {
            Ajax::clearResolvedInstance();
            FormsFacade::clearResolvedInstance();
            FieldsFacade::clearResolvedInstance();
            Registers::clearResolvedInstance();
        }
    }

    public function testMultipleAndDynamicLookupDefaults(): void {
        $integration = \integration([[200, '{"Id":"id-1","Name":"Ada"}']]);
        $register = $this->createMock(IntegrationsRegister::class);
        $register->expects(self::once())->method('connect')->with('salesforce')->willReturn($integration);
        IntegrationsFacade::swap($register);
        Ajax::swap(new class {
            public function getUrl(): string { return '/ajax'; }
            public function getActionNonce(string $action): string { return 'nonce'; }
        });

        try {
            $provider = new FeatureProvider(__DIR__);
            $lookup = SalesforceLookup::__make_from_registered($provider, [
                'object' => 'subscriber',
                'allowsMultiple' => true,
                'defaultValue' => ['id-1'],
            ]);
            $options = (new ReflectionProperty(Select::class, 'options'))->getValue($lookup);
            self::assertSame('Ada', $options['id-1']);
            $dynamic = SalesforceLookup::__make_from_registered($provider, ['defaultValue' => '{{user_id}}']);
            self::assertSame('{{user_id}}', $dynamic->getDefaultValue());
        } finally {
            IntegrationsFacade::clearResolvedInstance();
            Ajax::clearResolvedInstance();
        }
    }

    public function testLookupRejectsIntegrationsWithoutLookupCapability(): void {
        $integration = (new ReflectionClass(ExampleExternalRecords::class))->newInstanceWithoutConstructor();
        $register = $this->createMock(IntegrationsRegister::class);
        $register->method('connect')->with('salesforce')->willReturn($integration);
        IntegrationsFacade::swap($register);

        try {
            $lookup = (new ReflectionClass(SalesforceLookup::class))->newInstanceWithoutConstructor();
            (new ReflectionMethod(SalesforceLookup::class, 'configure'))->invoke($lookup);
            self::assertSame([], $lookup->resolve(''));
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage("Integration 'salesforce' does not resolve lookup options.");
            $lookup->resolve('Ada');
        } finally {
            IntegrationsFacade::clearResolvedInstance();
        }
    }

    public function testModelLookupStillSearchesAndHydratesDefaults(): void {
        $capsule = new Capsule();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $capsule->bootEloquent();
        $database = $capsule->getConnection();
        $database->statement('CREATE TABLE posts (ID INTEGER PRIMARY KEY, post_title TEXT, post_type TEXT, post_status TEXT)');
        $database->table('posts')->insert([
            ['ID' => 1, 'post_title' => 'Ada', 'post_type' => 'post', 'post_status' => 'publish'],
            ['ID' => 2, 'post_title' => 'Ada draft', 'post_type' => 'post', 'post_status' => 'draft'],
        ]);
        Ajax::swap(new class {
            public function getUrl(): string { return '/ajax'; }
            public function getActionNonce(string $action): string { return 'nonce'; }
        });

        try {
            $lookup = PostsLookup::__make_from_registered(new FeatureProvider(__DIR__), ['defaultValue' => '1']);
            $options = (new ReflectionProperty(Select::class, 'options'))->getValue($lookup);
            self::assertSame('Ada', $options['1']);
            self::assertSame([1 => 'Ada'], $lookup->resolve('Ada'));
        } finally {
            Ajax::clearResolvedInstance();
        }
    }

    public function testNonCRMIntegrationCanResolveLookupOptions(): void {
        $integration = (new ReflectionClass(ExampleLookupIntegration::class))->newInstanceWithoutConstructor();
        $register = $this->createMock(IntegrationsRegister::class);
        $register->expects(self::exactly(2))->method('connect')->with('example')->willReturn($integration);
        IntegrationsFacade::swap($register);

        try {
            $lookup = (new ReflectionClass(Lookup::class))->newInstanceWithoutConstructor();
            $lookup->integration('example');
            $lookup->object('contact');
            $lookup->key('Id');
            $lookup->labelledBy('Name');
            self::assertSame(['id-1' => 'Ada'], $lookup->resolve('Ada'));
            (new ReflectionMethod(Lookup::class, 'hydrateDefaultOptions'))->invoke($lookup, ['id-1']);
            $options = (new ReflectionProperty(Select::class, 'options'))->getValue($lookup);
            self::assertSame('Ada', $options['id-1']);
            self::assertSame([true, true], $integration->collectModes);
        } finally {
            IntegrationsFacade::clearResolvedInstance();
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

class ExampleLookupIntegration extends ExampleExternalRecords implements ResolvesLookupOptions {
    public array $collectModes = [];

    /**
     * @param array $query
     * @param bool|array $collect
     * @return object|array|null
     */
    protected function getExternalRecords(array $query, bool|array $collect): object|array|null {
        $this->collectModes[] = $collect;
        $record = ['Id' => 'id-1', 'Name' => 'Ada'];
        if ($query['recordId'] !== null) {
            return $collect === false ? $record : (object) $record;
        }
        return $collect === false ? [$record] : collect([$record]);
    }
}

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
