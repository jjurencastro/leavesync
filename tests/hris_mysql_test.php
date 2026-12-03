<?php
if (getenv('HRIS_TEST_MYSQL') !== '1' || getenv('DB_NAME') !== 'hris_test') {
    echo "SKIP: HRIS MySQL test requires an isolated hris_test database\n";
    exit;
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../src/database/Database.php';
require_once __DIR__ . '/../src/integration/HrisApi.php';
require_once __DIR__ . '/../src/integration/HrisClientManager.php';

function assertMysqlHris($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$db = Database::getInstance();
$db->query('CREATE TEMPORARY TABLE hris_api_rate_limit (id TINYINT PRIMARY KEY, window_start BIGINT NOT NULL, request_count INT UNSIGNED NOT NULL)');
$db->query('CREATE TEMPORARY TABLE hris_api_clients (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, base_url VARCHAR(255) NOT NULL, contact_email VARCHAR(254) NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, is_active BOOLEAN NOT NULL DEFAULT TRUE, created_by INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, revoked_at TIMESTAMP NULL, last_used_at TIMESTAMP NULL) ENGINE=InnoDB');
$db->query("CREATE TEMPORARY TABLE hris_api_client_permissions (client_id INT UNSIGNED NOT NULL, permission ENUM('employee_info', 'leave_balance', 'leave_history') NOT NULL, PRIMARY KEY (client_id, permission)) ENGINE=InnoDB");
$db->query('CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, email VARCHAR(100), full_name VARCHAR(100), department VARCHAR(50), position VARCHAR(50), role VARCHAR(20), is_active BOOLEAN, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, password_hash VARCHAR(255))');
$db->query('CREATE TEMPORARY TABLE leave_requests (id INT PRIMARY KEY, user_id INT, leave_type_id INT, start_date DATE, end_date DATE, number_of_days DECIMAL(6,2), status VARCHAR(20), supervisor_status VARCHAR(20), hr_status VARCHAR(20), created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL, reason TEXT)');
$db->query('CREATE TEMPORARY TABLE leave_balances (id INT PRIMARY KEY, user_id INT, leave_type_id INT, total_days DECIMAL(6,2), used_days DECIMAL(6,2), pending_days DECIMAL(6,2), balance DECIMAL(6,2), fiscal_year INT, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL)');
$db->query('CREATE TEMPORARY TABLE leave_types (id INT PRIMARY KEY, name VARCHAR(50), days_per_year INT, is_paid BOOLEAN, requires_documentation BOOLEAN, created_at TIMESTAMP NULL, updated_at TIMESTAMP NULL)');
$db->execute("INSERT INTO users (id, email, full_name, role, is_active, password_hash) VALUES (1, 'one@example.org', 'One', 'employee', 1, 'private'), (3, 'two@example.org', 'Two', 'admin', 0, 'private')");
$db->execute("INSERT INTO leave_types (id, name, days_per_year, is_paid, requires_documentation) VALUES (1, 'Vacation', 10, 1, 0)");
$db->execute("INSERT INTO leave_requests (id, user_id, leave_type_id, start_date, end_date, number_of_days, status, supervisor_status, hr_status, reason) VALUES (1, 1, 1, '2026-01-01', '2026-01-02', 2, 'pending', 'pending', 'pending', 'private')");
$db->execute("INSERT INTO leave_balances (id, user_id, leave_type_id, total_days, balance, fiscal_year) VALUES (1, 1, 1, 10, 8, 2026)");

$client = HrisClientManager::create($db, [
    'name' => 'HRIS test client',
    'base_url' => 'hr.example.org',
    'contact_email' => 'owner@example.org',
    'permissions' => ['employee_info', 'leave_balance', 'leave_history'],
], 1);
$clientId = (int) $client['data']['id'];
$token = $client['token'];
$storedToken = $db->getRow('SELECT token_hash FROM hris_api_clients WHERE id = ?', [$clientId]);
assertMysqlHris($storedToken['token_hash'] === hash('sha256', $token), 'Only a token hash must be stored');
assertMysqlHris($storedToken['token_hash'] !== $token, 'Raw token must not be stored');
$listedClients = HrisClientManager::listClients($db);
assertMysqlHris(!array_key_exists('token_hash', $listedClients[0]), 'Token hash must not be exposed in client listing');
$call = function ($params, $bearerToken = null) use ($db, &$token) {
    return HrisApi::handle('GET', 'Bearer ' . ($bearerToken ?? $token), $params, function () use ($db) { return $db; });
};
$first = $call(['action' => 'leave_requests', 'limit' => '1']);
assertMysqlHris($first['status'] === 200 && $first['body']['next_cursor'] === null, 'MySQL leave request pagination failed');
assertMysqlHris($first['body']['data'][0]['employee_email'] === 'one@example.org', 'Leave request email matching field missing');
assertMysqlHris($call(['action' => 'employees'])['status'] === 400, 'Employee directory export must be rejected');
foreach (['leave_requests', 'leave_balances', 'leave_types'] as $action) {
    $result = $call(['action' => $action]);
    assertMysqlHris($result['status'] === 200 && count($result['body']['data']) === 1, 'MySQL query failed: ' . $action);
    assertMysqlHris(!array_key_exists('reason', $result['body']['data'][0]), 'Leave reason exposed');
    if ($action === 'leave_balances') {
        assertMysqlHris($result['body']['data'][0]['employee_email'] === 'one@example.org', 'Leave balance email matching field missing');
    }
}
$updatedClient = HrisClientManager::update($db, $clientId, [
    'name' => 'Updated HRIS client',
    'base_url' => 'https://hr.example.org',
    'contact_email' => 'owner@example.org',
    'permissions' => ['leave_history'],
]);
assertMysqlHris($updatedClient['data']['name'] === 'Updated HRIS client', 'Client edit failed');
assertMysqlHris($call(['action' => 'leave_balances'])['status'] === 403, 'Updated permission must take effect immediately');
$noEmail = $call(['action' => 'leave_requests']);
assertMysqlHris(!array_key_exists('employee_email', $noEmail['body']['data'][0]), 'Removed employee-info permission must hide email immediately');
$rotated = HrisClientManager::regenerateToken($db, $clientId);
assertMysqlHris($rotated['token'] !== $token, 'Token rotation must issue a new token');
assertMysqlHris($call(['action' => 'leave_requests'])['status'] === 401, 'Rotated token must immediately invalidate old token');
$token = $rotated['token'];
assertMysqlHris($call(['action' => 'leave_requests'])['status'] === 200, 'Rotated token must authenticate');
HrisClientManager::revoke($db, $clientId);
assertMysqlHris($call(['action' => 'leave_requests'])['status'] === 401, 'Revoked token must immediately stop authenticating');
$db->query('UPDATE hris_api_rate_limit SET request_count = 120');
HrisClientManager::regenerateToken($db, $clientId);
assertMysqlHris($call(['action' => 'leave_requests'])['status'] === 429, 'MySQL rate limit failed');
$db->query('UPDATE hris_api_rate_limit SET window_start = 0');
assertMysqlHris($call(['action' => 'leave_requests'])['status'] === 200, 'MySQL rate limit window did not reset');

echo "PASS: HRIS MySQL client lifecycle, permissions, queries, pagination, and rate limit\n";
