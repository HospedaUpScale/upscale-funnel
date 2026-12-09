<?php

namespace App\Crm;

use PDO;

/** Tarefas da ficha do cliente: título, responsável, prazo e feito. */
class ClientTaskRepository
{
    public function __construct(private PDO $pdo) {}

    public function create(int $workspaceId, string $title, ?int $assigneeId = null, ?string $dueDate = null, ?int $createdBy = null, ?string $createdByName = null): array
    {
        $title = trim($title);
        if ($title === '') throw new \InvalidArgumentException('Dê um título para a tarefa.');
        $dueDate = $dueDate !== null && trim($dueDate) !== '' ? trim($dueDate) : null;
        if ($dueDate !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) throw new \InvalidArgumentException('Prazo inválido.');
        $st = $this->pdo->prepare('INSERT INTO client_tasks (workspace_id, title, assignee_user_id, due_date, done, created_by_user_id, created_by_name, created_at) VALUES (?, ?, ?, ?, 0, ?, ?, ?)');
        $st->execute([$workspaceId, mb_substr($title, 0, 200), $assigneeId ?: null, $dueDate, $createdBy ?: null, $createdByName ? mb_substr($createdByName, 0, 160) : null, ClientProfileRepository::now()]);
        return $this->find((int)$this->pdo->lastInsertId());
    }

    public function find(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM client_tasks WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? self::row($r) : null;
    }

    /** Marca (ou desmarca) como feita. Devolve a tarefa ou null se não for do workspace. */
    public function setDone(int $taskId, int $workspaceId, bool $done, ?int $userId = null): ?array
    {
        $st = $this->pdo->prepare('UPDATE client_tasks SET done = ?, done_at = ?, done_by_user_id = ? WHERE id = ? AND workspace_id = ?');
        $st->execute([$done ? 1 : 0, $done ? ClientProfileRepository::now() : null, $done ? ($userId ?: null) : null, $taskId, $workspaceId]);
        $t = $this->find($taskId);
        return $t && $t['workspace_id'] === $workspaceId ? $t : null;
    }

    /** Abertas primeiro (prazo mais próximo antes, sem prazo por último), depois as feitas recentes. */
    public function forWorkspace(int $workspaceId, int $limit = 100): array
    {
        $st = $this->pdo->prepare('SELECT * FROM client_tasks WHERE workspace_id = ?
            ORDER BY done ASC, CASE WHEN due_date IS NULL THEN 1 ELSE 0 END ASC, due_date ASC, id DESC LIMIT ' . max(1, min(500, $limit)));
        $st->execute([$workspaceId]);
        return array_map([self::class, 'row'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Próxima tarefa aberta de cada workspace (para a coluna "Próximo passo"). @return array<int,array> */
    public function nextOpen(array $workspaceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $workspaceIds))));
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $st = $this->pdo->prepare('SELECT * FROM client_tasks WHERE done = 0 AND workspace_id IN (' . ClientProfileRepository::marks($chunk) . ')
                ORDER BY CASE WHEN due_date IS NULL THEN 1 ELSE 0 END ASC, due_date ASC, id ASC');
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ws = (int)$r['workspace_id'];
                if (!isset($out[$ws])) $out[$ws] = self::row($r);
            }
        }
        return $out;
    }

    private static function row(array $r): array
    {
        return ['id' => (int)$r['id'], 'workspace_id' => (int)$r['workspace_id'], 'title' => $r['title'],
            'assignee_user_id' => $r['assignee_user_id'] !== null ? (int)$r['assignee_user_id'] : null,
            'due_date' => $r['due_date'] ? substr((string)$r['due_date'], 0, 10) : null, 'done' => (bool)(int)$r['done'],
            'done_at' => $r['done_at'], 'created_by_name' => $r['created_by_name'], 'created_at' => $r['created_at']];
    }
}
