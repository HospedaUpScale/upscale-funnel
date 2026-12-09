-- Migration 0046 (frente 3, CRM): ficha do cliente, notas e tarefas da agência.
-- Todo workspace cliente aparece no CRM mesmo sem linha aqui: a ficha é criada sob demanda.
CREATE TABLE IF NOT EXISTS client_profiles (
    workspace_id INT UNSIGNED NOT NULL PRIMARY KEY,
    manager_user_id INT UNSIGNED NULL,
    stage VARCHAR(20) NOT NULL DEFAULT 'onboarding',
    raffle_platform VARCHAR(80) NULL,
    health_score TINYINT UNSIGNED NULL,
    health_updated_at DATETIME NULL,
    last_contact_at DATETIME NULL,
    contact_name VARCHAR(120) NULL,
    contact_whatsapp VARCHAR(30) NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_client_profiles_manager (manager_user_id),
    KEY idx_client_profiles_stage (stage)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_notes (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    author_name VARCHAR(160) NULL,
    kind VARCHAR(20) NOT NULL DEFAULT 'note',
    body TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_client_notes_ws (workspace_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_tasks (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    workspace_id INT UNSIGNED NOT NULL,
    title VARCHAR(200) NOT NULL,
    assignee_user_id INT UNSIGNED NULL,
    due_date DATE NULL,
    done TINYINT(1) NOT NULL DEFAULT 0,
    done_at DATETIME NULL,
    done_by_user_id INT UNSIGNED NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_by_name VARCHAR(160) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_client_tasks_ws (workspace_id, done, due_date),
    KEY idx_client_tasks_assignee (assignee_user_id, done)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
