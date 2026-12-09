-- Frente 1 (upScale 2.0): papéis de equipe da agência e clientes atribuídos.
-- team_members.role: 'account_manager' (Gestor de contas) ou 'operator' (Operador); NULL = só registro de último acesso
-- (super admins continuam vindo do vínculo super_admin no workspace administrativo).
CREATE TABLE IF NOT EXISTS team_members (
    user_id INT UNSIGNED NOT NULL PRIMARY KEY,
    role VARCHAR(30) NULL,
    last_login_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_team_members_role (role),
    CONSTRAINT fk_team_members_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS team_assignments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL,
    workspace_id INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uk_team_assignment (user_id, workspace_id),
    KEY idx_team_assignments_ws (workspace_id),
    CONSTRAINT fk_team_assign_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_team_assign_ws FOREIGN KEY (workspace_id) REFERENCES workspaces(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
