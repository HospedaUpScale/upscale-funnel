-- Migration 0047 (Frente 5 - Alertas): regras configuráveis e alertas disparados.
-- As regras padrão são criadas pelo próprio motor (src/Alerts/Engine.php) na primeira rodada.
CREATE TABLE IF NOT EXISTS alert_rules (
    rule_key VARCHAR(60) NOT NULL PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    severity VARCHAR(10) NOT NULL DEFAULT 'atencao',
    params TEXT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    state MEDIUMTEXT NULL,
    last_run_at DATETIME NULL,
    last_status VARCHAR(20) NULL,
    last_message VARCHAR(500) NULL,
    updated_by VARCHAR(190) NULL,
    updated_at DATETIME NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS alerts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    rule_key VARCHAR(60) NOT NULL,
    workspace_id INT UNSIGNED NULL,
    title VARCHAR(255) NOT NULL,
    detail VARCHAR(1000) NULL,
    severity VARCHAR(10) NOT NULL DEFAULT 'atencao',
    status VARCHAR(10) NOT NULL DEFAULT 'aberto',
    dedupe_key VARCHAR(190) NOT NULL,
    action_label VARCHAR(60) NULL,
    action_url VARCHAR(500) NULL,
    occurrences INT UNSIGNED NOT NULL DEFAULT 1,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    seen_by VARCHAR(190) NULL,
    seen_at DATETIME NULL,
    resolved_by VARCHAR(190) NULL,
    resolved_at DATETIME NULL,
    notified_at DATETIME NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_alerts_dedupe (dedupe_key, status),
    INDEX idx_alerts_status (status, severity, last_seen_at),
    INDEX idx_alerts_ws (workspace_id, status),
    INDEX idx_alerts_rule (rule_key, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
