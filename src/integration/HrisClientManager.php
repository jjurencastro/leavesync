<?php

class HrisClientManager {
    public const PERMISSIONS = ['employee_info', 'leave_balance', 'leave_history'];

    public static function listClients($db) {
        $clients = $db->getResults(
            'SELECT id, name, base_url, contact_email, is_active, created_at, updated_at, revoked_at, last_used_at
             FROM hris_api_clients ORDER BY created_at DESC, id DESC'
        );
        if (!$clients) {
            return [];
        }

        $permissions = $db->getResults(
            'SELECT client_id, permission FROM hris_api_client_permissions ORDER BY client_id, permission'
        );
        $byClient = [];
        foreach ($permissions as $permission) {
            $byClient[(int) $permission['client_id']][] = $permission['permission'];
        }
        foreach ($clients as &$client) {
            $client['permissions'] = $byClient[(int) $client['id']] ?? [];
        }
        unset($client);
        return $clients;
    }

    public static function create($db, array $data, $adminId) {
        $client = self::validateClient($data);
        $token = self::generateToken();
        $connection = $db->getConnection();
        $connection->begin_transaction();
        try {
            $db->execute(
                'INSERT INTO hris_api_clients (name, base_url, contact_email, token_hash, is_active, created_by)
                 VALUES (?, ?, ?, ?, 1, ?)',
                [$client['name'], $client['base_url'], $client['contact_email'], hash('sha256', $token), (int) $adminId]
            );
            $clientId = $db->lastInsertId();
            self::replacePermissions($db, $clientId, $client['permissions']);
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollback();
            throw $e;
        }
        return [
            'success' => true,
            'message' => 'Client registered. Copy the token now; it will not be shown again.',
            'data' => self::publicClient($db, $clientId),
            'token' => $token,
        ];
    }

    public static function update($db, $id, array $data) {
        $clientId = self::parseId($id);
        $client = self::validateClient($data);
        self::requireClient($db, $clientId);

        $connection = $db->getConnection();
        $connection->begin_transaction();
        try {
            $db->execute(
                'UPDATE hris_api_clients SET name = ?, base_url = ?, contact_email = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
                [$client['name'], $client['base_url'], $client['contact_email'], $clientId]
            );
            self::replacePermissions($db, $clientId, $client['permissions']);
            $connection->commit();
        } catch (Throwable $e) {
            $connection->rollback();
            throw $e;
        }

        return ['success' => true, 'message' => 'Client details and permissions updated.', 'data' => self::publicClient($db, $clientId)];
    }

    public static function revoke($db, $id) {
        $clientId = self::parseId($id);
        self::requireClient($db, $clientId);
        $db->execute(
            'UPDATE hris_api_clients SET is_active = 0, revoked_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
            [$clientId]
        );
        return ['success' => true, 'message' => 'Client token revoked.'];
    }

    public static function regenerateToken($db, $id) {
        $clientId = self::parseId($id);
        self::requireClient($db, $clientId);
        $token = self::generateToken();
        $db->execute(
            'UPDATE hris_api_clients SET token_hash = ?, is_active = 1, revoked_at = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?',
            [hash('sha256', $token), $clientId]
        );
        return [
            'success' => true,
            'message' => 'Token regenerated. Copy it now; it will not be shown again.',
            'token' => $token,
        ];
    }

    public static function validateClient(array $data) {
        $name = trim((string) ($data['name'] ?? ''));
        $baseUrl = trim((string) ($data['base_url'] ?? ''));
        $contactEmail = trim((string) ($data['contact_email'] ?? ''));
        if ($name === '' || strlen($name) > 120) {
            throw new InvalidArgumentException('Client name is required and must be 120 characters or fewer.');
        }
        if ($baseUrl === '' || strlen($baseUrl) > 255) {
            throw new InvalidArgumentException('Client URL or domain is required and must be 255 characters or fewer.');
        }
        if (strpos($baseUrl, '://') === false) {
            $baseUrl = 'https://' . $baseUrl;
        }
        $parts = parse_url($baseUrl);
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL) || !$parts || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Client URL must be a valid HTTPS URL or domain.');
        }
        $baseUrl = rtrim($baseUrl, '/');
        if (strlen($baseUrl) > 255) {
            throw new InvalidArgumentException('Client URL or domain must be 255 characters or fewer.');
        }
        if ($contactEmail === '' || strlen($contactEmail) > 254 || !filter_var($contactEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('A valid client contact email is required.');
        }
        $permissions = $data['permissions'] ?? [];
        if (!is_array($permissions)) {
            throw new InvalidArgumentException('Select valid client permissions.');
        }
        foreach ($permissions as $permission) {
            if (!is_string($permission) || !in_array($permission, self::PERMISSIONS, true)) {
                throw new InvalidArgumentException('Select valid client permissions.');
            }
        }
        $permissions = array_values(array_unique($permissions));

        return [
            'name' => $name,
            'base_url' => $baseUrl,
            'contact_email' => $contactEmail,
            'permissions' => $permissions,
        ];
    }

    public static function generateToken() {
        return 'hris_' . bin2hex(random_bytes(32));
    }

    private static function replacePermissions($db, $clientId, array $permissions) {
        $db->execute('DELETE FROM hris_api_client_permissions WHERE client_id = ?', [(int) $clientId]);
        foreach ($permissions as $permission) {
            $db->execute(
                'INSERT INTO hris_api_client_permissions (client_id, permission) VALUES (?, ?)',
                [(int) $clientId, $permission]
            );
        }
    }

    private static function publicClient($db, $clientId) {
        $client = $db->getRow(
            'SELECT id, name, base_url, contact_email, is_active, created_at, updated_at, revoked_at, last_used_at
             FROM hris_api_clients WHERE id = ?',
            [(int) $clientId]
        );
        $client['permissions'] = $db->getResults(
            'SELECT permission FROM hris_api_client_permissions WHERE client_id = ? ORDER BY permission',
            [(int) $clientId]
        );
        $client['permissions'] = array_column($client['permissions'], 'permission');
        return $client;
    }

    private static function requireClient($db, $clientId) {
        if (!$db->getRow('SELECT id FROM hris_api_clients WHERE id = ?', [$clientId])) {
            throw new InvalidArgumentException('Client not found.');
        }
    }

    private static function parseId($id) {
        if (!is_scalar($id) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)) {
            throw new InvalidArgumentException('A valid client ID is required.');
        }
        $validated = filter_var((string) $id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($validated === false) {
            throw new InvalidArgumentException('A valid client ID is required.');
        }
        return $validated;
    }
}
