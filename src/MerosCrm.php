<?php

namespace MM\Meros\Crm;

use Illuminate\Support\Str;

use MM\Meros\App\Package;
use MM\Meros\Contracts\Features\Data\Table;

use MM\Meros\Crm\App\Components\Orchestrator as ComponentsOrchestrator;
use MM\Meros\Crm\App\Admin\Orchestrator as AdminOrchestrator;
use MM\Meros\Crm\App\Integrations\Salesforce as SalesforceIntegration;

final class MerosCrm extends Package {
    /**
     * Initialises the package.
     *
     * @return void
     */
    protected function init(): void {
        $this->setAuthor('Meros');
        $this->setAuthorUrl('https://meroscrm.com');
        $this->setSupportUrl('https://meroscrm.com/support');
        $this->setDescription('Lorem ipsum dolor sit amet, consectetur adipiscing elit, sed do eiusmod tempor incididunt ut labore et dolore magna aliqua');
    }

    public function configure(): void {
        $this->tables()->register();
        $this->configureIntegrations();

        $this->initialise(AdminOrchestrator::class);
        $this->initialise(ComponentsOrchestrator::class);
    }

    /**
     * Installs the CRM tables if they are not already installed.
     *
     * @return void
     */
    public function installCrmTables(): void {
        $tables = $this->getCachedTables();

        if ($tables->isEmpty()) {
            throw new \RuntimeException('No CRM tables found to install.');
        }

        $tables = $tables->where(function (Table $table) {
            return $table->getName() === 'meros_crm_contacts' || $table->getName() === 'meros_crm_accounts';
        });

        if ($tables->isEmpty()) {
            throw new \RuntimeException('No CRM tables found to install.');
        }

        $batchId = Str::ulid();

        foreach ($tables as $table) {
            if ($table instanceof Table) {
                if ($table->isInstalled()) {
                    continue;
                }

                $table->install($batchId);
            }
        }
    }

    /**
     * Checks if the CRM tables are installed.
     *
     * @return boolean
     */
    public function crmTablesInstalled(): bool {
        $tables = $this->getCachedTables();

        if ($tables->isEmpty()) {
            return false;
        }

        $tables = $tables->where(function (Table $table) {
            return $table->getName() === 'meros_crm_contacts' || $table->getName() === 'meros_crm_accounts';
        });

        if ($tables->isEmpty()) {
            return false;
        }

        foreach ($tables as $table) {
            if ($table instanceof Table && !$table->isInstalled()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Configures the integrations for the package.
     *
     * @return void
     */
    private function configureIntegrations(): void {
        $this->integrations(SalesforceIntegration::class)->make();
    }

    /**
     * Overrides default to return captialised 'CRM'.
     *
     * @return string
     */
    public function getName(): string {
        return 'Meros CRM';
    }
}
