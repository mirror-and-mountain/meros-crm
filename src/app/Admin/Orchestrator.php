<?php

namespace MM\Meros\Crm\App\Admin;

use MM\Meros\Contracts\Orchestrators\SettingsOrchestrator;

use MM\Meros\Contracts\Features\Admin\Setting;
use MM\Meros\Contracts\Features\Integrations\Integration;

use MM\Meros\Facades\Data\Integrations;
use MM\Meros\Crm\Accessor;

class Orchestrator extends SettingsOrchestrator {
    protected function configure(): void {
        add_action('meros_framework_booted', function () {
            $this->configurePrimaryCRMSetting();
        });

        $this->settings()->add('boolean', function (Setting $setting) {
            $setting->name('use_default_crm');
            $setting->label('Use Default CRM');
            $setting->description('Enable to use the default CRM integration.');
            $setting->field();
            $setting->onUpdate(function ($value, $oldValue, $itemName, $optionName) {
                if ($value === true && $oldValue === false) {
                    $installed = Accessor::crmTablesInstalled();
                    if ($installed === false) {
                        Accessor::installCrmTables();
                    }
                }

                return $value;
            });
        });
    }

    /**
     * Configures the primary CRM setting based on the availability of the default CRM and installed CRM integrations.
     *
     * @return void
     */
    private function configurePrimaryCRMSetting(): void {
        $defaultCrmInstalled = Accessor::crmTablesInstalled();

        $crmIntegrations = Integrations::all()->where(function (Integration $integration) {
            return $integration->getCategory() === 'crm' && $integration->ready();
        });

        if ($defaultCrmInstalled === false && $crmIntegrations->isEmpty()) {
            return;
        }

        $options = [];
        if ($defaultCrmInstalled === true) {
            $options['default'] = 'Default';
        }

        $options = array_merge($options, $crmIntegrations->mapWithKeys(function (Integration $integration) {
            return [$integration->getName() => $integration->getLabel()];
        })->toArray());

        $this->settings()->add('string', function (Setting $setting) use ($options) {
            $setting->name('primary_crm');
            $setting->label('Primary CRM');
            $setting->default(array_key_first($options));
            $setting->description('Select the primary CRM integration.');
            $setting->field('select', ['options' => $options]);
        });
    }
}