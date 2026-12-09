<?php

namespace App\Errors;

use PDO;

/**
 * Consultas da tela Central de erros (api/admin/v2/erros.php).
 * $allowed = null → vê todos os clientes (super admin); array de ids → só esses workspaces.
 */
class ErrorCenter
{
    public const TABS = [
        'abertos'    => ['novo', 'investigando'],
        'resolvidos' => ['resolvido'],
        'ignorados'  => ['ignorado'],
    ];
    public const PERIODS = ['24h' => 86400, '7d' => 604800, '30d' => 2592000, '90d' => 7776000];

    public function __construct(private PDO $pdo) {}

    private function scope(?array $allowed, string $col, array &$args): string
    {
        if ($allowed === null) return '1=1';
        $ids = array_values(array_unique(array_map('intval', $allowed)));
        if (!$ids) return '1=0';
        foreach ($ids as $id) $args[] = $id;
        return $col . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }

    /** Lista de grupos + contagem por aba. */
    public function list(?array $allowed, array $f = []): array
    {
        $tab = isset(self::TABS[$f['tab'] ?? '']) ? $f['tab'] : 'abertos';
        $args = [];
        $where = [$this->scope($allowed, 'g.workspace_id', $args)];
        if (!empty($f['workspace_id'])) { $where[] = 'g.workspace_id = ?'; $args[] = (int)$f['workspace_id']; }
        if (!empty($f['severity']) && in_array($f['severity'], Recorder::SEVERITIES, true)) { $where[] = 'g.severity = ?'; $args[] = $f['severity']; }
        if (!empty($f['period']) && isset(self::PERIODS[$f['period']])) { $where[] = 'g.last_seen_at >= ?'; $args[] = gmdate('Y-m-d H:i:s', time() - self::PERIODS[$f['period']]); }
        if (!empty($f['since']) && !empty($f['until'])) { $where[] = 'g.last_seen_at >= ? AND g.last_seen_at < ?'; $args[] = $f['since']; $args[] = $f['until']; }
        if (!empty($f['q'])) { $where[] = '(g.title LIKE ? OR g.message LIKE ? OR w.name LIKE ?)'; $q = '%' . mb_substr((string)$f['q'], 0, 60) . '%'; array_push($args, $q, $q, $q); }

        // Contagem por aba (mesmos filtros, sem o de status).
        $countSql = 'SELECT g.status, COUNT(*) AS n FROM error_groups g LEFT JOIN workspaces w ON w.id = g.workspace_id WHERE ' . implode(' AND ', $where) . ' GROUP BY g.status';
        $st = $this->pdo->prepare($countSql);
        $st->execute($args);
        $byStatus = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byStatus[$r['status']] = (int)$r['n'];
        $counts = [];
        foreach (self::TABS as $t => $sts) $counts[$t] = array_sum(array_map(fn($s) => $byStatus[$s] ?? 0, $sts));

        // Resumo dos abertos (números do topo da tela).
        $st = $this->pdo->prepare("SELECT COUNT(*) AS n, SUM(CASE WHEN g.severity = 'critical' THEN 1 ELSE 0 END) AS crit,
                SUM(g.affected_people) AS people, SUM(CASE WHEN g.assignee_user_id IS NULL AND g.assignee_name IS NULL THEN 1 ELSE 0 END) AS unassigned
            FROM error_groups g LEFT JOIN workspaces w ON w.id = g.workspace_id WHERE " . implode(' AND ', $where) . " AND g.status IN ('novo','investigando')");
        $st->execute($args);
        $s = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $summary = ['open' => (int)($s['n'] ?? 0), 'critical' => (int)($s['crit'] ?? 0), 'people' => (int)($s['people'] ?? 0), 'unassigned' => (int)($s['unassigned'] ?? 0)];

        $statuses = self::TABS[$tab];
        $where[] = 'g.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
        $listArgs = array_merge($args, $statuses);
        $order = $tab === 'abertos'
            ? "CASE g.severity WHEN 'critical' THEN 0 WHEN 'high' THEN 1 WHEN 'medium' THEN 2 ELSE 3 END, g.last_seen_at DESC"
            : 'g.updated_at DESC';
        $limit = max(1, min(200, (int)($f['limit'] ?? 100)));
        $sql = "SELECT g.id, g.workspace_id, w.name AS workspace_name, g.kind, g.step, g.title, g.message, g.severity, g.status,
                g.occurrences, g.affected_people, g.first_seen_at, g.last_seen_at, g.assignee_user_id, g.assignee_name, g.resolved_at
            FROM error_groups g LEFT JOIN workspaces w ON w.id = g.workspace_id
            WHERE " . implode(' AND ', $where) . " ORDER BY $order LIMIT $limit";
        $st = $this->pdo->prepare($sql);
        $st->execute($listArgs);
        $now = time();
        $rows = array_map(fn($r) => $this->shapeGroup($r, $now), $st->fetchAll(PDO::FETCH_ASSOC));
        return ['tab' => $tab, 'counts' => $counts, 'summary' => $summary, 'groups' => $rows];
    }

    /** Número para o selo do menu: grupos abertos críticos/altos dos clientes visíveis. */
    public function badge(?array $allowed): int
    {
        $args = [];
        $sql = "SELECT COUNT(*) FROM error_groups WHERE status IN ('novo','investigando') AND severity IN ('critical','high') AND " . $this->scope($allowed, 'workspace_id', $args);
        $st = $this->pdo->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    }

    public function find(int $id, ?array $allowed): ?array
    {
        $st = $this->pdo->prepare('SELECT g.*, w.name AS workspace_name FROM error_groups g LEFT JOIN workspaces w ON w.id = g.workspace_id WHERE g.id = ?');
        $st->execute([$id]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) return null;
        if ($allowed !== null && !in_array((int)$g['workspace_id'], array_map('intval', $allowed), true)) return null;
        return $g;
    }

    public function detail(array $g): array
    {
        $id = (int)$g['id'];
        $out = $this->shapeGroup($g, time());
        $out['explanation'] = Recorder::meta((string)$g['kind'])['explanation'];

        $ticket = $this->averageTicket((int)$g['workspace_id']);
        $out['average_ticket'] = $ticket;
        $out['value_at_risk'] = round($ticket * (int)$g['affected_people'], 2);

        foreach (['device' => 'devices', 'browser' => 'browsers', 'os' => 'systems', 'utm_source' => 'sources'] as $col => $key) {
            $st = $this->pdo->prepare("SELECT $col AS label, COUNT(DISTINCT session_id) AS n FROM error_events WHERE group_id = ? AND $col IS NOT NULL GROUP BY $col ORDER BY n DESC LIMIT 4");
            $st->execute([$id]);
            $out[$key] = array_map(fn($r) => ['label' => (string)$r['label'], 'n' => (int)$r['n']], $st->fetchAll(PDO::FETCH_ASSOC));
        }

        $st = $this->pdo->prepare('SELECT * FROM error_events WHERE group_id = ? ORDER BY created_at DESC, id DESC LIMIT 1');
        $st->execute([$id]);
        $ex = $st->fetch(PDO::FETCH_ASSOC);
        $out['example'] = $ex ? $this->shapeEvent($ex) : null;

        // Pessoas afetadas recentes (sessões anônimas), mais recente primeiro.
        $st = $this->pdo->prepare('SELECT session_id, MAX(created_at) AS last_at, COUNT(*) AS n, MAX(device) AS device, MAX(browser) AS browser
            FROM error_events WHERE group_id = ? GROUP BY session_id ORDER BY last_at DESC LIMIT 8');
        $st->execute([$id]);
        $out['sessions'] = array_map(fn($r) => [
            'session' => $r['session_id'], 'label' => $this->personLabel($r['session_id']), 'last_at' => self::iso($r['last_at']),
            'occurrences' => (int)$r['n'], 'device' => $r['device'], 'browser' => $r['browser'],
        ], $st->fetchAll(PDO::FETCH_ASSOC));

        // Ocorrências por dia (últimos 14 dias) para a mini linha do tempo.
        $since = gmdate('Y-m-d H:i:s', time() - 14 * 86400);
        $st = $this->pdo->prepare('SELECT substr(created_at, 1, 10) AS d, COUNT(*) AS n FROM error_events WHERE group_id = ? AND created_at >= ? GROUP BY substr(created_at, 1, 10)');
        $st->execute([$id, $since]);
        $byDay = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $byDay[$r['d']] = (int)$r['n'];
        $out['daily'] = [];
        for ($i = 13; $i >= 0; $i--) { $d = gmdate('Y-m-d', time() - $i * 86400); $out['daily'][] = ['date' => $d, 'n' => $byDay[$d] ?? 0]; }
        return $out;
    }

    /** Linha do tempo de uma pessoa afetada: erros + jornada da mesma sessão, no mesmo cliente. */
    public function timeline(array $g, string $session): array
    {
        $session = Recorder::cleanSession($session);
        $st = $this->pdo->prepare('SELECT * FROM error_events WHERE session_id = ? AND workspace_id = ? ORDER BY created_at ASC, id ASC LIMIT 80');
        $st->execute([$session, (int)$g['workspace_id']]);
        $events = array_map(fn($r) => $this->shapeEvent($r, (int)$g['id']), $st->fetchAll(PDO::FETCH_ASSOC));
        return ['session' => $session, 'label' => $this->personLabel($session), 'events' => $events];
    }

    public function setStatus(int $id, string $status): void
    {
        if (!in_array($status, Recorder::STATUSES, true)) throw new \InvalidArgumentException('Situação inválida.');
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->prepare('UPDATE error_groups SET status = ?, resolved_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, $status === 'resolvido' ? $now : null, $now, $id]);
    }

    public function assign(int $id, ?int $userId, ?string $name): void
    {
        $now = gmdate('Y-m-d H:i:s');
        // Atribuir a alguém tira o erro de "novo": passa a "investigando".
        $this->pdo->prepare("UPDATE error_groups SET assignee_user_id = ?, assignee_name = ?, updated_at = ?,
            status = CASE WHEN ? IS NOT NULL AND status = 'novo' THEN 'investigando' ELSE status END WHERE id = ?")
            ->execute([$userId, $name !== null ? mb_substr($name, 0, 120) : null, $now, $userId, $id]);
    }

    /** Ticket médio do cliente: média dos pedidos pagos (90 dias) → preço das ofertas ativas → média geral. */
    public function averageTicket(int $workspaceId): float
    {
        $since = gmdate('Y-m-d H:i:s', time() - 90 * 86400);
        try {
            if ($workspaceId > 0) {
                $st = $this->pdo->prepare("SELECT AVG(total_amount) FROM orders WHERE workspace_id = ? AND status = 'paid' AND created_at >= ?");
                $st->execute([$workspaceId, $since]);
                $v = (float)$st->fetchColumn();
                if ($v > 0) return round($v, 2);
                $st = $this->pdo->prepare('SELECT AVG(price) FROM upsell_offers WHERE workspace_id = ? AND is_active = 1');
                $st->execute([$workspaceId]);
                $v = (float)$st->fetchColumn();
                if ($v > 0) return round($v, 2);
            }
            $st = $this->pdo->prepare("SELECT AVG(total_amount) FROM orders WHERE status = 'paid' AND created_at >= ?");
            $st->execute([$since]);
            return round((float)$st->fetchColumn(), 2);
        } catch (\Throwable $e) {
            return 0.0;
        }
    }

    /** Usuários que podem ser responsáveis: equipe da agência (super admin) + usuários dos clientes visíveis. */
    public function assignees(?array $allowed): array
    {
        try {
            $args = [];
            if ($allowed === null) {
                // Super admin: a equipe da agência (vínculo com o workspace da agência ou papel super_admin).
                $sql = "SELECT DISTINCT u.id, u.name FROM users u JOIN workspace_memberships m ON m.user_id = u.id
                        LEFT JOIN workspaces w ON w.id = m.workspace_id
                        WHERE m.role = 'super_admin' OR w.type = 'super_admin' ORDER BY u.name LIMIT 200";
            } else {
                // Cliente/parceiro não vê a equipe interna da agência, só as pessoas dos próprios workspaces.
                $sql = 'SELECT DISTINCT u.id, u.name FROM users u JOIN workspace_memberships m ON m.user_id = u.id WHERE ' . $this->scope($allowed, 'm.workspace_id', $args) . ' ORDER BY u.name LIMIT 200';
            }
            $st = $this->pdo->prepare($sql);
            $st->execute($args);
            $users = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $users[(int)$r['id']] = (string)$r['name'];
            // Equipe da agência (Gestor de contas / Operador, frente 1). Tabela pode ainda não existir.
            try {
                $tm = $allowed === null
                    ? $this->pdo->query('SELECT u.id, u.name FROM users u JOIN team_members t ON t.user_id = u.id')
                    : null;
                if ($tm) foreach ($tm->fetchAll(PDO::FETCH_ASSOC) as $r) $users[(int)$r['id']] = (string)$r['name'];
            } catch (\Throwable $e) {
            }
            asort($users, SORT_NATURAL | SORT_FLAG_CASE);
            $out = [];
            foreach ($users as $id => $name) $out[] = ['id' => $id, 'name' => $name];
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function shapeGroup(array $r, int $now): array
    {
        $last = strtotime(($r['last_seen_at'] ?? '') . ' UTC') ?: $now;
        return [
            'id' => (int)$r['id'],
            'workspace_id' => (int)$r['workspace_id'],
            'workspace_name' => $r['workspace_name'] ?? ((int)$r['workspace_id'] === 0 ? 'Sistema (sem cliente)' : 'Cliente #' . $r['workspace_id']),
            'kind' => $r['kind'], 'step' => $r['step'], 'title' => $r['title'], 'message' => $r['message'],
            'severity' => $r['severity'], 'status' => $r['status'],
            'occurrences' => (int)$r['occurrences'], 'affected_people' => (int)$r['affected_people'],
            'first_seen_at' => self::iso($r['first_seen_at'] ?? null), 'last_seen_at' => self::iso($r['last_seen_at'] ?? null),
            'last_seen_ago' => max(0, $now - $last),
            'assignee' => !empty($r['assignee_user_id']) || !empty($r['assignee_name']) ? ['id' => $r['assignee_user_id'] !== null ? (int)$r['assignee_user_id'] : null, 'name' => $r['assignee_name']] : null,
            'resolved_at' => self::iso($r['resolved_at'] ?? null),
        ];
    }

    private function shapeEvent(array $r, ?int $groupId = null): array
    {
        $detail = $r['detail'] ? json_decode((string)$r['detail'], true) : null;
        return [
            'id' => (int)$r['id'],
            'type' => $r['kind'],
            'event' => $r['event'],
            'label' => $r['kind'] === 'error' ? Recorder::meta((string)$r['event'])['title'] : self::journeyLabel((string)$r['event']),
            'is_this_error' => $groupId !== null && (int)$r['group_id'] === $groupId,
            'step' => $r['step'],
            'at' => self::iso($r['created_at']),
            'device' => $r['device'], 'browser' => $r['browser'], 'os' => $r['os'],
            'utm_source' => $r['utm_source'], 'utm_campaign' => $r['utm_campaign'], 'origin' => $r['origin'],
            'offer_id' => $r['offer_id'] !== null ? (int)$r['offer_id'] : null,
            'detail' => is_array($detail) ? $detail : null,
        ];
    }

    public static function journeyLabel(string $e): string
    {
        return [
            'view' => 'Abriu a página da oferta', 'reveal' => 'Raspou ou girou e viu a oferta', 'cta_click' => 'Tocou no botão de comprar',
            'pix_ok' => 'O Pix foi gerado', 'pix_error' => 'O Pix voltou com erro', 'pix_open' => 'A janela do Pix abriu',
            'paid' => 'Pagou o Pix', 'decline' => 'Recusou a oferta', 'video_play' => 'Começou a ver o vídeo', 'leave' => 'Saiu da página',
        ][$e] ?? $e;
    }

    private function personLabel(string $session): string
    {
        return (str_starts_with($session, 'srv:') ? 'Comprador ' : 'Pessoa ') . strtoupper(substr(preg_replace('/[^a-z0-9]/i', '', substr($session, 4)) ?: $session, 0, 5));
    }

    /** Horário gravado em UTC → ISO 8601 com Z (o navegador mostra no fuso de quem vê). */
    public static function iso(?string $utc): ?string
    {
        if (!$utc) return null;
        $t = strtotime($utc . ' UTC');
        return $t ? gmdate('Y-m-d\TH:i:s\Z', $t) : null;
    }
}
