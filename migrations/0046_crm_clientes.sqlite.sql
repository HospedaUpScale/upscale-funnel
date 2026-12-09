-- Migration 0046 (frente 3, CRM): ficha do cliente, notas e tarefas da agência.
-- Todo workspace cliente aparece no CRM mesmo sem linha aqui: a ficha é criada sob demanda.
CREATE TABLE IF NOT EXISTS client_profiles (
    workspace_id INTEGER NOT NULL PRIMARY KEY,
    manager_user_id INTEGER NULL,
    stage TEXT NOT NULL DEFAULT 'onboarding',
    raffle_platform TEXT NULL,
    health_score INTEGER NULL,
    health_updated_at TEXT NULL,
    last_contact_at TEXT NULL,
    contact_name TEXT NULL,
    contact_whatsapp TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_client_profiles_manager ON client_profiles (manager_user_id);
CREATE INDEX IF NOT EXISTS idx_client_profiles_stage ON client_profiles (stage);

CREATE TABLE IF NOT EXISTS client_notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    user_id INTEGER NULL,
    author_name TEXT NULL,
    kind TEXT NOT NULL DEFAULT 'note',
    body TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_client_notes_ws ON client_notes (workspace_id, created_at);

CREATE TABLE IF NOT EXISTS client_tasks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    workspace_id INTEGER NOT NULL,
    title TEXT NOT NULL,
    assignee_user_id INTEGER NULL,
    due_date TEXT NULL,
    done INTEGER NOT NULL DEFAULT 0,
    done_at TEXT NULL,
    done_by_user_id INTEGER NULL,
    created_by_user_id INTEGER NULL,
    created_by_name TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_client_tasks_ws ON client_tasks (workspace_id, done, due_date);
CREATE INDEX IF NOT EXISTS idx_client_tasks_assignee ON client_tasks (assignee_user_id, done);
