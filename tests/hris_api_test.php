<?php
require_once __DIR__ . '/../src/integration/HrisApi.php';
require_once __DIR__ . '/../src/integration/HrisClientManager.php';

function assertHris($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

class HrisTestDatabase {
    public $count = 0;
    public $queries = [];
    public $fail = false;
    public $rows = [];
    public $tokenHash;
    public $clientActive = true;
    public $permissions = ['employee_info', 'leave_balance', 'leave_history'];

    public function query($sql) {
        if ($this->fail) {
            throw new RuntimeException('test database failure');
        }
    }

    public function execute($sql, $params = []) {
        if (strpos($sql, 'hris_api_rate_limit') !== false) {
            $this->count++;
        }
    }

    public function getRow($sql, $params = []) {
        if (strpos($sql, 'hris_api_clients') !== false) {
            if ($this->clientActive && $this->tokenHash === $params[0]) {
                return ['id' => 7, 'token_hash' => $this->tokenHash];
            }
            return null;
        }
        return ['request_count' => $this->count];
    }

    public function getResults($sql, $params = []) {
        $this->queries[] = $sql;
        if (strpos($sql, 'hris_api_client_permissions') !== false) {
            return array_map(function ($permission) {
                return ['permission' => $permission];
            }, $this->permissions);
        }
        $rows = array_values(array_filter($this->rows, function ($row) use ($params) {
            return $row['id'] > $params[0];
        }));
        return array_slice($rows, 0, $params[1]);
    }
}

$token = 'hris_' . str_repeat('a', 64);
$db = new HrisTestDatabase();
$db->tokenHash = hash('sha256', $token);
$factoryCalls = 0;
$factory = function () use ($db, &$factoryCalls) {
    $factoryCalls++;
    return $db;
};
$call = function ($params = [], $method = 'GET', $authorization = null) use ($token, $factory) {
    return HrisApi::handle($method, $authorization ?? 'Bearer ' . $token, $params, $factory);
};

assertHris($call(['action' => 'leave_requests'], 'GET', 'Bearer ' . 'hris_' . str_repeat('b', 64))['status'] === 401, 'Wrong token must fail');
assertHris($factoryCalls === 1, 'Valid token lookup must use the database');
assertHris($call(['action' => 'leave_requests'], 'POST')['status'] === 405, 'Writes must be rejected');
assertHris($call(['action' => 'employees'])['status'] === 400, 'Employee directory export must be rejected');
assertHris($call(['action' => 'users'])['status'] === 400, 'Unknown actions must be rejected');
$db->clientActive = false;
assertHris($call(['action' => 'leave_requests'])['status'] === 401, 'Revoked clients must be rejected');
$db->clientActive = true;
$db->permissions = ['leave_balance'];
assertHris($call(['action' => 'leave_requests'])['status'] === 403, 'Missing leave-history permission must be rejected');
assertHris($call(['action' => 'leave_types'])['status'] === 200, 'Leave balance scope must permit leave-type metadata');
$db->permissions = ['leave_history'];
assertHris($call(['action' => 'leave_balances'])['status'] === 403, 'Missing leave-balance permission must be rejected');
foreach (['-1', '1.0', '01', '999999999999999999999999999', ['1']] as $badCursor) {
    assertHris($call(['action' => 'leave_requests', 'cursor' => $badCursor])['status'] === 400, 'Invalid cursor must be rejected');
}
foreach (['0', '101', '1 OR 1=1', ['1']] as $badLimit) {
    assertHris($call(['action' => 'leave_requests', 'limit' => $badLimit])['status'] === 400, 'Invalid limit must be rejected');
}

$db->rows = [
    ['id' => 1, 'employee_email' => 'one@example.org'],
    ['id' => 3, 'employee_email' => 'three@example.org'],
    ['id' => 5, 'employee_email' => 'five@example.org'],
];
$first = $call(['action' => 'leave_requests', 'limit' => '2']);
assertHris($first['status'] === 200 && count($first['body']['data']) === 2, 'First page must be limited');
assertHris(!array_key_exists('employee_email', $first['body']['data'][0]), 'Email must be hidden without employee-info permission');
assertHris($first['body']['next_cursor'] === '3', 'Cursor must be last returned ID');
$last = $call(['action' => 'leave_requests', 'limit' => '2', 'cursor' => $first['body']['next_cursor']]);
assertHris($last['body']['data'][0]['id'] === 5 && $last['body']['next_cursor'] === null, 'Final page must end the scan');

$db->permissions = ['employee_info', 'leave_balance', 'leave_history'];
$emailResult = $call(['action' => 'leave_requests']);
assertHris($emailResult['body']['data'][0]['employee_email'] === 'one@example.org', 'Employee-info permission must expose email for matching');
foreach (['leave_requests', 'leave_balances', 'leave_types'] as $action) {
    assertHris($call(['action' => $action])['status'] === 200, 'Each agreed action must work');
}
foreach ($db->queries as $sql) {
    if (strpos($sql, 'FROM leave_') === false) continue;
    assertHris(strpos($sql, 'SELECT *') === false, 'Queries must explicitly select fields');
    assertHris(!preg_match('/password|secret|reason|comments|attachment/i', $sql), 'Sensitive fields must not be selected');
}

$client = HrisClientManager::validateClient([
    'name' => 'Test HRIS',
    'base_url' => 'hr.example.org',
    'contact_email' => 'owner@example.org',
    'permissions' => ['employee_info', 'leave_balance', 'leave_history'],
]);
assertHris($client['base_url'] === 'https://hr.example.org', 'Domain must normalize to HTTPS');
foreach ([
    ['name' => '', 'base_url' => 'hr.example.org', 'contact_email' => 'owner@example.org', 'permissions' => []],
    ['name' => 'Test', 'base_url' => 'http://hr.example.org', 'contact_email' => 'owner@example.org', 'permissions' => []],
    ['name' => 'Test', 'base_url' => 'hr.example.org', 'contact_email' => 'not-an-email', 'permissions' => []],
    ['name' => 'Test', 'base_url' => 'hr.example.org', 'contact_email' => 'owner@example.org', 'permissions' => ['admin']],
] as $invalidClient) {
    try {
        HrisClientManager::validateClient($invalidClient);
        assertHris(false, 'Invalid client registration must fail validation');
    } catch (InvalidArgumentException $e) {
    }
}
$tokenOne = HrisClientManager::generateToken();
$tokenTwo = HrisClientManager::generateToken();
assertHris(preg_match('/^hris_[a-f0-9]{64}$/', $tokenOne) === 1, 'Generated token must contain 256 random bits');
assertHris($tokenOne !== $tokenTwo, 'Generated tokens must be unique');

$db->count = 120;
assertHris($call(['action' => 'leave_requests'])['status'] === 429, 'Requests over the shared limit must be rejected');
$db->count = 0;
$db->fail = true;
assertHris($call(['action' => 'leave_requests'])['status'] === 500, 'Database errors must not return success');

echo "PASS: HRIS client validation, scoped authentication, email disclosure, pagination, rate limiting, and errors\n";
