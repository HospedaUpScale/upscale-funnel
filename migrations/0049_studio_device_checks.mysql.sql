-- Migration 0049 (Frente 7 · Estúdio de páginas): checagem automática por aparelho e links de prévia para o celular.
-- device_checks: uma linha por aparelho em cada checagem (run_id agrupa os aparelhos da mesma rodada).
CREATE TABLE IF NOT EXISTS device_checks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    offer_id INT UNSIGNED NOT NULL,
    run_id VARCHAR(32) NOT NULL,
    device VARCHAR(32) NOT NULL,
    width SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    height SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    status VARCHAR(8) NOT NULL DEFAULT 'ok',
    reasons TEXT NULL,
    version VARCHAR(40) NULL,
    checked_by INT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_device_checks_offer (workspace_id, offer_id, created_at),
    KEY idx_device_checks_run (run_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- studio_preview_links: link curto e temporário da prévia do rascunho ("Abrir no meu celular").
CREATE TABLE IF NOT EXISTS studio_preview_links (
    token VARCHAR(64) NOT NULL PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    offer_id INT UNSIGNED NOT NULL,
    expires_at DATETIME NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_studio_preview_offer (workspace_id, offer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
