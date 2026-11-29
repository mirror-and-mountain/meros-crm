<?php 

namespace MM\Meros\Crm\App\Integrations;

use Illuminate\Support\Facades\Queue;

use MM\Meros\Contracts\Features\Integrations\Integration;
use MM\Meros\Support\ExternalQuery;
use MM\Meros\Contracts\Features\Integrations\ResolvesLookupOptions;
use MM\Meros\Contracts\Features\Integrations\Interfaces\CRM;
use MM\Meros\Contracts\Features\Integrations\Concerns\QueriesExternalRecords;
use MM\Meros\Contracts\Features\Integrations\Concerns\UsesOAuth;

use MM\Meros\Contracts\Features\Admin\Setting;

use MM\Meros\App\Components\Fields\Repeater;
use MM\Meros\App\Components\Fields\Checkbox;

use MM\Meros\Crm\App\Jobs\InvokeSalesforceFlow;

class Salesforce extends Integration implements ResolvesLookupOptions, CRM {
    /**
     * The Salesforce API version currently being used by the integration.
     *
     * @var string
     */
    protected string $apiVersion = 'v67.0';

    use QueriesExternalRecords, UsesOAuth;

    // ===================================================================================
    // Initialisation
    // ===================================================================================

    public function getInstance(): static {
        return $this;
    }

    protected function environments(): array {
        return [
            'sandbox'    => 'Sandbox',
            'production' => 'Production'
        ];
    }

    protected function configure(): void {
        $this->usePKCE();
        $this->useRefreshHeartbeat();

        $this->label('Salesforce');
        $this->description('Integration with Salesforce CRM for syncing data and managing customer relationships.');

        // Configure the client id setting
        $this->clientIdLabel = 'Salesforce Client ID';
        $this->clientIdDescription = 'The Client ID provided by your Salesforce External Client App.';

        // Configure the client secret setting
        $this->clientSecretLabel = 'Salesforce Client Secret';
        $this->clientSecretDescription = 'The Client Secret provided by your Salesforce External Client App.';
        $this->stringSetting(
            'base_url',
            'Salesforce Instance URL',
            'The base URL of your Salesforce instance.',
            'url',
            ['placeholder' => 'https://your-instance.my.salesforce.com', 'required' => true]
        );

        /**
         * Adds a setting for configuring runnable Salesforce flows.
         */
        $this->settings()->add('object', function (Setting $setting) {
            $setting->name('sf_invokable_flows');
            $setting->label('Automated Flows');
            $setting->description('List the automated flows you want to be runnable via this integration.');

            $setting->onUpdate(function ($value, $oldValue, $itemName, $optionName) {
                $getFlowData = function (string $type, int $flowKey, string $flowName, string $updateKey, string $cacheKey) use($value, $oldValue): array {
                    $cache = is_array($oldValue) && array_key_exists($flowKey, $oldValue) && array_key_exists($cacheKey, $oldValue[$flowKey])
                        ? $oldValue[$flowKey][$cacheKey]
                        : [];

                    $update = array_key_exists($updateKey, $value[$flowKey])
                        ? (bool) $value[$flowKey][$updateKey] || $cache === []
                        : $cache === [];

                    if (!$update) {
                        return $cache;
                    }

                    $flow = $this->flow($flowName)->get(false);

                    if (!is_array($flow) || !array_key_exists($type, $flow) || !is_array($flow[$type])) {
                        return [];
                    }

                    return $flow[$type];
                };

                foreach ($value as $key => $flowConfig) {
                    if (!is_array($flowConfig) || !array_key_exists('sf_flow_name', $flowConfig)) {
                        continue;
                    }

                    $flowName = $flowConfig['sf_flow_name'];

                    $inputsCache  = $getFlowData('inputs', $key, $flowName, 'sf_flow_update_cache', 'sf_flow_inputs_cache');
                    $outputsCache = $getFlowData('outputs', $key, $flowName, 'sf_flow_update_cache', 'sf_flow_outputs_cache');

                    $value[$key]['sf_flow_inputs_cache'] = $inputsCache;
                    $value[$key]['sf_flow_outputs_cache'] = $outputsCache;
                    $value[$key]['sf_flow_update_cache'] = false;
                }

                return $value;
            });

            $setting->field('repeater', function (Repeater $repeater) {
                $repeater->label('Automated Flows');
                $repeater->allowReorder(false);

                $repeater->field('text', [])
                    ->name('sf_flow_name')
                    ->description('The API name of the flow exactly as it is shown in Salesforce.')
                    ->label('Flow API Name');

                $repeater->field('checkbox', function (Checkbox $checkbox) {
                    $checkbox->name('sf_flow_update_cache');
                    $checkbox->label('Update Flow I/O Cache');
                    $checkbox->toggle(true);
                    $checkbox->default(false);
                });
            });
        });
    }

    /**
     * Returns the list of settings that are managed in wp admin regardless of whether
     * the integration is configured in the theme's config file or not.
     *
     * @return array
     */
    protected function adminManagedSettings(): array {
        return ['queryable_objects', 'sf_invokable_flows'];
    }

    /**
     * Places connection settings before Salesforce's configurable operations.
     *
     * @return array<string>
     */
    protected function settingsOrder(): array {
        return ['base_url', 'client_id', 'client_secret', 'sf_invokable_flows', 'queryable_objects'];
    }

    /**
     * Returns an array of invokable Salesforce flows.
     *
     * @param boolean $refresh
     *
     * @return array
     */
    public function getInvokableFlows(bool $refresh = false): array {
        $settingValue = $this->settings('sf_invokable_flows', $refresh);
        return is_array($settingValue) ? $settingValue : [];
    }

    /**
     * Retrieves the configuration of a specific invokable Salesforce flow by its API name.
     *
     * @param string  $flowName
     * @param boolean $refresh
     *
     * @return array|null
     */
    public function getInvokableFlow(string $flowName, bool $refresh = false): ?array {
        $invokableFlows = collect($this->getInvokableFlows($refresh));
        return $invokableFlows->first(fn($flow) => ($flow['sf_flow_name'] ?? null) === $flowName) ?: null;
    }

    /**
     * Checks if a specific Salesforce flow is invokable.
     *
     * @param string  $flowName
     * @param boolean $refresh
     *
     * @return boolean
     */
    public function hasInvokableFlow(string $flowName, bool $refresh = false): bool {
        $invokableFlows = collect($this->getInvokableFlows($refresh));
        return $invokableFlows->contains(fn($flow) => ($flow['sf_flow_name'] ?? null) === $flowName);
    }

    // ===================================================================================
    // Authorization Flows
    // ===================================================================================

    protected function getAuthorizationUrl(): string {
        return '{base_url}/services/oauth2/authorize';
    }

    protected function getTokenRequestEndpoint(): string {
        return '{base_url}/services/oauth2/token';
    }

    // ===================================================================================
    // Token Refresh Flow
    // ===================================================================================
    
    protected function shouldRefreshToken(string $errorTitle, string $errorMessage = '', ?int $errorCode = null): bool {
        if ($errorTitle === 'INVALID_SESSION_ID') {
            return true;
        }

        return false;
    }

    // ===================================================================================
    // Query Building
    // ===================================================================================

    /**
     * Sets the current query to find or execute an auto-launched flow, if one is found
     * using the given api name.
     *
     * @param string $apiName
     *
     * @return ExternalQuery
     */
    public function flow(string $apiName): ExternalQuery {
        return $this->externalQuery('Flow', $apiName);
    }

    /**
     * Builds an SOQL query for the selected records.
     *
     * @param array $query
     * @param string $objectName
     * @param string $fields
     * @return string
     */
    private function buildSOQLQuery(array $query, string $objectName, string $fields): string {
        $limit = $query['limit'] ?? 200;

        if ($limit > 200) {
            $limit = 200;
        }

        $whereClauses = [];
        foreach ($query['wheres'] ?? [] as $where) {
            $field    = $where['field'];
            $operator = $where['operator'];
            $value    = is_string($where['value'])
                ? "'" . str_replace(["\\", "'"], ["\\\\", "\\'"], $where['value']) . "'"
                : $where['value'];
            $whereClauses[] = "{$field} {$operator} {$value}";
        }

        $whereString  = !empty($whereClauses) ? ' WHERE ' . implode(' AND ', $whereClauses) : '';
        $selectFields = $fields === 'All' ? 'FIELDS(ALL)' : $fields;

        return "SELECT {$selectFields} FROM {$objectName}{$whereString} LIMIT {$limit}";
    }

    // ===================================================================================
    // Retrieving data
    // ===================================================================================

    /**
     * Executes an HTTP request for the selected query, returning a single record if found,
     * or an array of records if any are returned based on the configured query.
     * 
     * @param array $query
     * @param bool|array $collect Whether to return the retrieved records as a collection.
     *
     * @return object|array|null
     */
    protected function getExternalRecords(array $query, bool|array $collect): object|array|null {
        if (!$this->ready()) {
            $this->logError('Salesforce integration not ready', 'Salesforce is disabled or has no usable connection.');
            return null;
        }

        if (is_array($collect)) {
            $collect = true;
        }

        $possibleObject = $query['object'] ?? null;
        if ($possibleObject === null) {
            $this->logError('Object type not specified for GET request.');
            return null;
        }

        $recordId = $query['recordId'] ?? null;

        if ($possibleObject === 'Flow' && $recordId !== null) {
            $response = $this->getFlow($recordId);
            return $response === null ? null : ($collect ? (object) $response : $response);
        }

        else if ($possibleObject === 'Flow' && $recordId === null) {
            $this->logError('A record id is required to retrieve a flow.');
            return null;
        }

        $queryableObject = $this->getQueryableObject($possibleObject);
        if ($queryableObject === null) {
            $this->logError("The object of type {$possibleObject} is not set to be queryable.");
            return null;
        }

        $objectName = $queryableObject['name'];
        $fields     = $queryableObject['fields'];
        $response   = [];

        if ($recordId === null) {
            if ($objectName === 'Object') {
                $response = $this->getObjects($query);
            } else {
                $response = $this->getWithSOQL($query, $objectName, $fields);
            }

            if (is_string($response)) {
                $this->logError($response);
                return null;
            }

            return $collect ? collect($response) : $response;
        }

        else {
            $response = $objectName === 'Object' 
                ? $this->getSingleObject($recordId)
                : $this->getSingleRecord($objectName, $recordId, $fields);

            if (is_string($response)) {
                $this->logError($response);
                return null;
            }
        }

        if (is_array($response)) {
            return $collect ? (object) $response : $response;
        }

        return null;
    }

    /**
     * Retrieves an Autolaunched flow from the org by its API name, if found.
     *
     * @param string $apiName
     *
     * @return array|null
     */
    private function getFlow(string $apiName): array|null {
        $url = $this->buildRequestUrl(
            "{base_url}/services/data/{$this->apiVersion}/actions/custom/flow/" . rawurlencode($apiName)
        );
        $flow = $this->request($url, []);

        if (is_string($flow)) {
            $this->logError($flow);
            return null;
        }

        return $flow;
    }

    /**
     * Retrieves a list of sf objects, optionally filtered using the current query.
     *
     * @param array $query
     * @return array|string
     */
    private function getObjects(array $query): array|string {
        $url = $this->buildRequestUrl("{base_url}/services/data/{$this->apiVersion}/sobjects");
        $objects = $this->request($url, [], 'GET', 'sobjects');

        if (is_string($objects) || empty($query['wheres'])) {
            return $objects;
        }

        $filteredObjects = collect($objects);

        foreach ($query['wheres'] as $where) {
            $operator = strtoupper($where['operator']);

            if (in_array($operator, ['LIKE', 'NOT LIKE'], true)) {
                $isNotLike = $operator === 'NOT LIKE';
                $pattern = str_replace(
                    ['%', '_'],
                    ['.*', '.'],
                    preg_quote((string) $where['value'], '/')
                );

                $filteredObjects = $filteredObjects->filter(function ($object) use ($where, $pattern, $isNotLike): bool {
                    $value = data_get($object, $where['field']);

                    if (!is_scalar($value) && !$value instanceof \Stringable) {
                        return false;
                    }

                    $matches = preg_match('/^' . $pattern . '$/iu', (string) $value) === 1;
                    return $isNotLike ? !$matches : $matches;
                });

                continue;
            }

            $filteredObjects = $filteredObjects->where(
                $where['field'],
                $where['operator'],
                $where['value']
            );
        }

        return $filteredObjects->values()->all();
    }

    /**
     * Retrieves a single object if found.
     *
     * @param string $objectName
     *
     * @return array|string
     */
    private function getSingleObject(string $objectName): array|string {
        $url = $this->buildRequestUrl("{base_url}/services/data/{$this->apiVersion}/sobjects/{$objectName}/describe");
        return $this->request($url, []);
    }

    /**
     * Retrieves a single record by its object and identifier.
     *
     * @param string $objectName
     * @param string $recordId
     * @param string $fields
     * @return array|string
     */
    private function getSingleRecord(string $objectName, string $recordId, string $fields): array|string {
        $url = $this->buildRequestUrl("{base_url}/services/data/{$this->apiVersion}/sobjects/{$objectName}/{$recordId}");
        return $this->request($url, $fields === 'All' ? [] : ['fields' => $fields]);
    }

    /**
     * Makes an HTTP request using the generated SOQL query and returns the response.
     *
     * @param array $query
     * @param string $objectName
     * @param string $fields
     * @return array|string
     */
    private function getWithSOQL(array $query, string $objectName, string $fields): array|string {
        $soql = $this->buildSOQLQuery($query, $objectName, $fields);
        $url   = $this->buildRequestUrl("{base_url}/services/data/{$this->apiVersion}/query");
        
        return $this->request($url, ['q' => $soql], 'GET', 'records');
    }

    // ===================================================================================
    // Posting Data
    // ===================================================================================

    /**
     * Creates a record of the selected object type, returning Salesforce's create result.
     * 
     * @param array $query
     * @param array $data The data for the record to create.
     *
     * @return object|null The created record object or null on failure.
     */
    protected function createExternalRecord(array $query, array $data): ?object {
        $response = $this->writeRecord($query, $data, 'POST');

        if ($response === null) {
            $this->logError('Failed to write record to Salesforce.');
            return null;
        }

        if (($response['success'] ?? null) !== true || !is_string($response['id'] ?? null) || $response['id'] === '') {
            $this->logError('Unexpected Salesforce record creation response.');
            return null;
        }

        return (object) $response;
    }

    /**
     * Updates the selected record, returning whether Salesforce accepted the update.
     * 
     * @param array $query
     * @param array $data The data for the record to update.
     *
     * @return bool True if the update was accepted by Salesforce, false otherwise.
     */
    protected function updateExternalRecord(array $query, array $data): bool {
        $response = $this->writeRecord($query, $data, 'PATCH');

        if ($response === null) {
            $this->logError('Failed to write record to Salesforce.');
            return false;
        }

        if ($response !== []) {
            $this->logError('Unexpected Salesforce record update response.');
            return false;
        }

        return true;
    }

    /**
     * Writes a record to Salesforce using the specified HTTP method (POST for create, PATCH for update).
     *
     * @param array  $query
     * @param array  $data
     * @param string $method
     *
     * @return array|null
     */
    private function writeRecord(array $query, array $data, string $method): ?array {
        if (!$this->ready()) {
            $this->logError('Salesforce integration not ready', 'Salesforce is disabled or has no usable connection.');
            return null;
        }

        $possibleObject = $query['object'] ?? null;
        if ($possibleObject === null) {
            $this->logError("Object type not specified for {$method} request.");
            return null;
        }

        $object = $this->getQueryableObject($possibleObject);
        if ($object === null || $object['name'] === 'Object') {
            $this->logError("The object of type {$possibleObject} is not configured for record writes.");
            return null;
        }

        $recordId = $query['recordId'] ?? null;
        if ($method === 'PATCH' && (!is_string($recordId) || $recordId === '')) {
            $this->logError('A record id is required to update a Salesforce record.');
            return null;
        }
        if ($method === 'POST' && $recordId !== null) {
            $this->logError('A record id must not be selected when creating a Salesforce record.');
            return null;
        }

        $allowedFields = $object['fields'] === 'All' ? null : array_map('trim', explode(',', $object['fields']));
        foreach (array_keys($data) as $field) {
            if (!is_string($field) || $field === '') {
                $this->logError('Salesforce record data must be keyed by field API names.');
                return null;
            }
            if ($allowedFields !== null && !in_array($field, $allowedFields, true)) {
                $this->logError("The field '{$field}' is not configured for record writes on {$object['name']}.");
                return null;
            }
        }

        $objectName = rawurlencode($object['name']);
        $url = "{base_url}/services/data/{$this->apiVersion}/sobjects/{$objectName}";
        if ($method === 'PATCH') {
            $url .= '/' . rawurlencode($recordId);
        }

        $response = $this->request($this->buildRequestUrl($url), $data, $method);
        if (is_string($response)) {
            $this->logError($response);
            return null;
        }

        return $response;
    }

    // ===================================================================================
    // Flow Invocation
    // ===================================================================================

    /**
     * Invokes a configured flow, returning its parsed action result or a queued acknowledgement.
     * A successful invocation can still have a Waiting interview status.
     * 
     * @param string $flowName The name of the flow to invoke.
     * @param array $inputs The input values for the flow.
     * @param bool $awaitResponse Whether to wait for the flow's response or queue it for background execution.
     * 
     * @return array|string|null The parsed action result, a queued acknowledgement, or null if invocation failed.
     */
    public function invokeFlow(string $flowName, array $inputs, bool $awaitResponse = true): array|string|null {
        if (!$this->ready()) {
            if ($this->isEnabled() && $this->hasActiveConnection() && !$this->getAccessToken()) {
                $message = 'Cannot locate access token for request.';
                $this->logError($message);
                return $message;
            }
            $this->logError('Salesforce integration not ready', 'Salesforce is disabled or has no usable connection.');
            return null;
        }

        $flow = $this->getInvokableFlow($flowName);
        if ($flow === null) {
            $this->logError("Salesforce flow '{$flowName}' is not configured for invocation.");
            return null;
        }

        $inputSchema = $flow['sf_flow_inputs_cache'] ?? [];
        $preparedInputs = $this->prepareFlowInputs($flowName, $inputSchema, $inputs);
        if (is_string($preparedInputs)) {
            $this->logError("Salesforce flow '{$flowName}' invocation failed.", $preparedInputs);
            return $preparedInputs;
        }

        if (!$awaitResponse) {
            $connection = InvokeSalesforceFlow::CONNECTION;
            $driver = config("queue.connections.{$connection}.driver");
            if (!in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
                $error = 'Background Salesforce flows require a durable asynchronous queue connection.';
                $this->logError("Salesforce flow '{$flowName}' invocation failed.", $error);
                return $error;
            }

            Queue::connection($connection)->push(new InvokeSalesforceFlow(
                $flowName,
                $preparedInputs,
                $this->getCurrentEnvironment()
            ));

            return ['queued' => true];
        }

        return $this->invokePreparedFlow($flowName, $preparedInputs, $flow['sf_flow_outputs_cache'] ?? []);
    }

    /**
     * Executes a queued invocation using the inputs already validated at dispatch.
     * Do not re-filter this snapshot against a long-lived worker's cached schema.
     * 
     * @param string $flowName The name of the flow to run.
     * @param array $preparedInputs The inputs already validated and prepared for the flow.
     *
     * @throws \RuntimeException If the flow cannot be run or fails during execution.
     */
    public function runQueuedFlow(string $flowName, array $preparedInputs): void {
        if (!$this->ready()) {
            throw new \RuntimeException('The queued Salesforce flow has no active connection.');
        }

        $flow = $this->getInvokableFlow($flowName, true);
        if ($flow === null) {
            throw new \RuntimeException("Salesforce flow '{$flowName}' is no longer configured for invocation.");
        }

        $result = $this->invokePreparedFlow($flowName, $preparedInputs, $flow['sf_flow_outputs_cache'] ?? []);
        if (is_string($result)) {
            throw new \RuntimeException($result);
        }
    }

    /**
     * Invokes a Salesforce flow with the prepared inputs and output schema.
     *
     * @param string $flowName The name of the flow to invoke.
     * @param array $preparedInputs The inputs already validated and prepared for the flow.
     * @param array $outputSchema The schema defining the expected output variables.
     *
     * @return array|string The result of the flow invocation, either as an array of output values or an error string.
     */
    private function invokePreparedFlow(string $flowName, array $preparedInputs, array $outputSchema): array|string {
        $result = $this->requestFlowInvocation($flowName, $preparedInputs);
        if (is_array($result)) {
            $outputs = $this->prepareFlowValues($flowName, $outputSchema, $result['outputValues'], 'output');
            if (is_string($outputs)) {
                $result = $outputs;
            } else {
                $result['outputValues'] = $outputs;
            }
        }

        if (is_string($result)) {
            $this->logError("Salesforce flow '{$flowName}' invocation failed.", $result);
        }

        return $result;
    }

    /**
     * Prepares an invokable flows inputs array based on the input schema and provided inputs.
     *
     * @param string $flowName
     * @param array  $inputSchema
     * @param array  $inputs
     *
     * @return array|string
     */
    private function prepareFlowInputs(string $flowName, array $inputSchema, array $inputs): array|string {
        return $this->prepareFlowValues($flowName, $inputSchema, $inputs, 'input');
    }

    /**
     * Maps Salesforce variable metadata to the PHP types used by Meros actions.
     * 
     * @param array $variable The Salesforce flow variable metadata.
     *
     * @return string The corresponding PHP type used by Meros actions.
     */
    public function getFlowVariableType(array $variable): string {
        $type = match (strtoupper($variable['type'] ?? '')) {
            'STRING', 'ID', 'PICKLIST', 'MULTIPICKLIST', 'DATE', 'DATETIME', 'TIME' => 'string',
            'BOOLEAN' => 'boolean',
            'INTEGER', 'INT', 'LONG' => 'integer',
            'NUMBER', 'DOUBLE', 'CURRENCY', 'PERCENT' => 'integer|double',
            'SOBJECT', 'APEX' => 'array',
            default => throw new \InvalidArgumentException('Unsupported Salesforce flow variable type: ' . ($variable['type'] ?? '(missing)')),
        };

        return (int) ($variable['maxOccurs'] ?? 1) !== 1 ? 'array' : $type;
    }

    private function prepareFlowValues(string $flowName, array $schema, array $values, string $direction): array|string {
        $prepared = [];

        foreach ($schema as $variable) {
            $name = $variable['name'] ?? null;
            if (!is_string($name) || $name === '') {
                return "Salesforce flow schema is missing a name for an {$direction} on flow '{$flowName}'.";
            }

            if (!array_key_exists($name, $values)) {
                if ($variable['required'] ?? false) {
                    return "Required {$direction} '{$name}' is missing for flow '{$flowName}'.";
                }
                continue;
            }

            try {
                $prepared[$name] = $this->parseFlowValue($variable, $values[$name]);
            } catch (\InvalidArgumentException $exception) {
                return "Invalid {$direction} '{$name}' for flow '{$flowName}': " . $exception->getMessage();
            }
        }

        return $prepared;
    }

    /**
     * Parses and validates a Salesforce flow variable value according to its metadata.
     *
     * @param array $variable The Salesforce flow variable metadata.
     * @param mixed $value The value to parse and validate.
     *
     * @return mixed The parsed and validated value.
     *
     * @throws \InvalidArgumentException If the value does not conform to the variable's metadata.
     */
    private function parseFlowValue(array $variable, mixed $value): mixed {
        $type = $this->getFlowVariableType($variable);
        if ($value === null) {
            if ($variable['required'] ?? false) {
                throw new \InvalidArgumentException('A non-null value is required.');
            }
            return null;
        }

        $maxOccurs = (int) ($variable['maxOccurs'] ?? 1);
        if ($maxOccurs !== 1) {
            if (!is_array($value) || !array_is_list($value) || ($maxOccurs > 1 && count($value) > $maxOccurs)) {
                throw new \InvalidArgumentException('Expected a collection within the declared maximum size.');
            }
            $variable['maxOccurs'] = 1;
            return array_map(fn ($item) => $this->parseFlowValue($variable, $item), $value);
        }

        if ($type === 'integer|double' && is_int($value)) {
            $value = (float) $value;
        }
        if (!in_array(gettype($value), explode('|', $type), true)) {
            throw new \InvalidArgumentException("Expected {$type}, received " . gettype($value) . '.');
        }

        if (is_array($variable['picklistValues'] ?? null)) {
            $allowed = array_map(
                fn ($option) => is_array($option) ? ($option['value'] ?? null) : $option,
                $variable['picklistValues']
            );
            if (!in_array($value, $allowed, true)) {
                throw new \InvalidArgumentException('Value is not in the allowed picklist values.');
            }
        }

        return $value;
    }

    /**
     * Invokes a Salesforce flow with the given inputs.
     *
     * @param string $flowName The name of the Salesforce flow to invoke.
     * @param array  $inputs The input values for the flow.
     *
     * @return array|string The result of the flow invocation, either as an array of output values or an error string.
     */
    private function requestFlowInvocation(string $flowName, array $inputs): array|string {
        $url = $this->buildRequestUrl(
            "{base_url}/services/data/{$this->apiVersion}/actions/custom/flow/" . rawurlencode($flowName)
        );
        $response = $this->request($url, ['inputs' => [(object) $inputs]], 'POST');

        if (is_string($response)) {
            return $response;
        }

        if (count($response) !== 1 || !isset($response[0]) || !is_array($response[0])) {
            return 'Unexpected Salesforce flow invocation response.';
        }

        $result = $response[0];
        if (($result['isSuccess'] ?? null) === false) {
            $errors = [];
            foreach ($result['errors'] ?? [] as $error) {
                if (is_array($error)) {
                    $errors[] = ($error['statusCode'] ?? 'FLOW_ERROR') . ': ' . ($error['message'] ?? 'Flow invocation failed.');
                }
            }

            return $errors === [] ? 'Salesforce flow invocation failed.' : implode('; ', $errors);
        }

        if (($result['isSuccess'] ?? null) !== true || !is_array($result['outputValues'] ?? null)) {
            return 'Unexpected Salesforce flow invocation response.';
        }

        return $result;
    }

    // ===================================================================================
    // HTTP
    // ===================================================================================

    /**
     * Attempts a HTTP request with the given url, method and payload, attempting to refresh the integration's
     * access token if applicable.
     *
     * @param string $url
     * @param array  $payload
     * @param string $method
     * @param string $returnKey
     *
     * @return array|string
     */
    private function request(string $url, array $payload, string $method = 'GET', string $returnKey = ''): array|string {
        if (!$this->ready()) {
            $message = 'Salesforce is disabled or has no usable connection.';
            $this->logError('Salesforce integration not ready', $message);
            return $message;
        }

        $accessToken = $this->getAccessToken();
        $result = $this->attemptRequest($url, $payload, $method, $returnKey, $accessToken);

        if (is_string($result) && $this->shouldRefreshToken($result)) {
            $newToken = $this->refreshToken($accessToken);
            if ($newToken !== null) {
                $result = $this->attemptRequest($url, $payload, $method, $returnKey, $newToken);
            }
        }

        return $result;
    }

    /**
     * Attempts a HTTP request with the given url, method and payload.
     *
     * @param string $url
     * @param array  $payload
     * @param string $method
     * @param string $returnKey
     * @param string|null $accessToken
     *
     * @return array|string
     */
    private function attemptRequest(string $url, array $payload, string $method = 'GET', string $returnKey = '', ?string $accessToken = null): array|string {
        if (!in_array($method, ['GET', 'POST', 'PATCH', 'DELETE'])) {
            return 'Invalid HTTP method specified.';
        }

        if ($accessToken === null) {
            return 'Cannot locate access token for request.';
        }

        $response = $this->httpClient()->send([
            'method'  => $method,
            'url'     => $url,
            'payload' => $payload === [] && in_array($method, ['POST', 'PATCH'], true) ? (object) [] : $payload,
            'format'  => 'json',
            'headers' => [
                'Authorization' => "Bearer {$accessToken}",
                'Accept'        => 'application/json',
            ],
        ]);

        if ($method === 'PATCH' && $response->status() === 204) {
            return [];
        }

        $body = $response->getBody();
        $decoded = json_decode($body, true);

        // Guard against non-JSON / empty bodies (error pages, network garbage)
        if (!is_array($decoded)) {
            return !$response->successful()
                ? 'Request failed. HTTP Status: ' . $response->status()
                : 'Unexpected non-JSON response from Salesforce.';
        }

        $error = $this->checkForResponseError($decoded);
        if ($error !== null) {
            return $error;
        }

        if (!$response->successful()) {
            return 'Request failed. HTTP Status: ' . $response->status();
        }

        return !empty($returnKey) ? $decoded[$returnKey] ?? [] : $decoded;
    }

    /**
     * Checks the given response array for possible error messages and returns the first error message found, if any.
     *
     * @param array $responseItems
     *
     * @return string|null
     */
    private function checkForResponseError(array $responseItems): ?string {
        foreach ($responseItems as $value) {
            if (is_array($value)) {
                if (in_array('errorCode', array_keys($value))) {
                    return $value['errorCode'];
                }
            }
       }

       return null;
    }

    // ===================================================================================
    // Helpers
    // ===================================================================================

    /**
     * Returns Salesforce's default fields for an empty selection.
     *
     * @return array<string>
     */
    protected function defaultExternalObjectFields(): array {
        return ['ID', 'Name'];
    }

    /**
     * Returns fields included in explicit Salesforce field selections.
     *
     * @return array<string>
     */
    protected function requiredExternalObjectFields(): array {
        return ['Id', 'Name'];
    }

    /**
     * Retrieves Salesforce field metadata for the shared object cache.
     *
     * @param string $objectName
     *
     * @return array|null
     */
    protected function loadExternalObjectFields(string $objectName): ?array {
        $object = $this->getSingleObject($objectName);
        if (!is_array($object) || !is_array($object['fields'] ?? null)) {
            $this->logError('Unable to retrieve Salesforce object fields.', is_string($object) ? $object : $objectName);
            return null;
        }

        return array_map(
            fn (array $field): array => array_intersect_key($field, array_flip([
                'name', 'label', 'type', 'nillable', 'picklistValues', 'updateable',
            ])),
            $object['fields']
        );
    }
}