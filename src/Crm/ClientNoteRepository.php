<?php

namespace App\Crm;

use PDO;

/**
 * Notas da ficha do cliente. kind: note (nota comum), contact (contato com o cliente),
 * stage (mudou o estágio), manager (trocou o gestor), system (registro automático).
 */
class ClientNoteRepository
{
    public const KINDS = ['note', 'contact', 'stage', 'manager', 'system'];

    public function __construct(private PDO $pdo) {}

    public function add(int $workspaceId, string $body, string $kind = 'note', ?int $userId = null, ?string $authorName = null): array
    {
        $body = trim($body);
        if ($body === '') throw new \InvalidArgumentException('Escreva a nota.');
        if (!in_array($kind, self::KINDS, true)) $kind = 'note';
        $now = ClientProfileRepository::now();
        $st = $this->pdo->prepare('INSERT INTO client_notes (workspace_id, user_id, author_name, kind, body, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $st->execute([$workspaceId, $userId ?: null, $authorName ? mb_substr($authorName, 0, 160) : null, $kind, mb_substr($body, 0, 5000), $now]);
        return $this->find((int)$this->pdo->lastInsertId());
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM client_notes WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::row($r) : null;
    }

    public function forWorkspace(int $workspaceId, int $limit = 100): array
    {
        $st = $this->pdo->prepare('SELECT * FROM client_notes WHERE workspace_id = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, min(500, $limit)));
        $st->execute([$workspaceId]);
        return array_map([self::class, 'row'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function row(array $r): array
    {
        return ['id' => (int)$r['id'], 'workspace_id' => (int)$r['workspace_id'], 'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null,
            'author_name' => $r['author_name'], 'kind' => $r['kind'], 'body' => $r['body'], 'created_at' => $r['created_at']];
    }
}
