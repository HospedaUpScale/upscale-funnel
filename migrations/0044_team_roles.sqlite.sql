-- Frente 1 (upScale 2.0): papéis de equipe da agência e clientes atribuídos.
-- team_members.role: 'account_manager' (Gestor de contas) ou 'operator' (Operador); NULL = só registro de último acesso
-- (super admins continuam vindo do vínculo super_admin no workspace administrativo).
CREATE TABLE IF NOT EXISTS team_members (
    user_id INTEGER NOT NULL PRIMARY KEY,
    role TEXT NULL,
    last_login_at TEXT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_team_members_role ON team_members(role);

CREATE TABLE IF NOT EXISTS team_assignments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    workspace_id INTEGER NOT NULL,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (user_id, workspace_id),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_team_assignments_ws ON team_assignments(workspace_id);
