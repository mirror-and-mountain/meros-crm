<?php

namespace MM\Meros\Crm\App\Components\Fields;

use MM\Meros\App\Components\Fields\Lookup;
use MM\Meros\Contracts\Features\Components\FieldGroup;

use MM\Meros\App\Components\Fields\Repeater;

use MM\Meros\Contracts\Features\Integrations\Interfaces\ExternalRecords;
use MM\Meros\Facades\Integrations;

class SalesforceLookup extends Lookup {
    protected string $object = 'contact';
    protected string $labelledBy = 'Name';

    /**
     * Override the Lookup contract's form builder setting.
     *
     * @var boolean
     */
    protected static bool $showInFormBuilder = true;
     
    protected function configure(): void {
        $this->clearFilters();
        $this->type('lookup_salesforce');
        $this->integration('salesforce');
        $this->key('Id');
        
        if (array_key_exists('filters', $this->passedProps) && is_array($this->passedProps['filters'])) {
            $this->filters($this->passedProps['filters']);
        }
    }

    /**
     * Adds builder controls specific to the Salesforce lookup field.
     *
     * @param FieldGroup $group
     * @param boolean    $locked
     * @param array      $rowData The data for the current row in the form builder.
     *
     * @return FieldGroup
     */
    protected static function addBuilderControls(FieldGroup $group,bool $locked = false, array $rowData = []): FieldGroup {
        $integration = Integrations::connect('salesforce');
        if (!$integration instanceof ExternalRecords) {
            throw new \UnexpectedValueException('The Salesforce integration does not support external records.');
        }
        $group->row(function ($row) use ($integration) {
            $row->field('select', [
                'name'    => 'object',
                'label'   => 'Salesforce Object',
                'options' => $integration->getQueryableObjectsList()
            ]);

            $row->field('text', [
                'name'    => 'labelledBy',
                'label'   => 'Search Field',
                'default' => 'Name'
            ]);
        });

        $group->field('repeater', function (Repeater $repeater) {
            $repeater->name('filters');
            $repeater->label('Filters');

            $repeater->field('text', [
                'name'  => 'field',
                'label' => 'Field'
            ]);

            $repeater->field('select', [
                'name'    => 'operator',
                'label'   => 'Operator',
                'options' => [
                    '='   => 'Equals',
                    '!='  => 'Not Equals',
                ],
                'default' => '='
            ]);

            $repeater->field('text', [
                'name'  => 'value',
                'label' => 'Value'
            ]);
        });

        $group->field('text', [
            'name'  => 'defaultValue',
            'label' => 'Default Value'
        ]);

        return $group;
    }
}