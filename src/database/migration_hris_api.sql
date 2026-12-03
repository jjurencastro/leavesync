CREATE TABLE IF NOT EXISTS hris_api_rate_limit (
    id TINYINT PRIMARY KEY,
    window_start BIGINT NOT NULL,
    request_count INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hris_api_clients (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(120) NOT NULL,
    base_url VARCHAR(255) NOT NULL,
    contact_email VARCHAR(254) NOT NULL,
    token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    is_active BOOLEAN NOT NULL DEFAULT TRUE,
    created_by INT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    revoked_at TIMESTAMP NULL DEFAULT NULL,
    last_used_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_hris_api_clients_token_hash (token_hash),
    INDEX idx_hris_api_clients_active (is_active),
    CONSTRAINT fk_hris_api_clients_created_by FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hris_api_client_permissions (
    client_id INT UNSIGNED NOT NULL,
    permission ENUM('employee_info', 'leave_balance', 'leave_history') NOT NULL,
    PRIMARY KEY (client_id, permission),
    CONSTRAINT fk_hris_api_client_permissions_client FOREIGN KEY (client_id) REFERENCES hris_api_clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
