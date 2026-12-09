<?php

namespace App\Crm;

use PDO;

/**
 * Monta o CRM: workspaces clientes visíveis + ficha + números + próximo passo, e a ficha completa.
 * Cliente = workspace do tipo merchant (agência e parceiros white-label ficam de fora).
 */
class ClientDirectory
{
    private ClientProfileRepository $profiles;
    private ClientTaskRepository $tasks;
    private ClientNoteRepository $notes;
    private ClientStats $stats;

    public function __construct(private PDO $pdo, ?ClientStats $stats = null)
    {
        $this->profiles = new ClientProfileRepository($pdo);
        $this->tasks = new ClientTaskRepository($pdo);
        $this->notes = new ClientNoteRepository($pdo);
        $this->stats = $stats ?? new ClientStats($pdo);
    }

    /**
     * Workspaces clientes. $visible: null = todos; array = só estes ids.
     * @return array<int,array> por id
     */
    public function workspaces(?array $visible): array
    {
        if ($visible !== null && !$visible) return [];
        $sql = "SELECT w.id, w.parent_id, w.type, w.name, w.slug, w.custom_domain, w.status, w.created_at, p.name AS parent_name
            FROM workspaces w LEFT JOIN workspaces p ON p.id = w.parent_id WHERE w.type = 'merchant'";
        $args = [];
        if ($visible !== null) {
            $ids = array_values(array_unique(array_map('intval', $visible)));
            $sql .= ' AND w.id IN (' . ClientProfileRepository::marks($ids) . ')';
            $args = $ids;
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY w.name ASC');
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['domain'] = $r['custom_domain'] ?: null;
            $out[(int)$r['id']] = $r;
        }
        // Domínio principal ativo (custom_domains) quando houver.
        if ($out) {
            try {
                $ids = array_keys($out);
                foreach (array_chunk($ids, 500) as $chunk) {
                    $st = $this->pdo->prepare("SELECT workspace_id, domain, is_primary FROM custom_domains WHERE status = 'active' AND workspace_id IN ("
                        . ClientProfileRepository::marks($chunk) . ') ORDER BY is_primary DESC, id ASC');
                    $st->execute($chunk);
                    $seen = [];
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
                        $w = (int)$d['workspace_id'];
                        if (isset($seen[$w])) continue;
                        $seen[$w] = true;
                        $out[$w]['domain'] = $d['domain'];
                    }
                }
            } catch (\PDOException $e) {
            }
        }
        return $out;
    }

    /**
     * Pessoas que podem ser gestor: super admins da agência e a equipe (Gestor de contas / Operador, frente 1).
     * @return array<int,array{id:int,name:string,email:string,role:string}>
     */
    public function managers(): array
    {
        $roles = [];
        try {
            $st = $this->pdo->query("SELECT DISTINCT m.user_id FROM workspace_memberships m INNER JOIN workspaces w ON w.id = m.workspace_id
                WHERE m.role = 'super_admin' AND w.type = 'super_admin'");
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $roles[(int)$id] = 'super_admin';
        } catch (\PDOException $e) {
        }
        try {
            $st = $this->pdo->query("SELECT user_id, role FROM team_members WHERE role IN ('account_manager', 'operator')");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $roles[(int)$r['user_id']] = $roles[(int)$r['user_id']] ?? (string)$r['role'];
        } catch (\PDOException $e) {
            // sem a migração 0044: só super admins
        }
        if (!$roles) return [];
        $ids = array_keys($roles);
        $st = $this->pdo->prepare('SELECT id, name, email FROM users WHERE id IN (' . ClientProfileRepository::marks($ids) . ') ORDER BY name ASC');
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $out[(int)$u['id']] = ['id' => (int)$u['id'], 'name' => (string)($u['name'] ?: $u['email']), 'email' => (string)$u['email'], 'role' => $roles[(int)$u['id']]];
        }
        return $out;
    }

    /** Nome de cada usuário citado (gestores que não estão mais na equipe também aparecem). */
    public function userNames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) return [];
        $st = $this->pdo->prepare('SELECT id, name, email FROM users WHERE id IN (' . ClientProfileRepository::marks($ids) . ')');
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) $out[(int)$u['id']] = (string)($u['name'] ?: $u['email']);
        return $out;
    }

    /** Todas as linhas da lista (sem paginar). Guarda a saúde calculada na ficha. */
    public function rows(?array $visible): array
    {
        $ws = $this->workspaces($visible);
        if (!$ws) return [];
        $ids = array_keys($ws);
        $profiles = $this->profiles->many($ids);
        $stats = $this->stats->forWorkspaces($ids);
        $next = $this->tasks->nextOpen($ids);
        $names = $this->userNames(array_column($profiles, 'manager_user_id'));
        $now = $this->stats->nowUtc();
        $rows = [];
        foreach ($ws as $id => $w) {
            $row = ClientList::row($w, $profiles[$id], $stats[$id] ?? [], $next[$id] ?? null, $names, $now);
            if ($profiles[$id]['health_score'] !== $row['health']['score']) $this->profiles->saveHealth($id, $row['health']['score']);
            $rows[] = $row;
        }
        return $rows;
    }

    /** Ficha completa de um cliente (o acesso já foi conferido por quem chama). */
    public function detail(int $id): ?array
    {
        $ws = $this->workspaces([$id]);
        if (!$ws) return null;
        $w = $ws[$id];
        $profile = $this->profiles->get($id);
        $stats = $this->stats->forWorkspaces([$id])[$id] ?? [];
        $tasks = $this->tasks->forWorkspace($id);
        $open = array_values(array_filter($tasks, fn($t) => !$t['done']));
        $names = $this->userNames(array_merge([$profile['manager_user_id']], array_column($tasks, 'assignee_user_id')));
        $now = $this->stats->nowUtc();
        $row = ClientList::row($w, $profile, $stats, $open[0] ?? null, $names, $now);
        if ($profile['health_score'] !== $row['health']['score']) $this->profiles->saveHealth($id, $row['health']['score']);

        $health = HealthScore::compute([
            'sales_7d' => $row['sales_7d'], 'sales_prev_weekly_avg' => $row['sales_prev_weekly_avg'],
            'pix_generated_7d' => $row['pix_generated_7d'], 'pix_paid_7d' => $row['pix_paid_7d'],
            'alerts_available' => $stats['alerts_available'] ?? false, 'alerts_open' => $stats['alerts_open'] ?? 0,
            'alerts_critical' => $stats['alerts_critical'] ?? 0, 'days_since_contact' => $row['days_since_contact'],
        ]);

        $edits = $this->stats->pageEdits($id);
        $alerts = $this->stats->openAlerts($id);
        $notes = $this->notes->forWorkspace($id);
        $lastEdit = $edits[0] ?? null;
        $conv = $lastEdit ? $this->stats->conversionAround($id, (string)($lastEdit['updated_at'] ?: $lastEdit['created_at'])) : null;

        $days = $this->stats->days(ClientStats::SPARK_DAYS);
        $daily = $stats['daily'] ?? [];
        $chart = array_map(fn($d) => ['day' => $d, 'value' => (float)($daily[$d] ?? 0)], $days);

        foreach ($tasks as &$t) $t['assignee_name'] = $t['assignee_user_id'] ? ($names[$t['assignee_user_id']] ?? null) : null;
        unset($t);

        return [
            'client' => $row,
            'profile' => $profile,
            'health' => $health,
            'kpis' => [
                'sales_today' => $row['sales_today'],
                'sales_7d' => $row['sales_7d'],
                'delta_pct' => $row['delta_pct'],
                'pix_paid_7d' => $row['pix_paid_7d'],
                'pix_generated_7d' => $row['pix_generated_7d'],
                'pix_rate_7d' => $row['pix_rate_7d'],
                'booster' => $this->stats->boosterAcceptance($id),
            ],
            'chart' => ['days' => $chart, 'average' => round(($row['sales_prev_weekly_avg'] ?? 0) / 7, 2)],
            'funnel' => $this->stats->funnelToday($id),
            'tasks' => $tasks,
            'banner' => Timeline::criticalBanner($lastEdit, $conv, $alerts, $row['delta_pct'], $now),
            'timeline' => Timeline::merge($notes, $tasks, $edits, $alerts),
            'source' => $stats['source'] ?? 'orders',
        ];
    }

    public function profiles(): ClientProfileRepository { return $this->profiles; }
    public function tasks(): ClientTaskRepository { return $this->tasks; }
    public function notes(): ClientNoteRepository { return $this->notes; }
}
