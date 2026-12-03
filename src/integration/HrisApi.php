<?php

class HrisApi {
    private const PAGE_SIZE = 100;
    private const REQUEST_LIMIT = 120;

    private const QUERIES = [
        'leave_requests' => [
            'sql' => 'SELECT lr.id, lr.user_id, u.email AS employee_email, lr.leave_type_id, lr.start_date, lr.end_date, lr.number_of_days, lr.status, lr.supervisor_status, lr.hr_status, lr.created_at, lr.updated_at FROM leave_requests lr INNER JOIN users u ON u.id = lr.user_id',
            'cursor_column' => 'lr.id',
            'permission' => 'leave_history',
        ],
        'leave_balances' => [
            'sql' => 'SELECT lb.id, lb.user_id, u.email AS employee_email, lb.leave_type_id, lb.total_days, lb.used_days, lb.pending_days, lb.balance, lb.fiscal_year, lb.created_at, lb.updated_at FROM leave_balances lb INNER JOIN users u ON u.id = lb.user_id',
            'cursor_column' => 'lb.id',
            'permission' => 'leave_balance',
        ],
        'leave_types' => [
            'sql' => 'SELECT id, name, days_per_year, is_paid, requires_documentation, created_at, updated_at FROM leave_types',
            'cursor_column' => 'id',
            'permission' => null,
        ],
    ];

    public static function handle($method, $authorization, array $params, callable $database) {
        $action = $params['action'] ?? '';
        if (!is_string($action)) {
            $action = '';
        }

        if ($method !== 'GET') {
            return self::response(405, 'Method not allowed');
        }
        if (!is_string($authorization) || !preg_match('/^Bearer (hris_[a-f0-9]{64})$/i', $authorization, $matches)) {
            error_log('HRIS API: authentication failed');
            return self::response(401, 'Unauthorized');
        }
        try {
            $db = $database();
            $tokenHash = hash('sha256', $matches[1]);
            $client = $db->getRow(
                'SELECT id, token_hash FROM hris_api_clients WHERE token_hash = ? AND is_active = 1',
                [$tokenHash]
            );
            if (!$client || !hash_equals($client['token_hash'], $tokenHash)) {
                error_log('HRIS API: authentication failed');
                return self::response(401, 'Unauthorized');
            }
            $clientId = (int) $client['id'];
            $permissions = array_column(
                $db->getResults('SELECT permission FROM hris_api_client_permissions WHERE client_id = ?', [$clientId]),
                'permission'
            );
            if (!isset(self::QUERIES[$action])) {
                return self::response(400, 'Invalid action');
            }
            $requiredPermission = self::QUERIES[$action]['permission'];
            if ($requiredPermission !== null && !in_array($requiredPermission, $permissions, true)) {
                return self::response(403, 'Client does not have permission for this data');
            }
            if ($action === 'leave_types'
                && !in_array('leave_history', $permissions, true)
                && !in_array('leave_balance', $permissions, true)) {
                return self::response(403, 'Client does not have permission for this data');
            }

            $db->execute('UPDATE hris_api_clients SET last_used_at = CURRENT_TIMESTAMP WHERE id = ?', [$clientId]);
            $db->query("SET time_zone = '+00:00'");
            $db->execute(
                'INSERT INTO hris_api_rate_limit (id, window_start, request_count) VALUES (1, FLOOR(UNIX_TIMESTAMP() / 60) * 60, 1)
                 ON DUPLICATE KEY UPDATE request_count = IF(window_start = VALUES(window_start), request_count + 1, 1),
                 window_start = VALUES(window_start)'
            );
            $rate = $db->getRow('SELECT request_count FROM hris_api_rate_limit WHERE id = 1');
            if (!$rate) {
                throw new RuntimeException('HRIS rate limit record unavailable');
            }
            if ((int) $rate['request_count'] > self::REQUEST_LIMIT) {
                error_log('HRIS API: rate limit exceeded');
                return self::response(429, 'Rate limit exceeded');
            }

            $cursor = self::parseInteger($params['cursor'] ?? '0', 0, PHP_INT_MAX);
            $limit = self::parseInteger($params['limit'] ?? (string) self::PAGE_SIZE, 1, self::PAGE_SIZE);
            if ($cursor === null || $limit === null) {
                return self::response(400, 'Invalid cursor or limit');
            }

            $query = self::QUERIES[$action];
            $sql = $query['sql'] . ' WHERE ' . $query['cursor_column'] . ' > ? ORDER BY ' . $query['cursor_column'] . ' ASC LIMIT ?';
            $rows = $db->getResults($sql, [$cursor, $limit + 1]);
            $hasMore = count($rows) > $limit;
            if ($hasMore) {
                array_pop($rows);
            }
            $nextCursor = $hasMore ? (string) $rows[count($rows) - 1]['id'] : null;
            if (!in_array('employee_info', $permissions, true) && in_array($action, ['leave_requests', 'leave_balances'], true)) {
                foreach ($rows as &$row) {
                    unset($row['employee_email']);
                }
                unset($row);
            }
            error_log("HRIS API: client={$clientId} action={$action} status=200 count=" . count($rows));
            return [
                'status' => 200,
                'body' => ['success' => true, 'data' => $rows, 'next_cursor' => $nextCursor],
            ];
        } catch (Throwable $e) {
            error_log('HRIS API error: ' . $e->getMessage());
            return self::response(500, 'Unable to retrieve HRIS data');
        }
    }

    private static function parseInteger($value, $min, $max) {
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]*)$/D', $value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        return $number === false ? null : $number;
    }

    private static function response($status, $message) {
        return ['status' => $status, 'body' => ['success' => false, 'message' => $message]];
    }
}
