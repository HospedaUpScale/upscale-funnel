<?php

namespace App\Repositories;

use App\Database\Connection;
use App\Tenancy\Workspace;
use PDO;

class WorkspaceRepository
{
    private PDO $pdo;

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? Connection::make();
    }

    public function findById(int $id): ?Workspace
    {
        $stmt = $this->pdo->prepare("SELECT * FROM workspaces WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? Workspace::fromRow($row) : null;
    }

    public function findBySlug(string $slug): ?Workspace
    {
        $stmt = $this->pdo->prepare("SELECT * FROM workspaces WHERE slug = ?");
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        return $row ? Workspace::fromRow($row) : null;
    }

    public function findByCustomDomain(string $domain): ?Workspace
    {
        $domain = strtolower(trim($domain));
        if (str_starts_with($domain, 'www.')) {
            $domain = substr($domain, 4);
        }

        try {
            $stmt = $this->pdo->prepare("SELECT w.* FROM workspaces w INNER JOIN custom_domains d ON d.workspace_id = w.id WHERE d.domain = ? AND d.status = 'active' LIMIT 1");
            $stmt->execute([$domain]);
            $row = $stmt->fetch();
            if ($row) {
                return Workspace::fromRow($row);
            }
        } catch (\PDOException $e) {
        }

        $stmt = $this->pdo->prepare("SELECT * FROM workspaces WHERE custom_domain = ?");
        $stmt->execute([$domain]);
        $row = $stmt->fetch();
        return $row ? Workspace::fromRow($row) : null;
    }

    /**
     * Workspace dono de um card de comprador (order_access_tokens.token, ex.: "tk_...").
     * Usado quando a página da oferta abre num domínio que não é de nenhum cliente:
     * o token do pedido diz a qual workspace a venda pertence.
     */
    public function findByCardToken(string $token): ?Workspace
    {
        $token = trim($token);
        if ($token === '' || strlen($token) > 64 || !preg_match('/^[A-Za-z0-9_\-]+$/', $token)) {
            return null;
        }
        try {
            $stmt = $this->pdo->prepare("SELECT w.* FROM workspaces w INNER JOIN order_access_tokens t ON t.workspace_id = w.id WHERE t.token = ? AND w.status = 'active' LIMIT 1");
            $stmt->execute([$token]);
            $row = $stmt->fetch();
            return $row ? Workspace::fromRow($row) : null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    public function findByAdminTokenHash(string $hash): ?Workspace
    {
        $stmt = $this->pdo->prepare("SELECT * FROM workspaces WHERE admin_token_hash = ?");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        return $row ? Workspace::fromRow($row) : null;
    }

    public function findByApiTokenHash(string $hash): ?Workspace
    {
        $stmt = $this->pdo->prepare("SELECT * FROM workspaces WHERE api_token_hash = ?");
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if ($row) return Workspace::fromRow($row);
        // Token anterior: vale por 24 h depois da troca (D-34), para a plataforma da rifa não parar de vender.
        try {
            $stmt = $this->pdo->prepare('SELECT * FROM workspaces WHERE api_token_prev_hash = ? AND api_token_prev_until > ?');
            $stmt->execute([$hash, gmdate('Y-m-d H:i:s')]);
            $row = $stmt->fetch();
        } catch (\PDOException $e) {
            return null; // banco ainda sem a migration 0069
        }
        return $row ? Workspace::fromRow($row) : null;
    }

    public function all(): array
    {
        $stmt = $this->pdo->query("SELECT * FROM workspaces ORDER BY id ASC");
        $workspaces = [];
        while ($row = $stmt->fetch()) {
            $workspaces[] = Workspace::fromRow($row);
        }
        return $workspaces;
    }

    public function findDescendants(int $workspaceId): array
    {
        // Iterative fetch to stay compatible with MySQL 5.7 and SQLite
        $result = [];
        $queue = [$workspaceId];
        $visited = [];

        while (!empty($queue)) {
            $currentId = array_shift($queue);
            if (isset($visited[$currentId])) continue;
            $visited[$currentId] = true;

            $stmt = $this->pdo->prepare("SELECT * FROM workspaces WHERE parent_id = ?");
            $stmt->execute([$currentId]);
            while ($row = $stmt->fetch()) {
                $ws = Workspace::fromRow($row);
                $result[] = $ws;
                $queue[] = $ws->id;
            }
        }

        return $result;
    }

    public function create(array $data): Workspace
    {
        $stmt = $this->pdo->prepare("
            INSERT INTO workspaces (
                parent_id, type, name, slug, custom_domain, document,
                api_token_hash, admin_token_hash, gateway_provider, gateway_credentials,
                split_recipient_id, status
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $creds = !empty($data['gateway_credentials'])
            ? (is_string($data['gateway_credentials']) ? $data['gateway_credentials'] : json_encode($data['gateway_credentials']))
            : null;

        $stmt->execute([
            $data['parent_id'] ?? null,
            $data['type'] ?? 'merchant',
            $data['name'],
            $data['slug'],
            $data['custom_domain'] ?? null,
            $data['document'] ?? null,
            $data['api_token_hash'],
            $data['admin_token_hash'],
            $data['gateway_provider'] ?? 'mock',
            $creds,
            $data['split_recipient_id'] ?? null,
            $data['status'] ?? 'active'
        ]);

        $id = (int)$this->pdo->lastInsertId();
        return $this->findById($id);
    }

    /** Gera um novo token de API para o workspace e salva o hash. Retorna o token em claro (uma vez). */
    public function rotateApiToken(int $workspaceId): string
    {
        $raw = 'ups_api_' . bin2hex(random_bytes(20));
        $this->replaceApiTokenHash($workspaceId, hash('sha256', $raw));
        return $raw;
    }

    /** Por quantas horas o token anterior continua valendo depois da troca (decisão D-34, 17/12/2026). */
    public const PREVIOUS_TOKEN_HOURS = 24;

    /**
     * Troca o hash do token de API; o atual vira o anterior por PREVIOUS_TOKEN_HOURS. Só existe um anterior:
     * trocar de novo dentro da janela encerra na hora o mais antigo.
     */
    public function replaceApiTokenHash(int $workspaceId, string $newHash): void
    {
        $until = gmdate('Y-m-d H:i:s', time() + self::PREVIOUS_TOKEN_HOURS * 3600);
        // O anterior é gravado primeiro: no MySQL, o SET enxerga os valores já alterados na mesma instrução.
        $this->pdo->prepare('UPDATE workspaces SET api_token_prev_hash = api_token_hash, api_token_prev_until = ?, api_token_hash = ?,
            updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$until, $newHash, $workspaceId]);
    }

    /** Até quando o token anterior ainda vale (ISO 8601, UTC), ou null se não há anterior valendo. */
    public function previousApiTokenUntil(int $workspaceId): ?string
    {
        try {
            $st = $this->pdo->prepare('SELECT api_token_prev_until FROM workspaces WHERE id = ? AND api_token_prev_hash IS NOT NULL AND api_token_prev_until > ?');
            $st->execute([$workspaceId, gmdate('Y-m-d H:i:s')]);
            $until = $st->fetchColumn();
        } catch (\PDOException $e) {
            return null;
        }
        return $until ? gmdate('c', strtotime($until . ' UTC')) : null;
    }

    /** Encerra o token anterior na hora (ex.: o token vazou). */
    public function revokePreviousApiToken(int $workspaceId): void
    {
        $this->pdo->prepare('UPDATE workspaces SET api_token_prev_hash = NULL, api_token_prev_until = NULL WHERE id = ?')->execute([$workspaceId]);
    }
}
