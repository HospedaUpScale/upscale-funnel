<?php

namespace App\Crm;

/**
 * Regras puras da lista de clientes: monta a linha, aplica busca e filtros, conta os chips,
 * ordena e pagina. Sem banco, para ser testada direto.
 */
class ClientList
{
    public const FILTERS = [
        'all'        => 'Todos',
        'critical'   => 'Críticos',
        'falling'    => 'Caindo',
        'growing'    => 'Crescendo',
        'no_contact' => 'Sem contato há 7 dias',
    ];
    public const FALLING_PCT = -20.0;
    public const GROWING_PCT = 20.0;
    public const NO_CONTACT_DAYS = 7;
    public const SORTS = ['health', 'name', 'sales', 'delta', 'contact', 'pix'];

    /**
     * @param array $ws      workspace (id, name, type, slug, custom_domain, created_at)
     * @param array $profile ficha (ClientProfileRepository)
     * @param array $stats   números (ClientStats::forWorkspaces)
     */
    public static function row(array $ws, array $profile, array $stats, ?array $nextTask, array $managers, string $nowUtc): array
    {
        $days = null;
        if (!empty($profile['last_contact_at'])) {
            $days = (int)floor(max(0, strtotime($nowUtc . ' UTC') - strtotime($profile['last_contact_at'] . ' UTC')) / 86400);
        }
        $health = HealthScore::compute([
            'sales_7d' => $stats['sales_7d'] ?? 0, 'sales_prev_weekly_avg' => $stats['sales_prev_weekly_avg'] ?? 0,
            'pix_generated_7d' => $stats['pix_generated_7d'] ?? 0, 'pix_paid_7d' => $stats['pix_paid_7d'] ?? 0,
            'alerts_available' => $stats['alerts_available'] ?? false, 'alerts_open' => $stats['alerts_open'] ?? 0,
            'alerts_critical' => $stats['alerts_critical'] ?? 0, 'days_since_contact' => $days,
        ]);
        $mid = $profile['manager_user_id'] ?? null;
        $row = [
            'id' => (int)$ws['id'],
            'name' => (string)$ws['name'],
            'type' => (string)($ws['type'] ?? 'merchant'),
            'type_label' => !empty($ws['parent_id']) ? 'Subconta de parceiro' : 'Cliente direto',
            'parent_name' => $ws['parent_name'] ?? null,
            'domain' => $ws['domain'] ?? ($ws['custom_domain'] ?? null),
            'status' => (string)($ws['status'] ?? 'active'),
            'since' => $ws['created_at'] ?? null,
            'initials' => self::initials((string)$ws['name']),
            'manager' => $mid ? ['id' => $mid, 'name' => $managers[$mid] ?? ('Usuário #' . $mid)] : null,
            'stage' => $profile['stage'] ?? 'onboarding',
            'stage_label' => ClientProfileRepository::STAGE_LABELS[$profile['stage'] ?? 'onboarding'] ?? 'Onboarding',
            'raffle_platform' => $profile['raffle_platform'] ?? null,
            'contact_name' => $profile['contact_name'] ?? null,
            'contact_whatsapp' => $profile['contact_whatsapp'] ?? null,
            'sales_today' => (float)($stats['sales_today'] ?? 0),
            'sales_7d' => (float)($stats['sales_7d'] ?? 0),
            'sales_prev_weekly_avg' => (float)($stats['sales_prev_weekly_avg'] ?? 0),
            'delta_pct' => $stats['delta_pct'] ?? null,
            'spark' => $stats['spark'] ?? [],
            'pix_generated_7d' => (int)($stats['pix_generated_7d'] ?? 0),
            'pix_paid_7d' => (int)($stats['pix_paid_7d'] ?? 0),
            'pix_rate_7d' => $stats['pix_rate_7d'] ?? null,
            'alerts_open' => (int)($stats['alerts_open'] ?? 0),
            'health' => ['score' => $health['score'], 'level' => $health['level'], 'label' => $health['label']],
            'last_contact_at' => $profile['last_contact_at'] ?? null,
            'days_since_contact' => $days,
        ];
        $row['next_step'] = self::nextStep($row, $nextTask, substr($nowUtc, 0, 10));
        return $row;
    }

    /** Tarefa aberta mais próxima; sem tarefa, uma sugestão simples. */
    public static function nextStep(array $row, ?array $task, string $today): array
    {
        if ($task) {
            return ['title' => $task['title'], 'due_date' => $task['due_date'], 'task_id' => $task['id'],
                'overdue' => $task['due_date'] !== null && $task['due_date'] < $today, 'suggested' => false];
        }
        $title = match (true) {
            $row['health']['level'] === 'bad' => 'Ligar para o cliente',
            $row['days_since_contact'] === null || $row['days_since_contact'] >= self::NO_CONTACT_DAYS => 'Registrar um contato',
            $row['delta_pct'] !== null && $row['delta_pct'] <= self::FALLING_PCT => 'Revisar a página',
            $row['stage'] === 'onboarding' => 'Concluir o onboarding',
            default => 'Acompanhar',
        };
        return ['title' => $title, 'due_date' => null, 'task_id' => null, 'overdue' => false, 'suggested' => true];
    }

    public static function matches(array $row, string $filter): bool
    {
        return match ($filter) {
            'critical' => $row['health']['level'] === 'bad',
            'falling' => $row['delta_pct'] !== null && $row['delta_pct'] <= self::FALLING_PCT,
            'growing' => $row['delta_pct'] !== null && $row['delta_pct'] >= self::GROWING_PCT,
            'no_contact' => $row['days_since_contact'] === null || $row['days_since_contact'] >= self::NO_CONTACT_DAYS,
            default => true,
        };
    }

    public static function search(array $rows, string $q): array
    {
        $q = self::fold(trim($q));
        if ($q === '') return $rows;
        return array_values(array_filter($rows, function ($r) use ($q) {
            $hay = self::fold(implode(' ', [$r['name'], $r['domain'] ?? '', $r['manager']['name'] ?? '', $r['contact_name'] ?? '', $r['raffle_platform'] ?? '', (string)$r['id']]));
            return str_contains($hay, $q);
        }));
    }

    /**
     * Aplica busca, filtro, gestor e estágio; devolve página + contagens dos chips.
     * $opt: q, filter, manager ('' | 'none' | id), stage, sort, dir, page, per
     */
    public static function query(array $rows, array $opt): array
    {
        $base = self::search($rows, (string)($opt['q'] ?? ''));
        $filter = isset(self::FILTERS[$opt['filter'] ?? '']) ? $opt['filter'] : 'all';
        $manager = (string)($opt['manager'] ?? '');
        $stage = in_array($opt['stage'] ?? '', ClientProfileRepository::STAGES, true) ? $opt['stage'] : '';

        $byManager = fn($r) => $manager === '' || ($manager === 'none' ? $r['manager'] === null : (string)($r['manager']['id'] ?? '') === $manager);
        $byStage = fn($r) => $stage === '' || $r['stage'] === $stage;

        // Contagem de cada chip respeita a busca e os outros filtros, nunca o próprio.
        $counts = ['filters' => [], 'stages' => [], 'managers' => []];
        foreach (self::FILTERS as $k => $_) {
            $counts['filters'][$k] = count(array_filter($base, fn($r) => self::matches($r, $k) && $byManager($r) && $byStage($r)));
        }
        foreach (ClientProfileRepository::STAGES as $s) {
            $counts['stages'][$s] = count(array_filter($base, fn($r) => $r['stage'] === $s && self::matches($r, $filter) && $byManager($r)));
        }
        foreach ($base as $r) {
            if (!self::matches($r, $filter) || !$byStage($r)) continue;
            $k = $r['manager'] ? (string)$r['manager']['id'] : 'none';
            $counts['managers'][$k] = ($counts['managers'][$k] ?? 0) + 1;
        }

        $list = array_values(array_filter($base, fn($r) => self::matches($r, $filter) && $byManager($r) && $byStage($r)));
        $list = self::sort($list, (string)($opt['sort'] ?? 'health'), (string)($opt['dir'] ?? ''));

        $per = max(1, min(500, (int)($opt['per'] ?? 25)));
        $total = count($list);
        $pages = max(1, (int)ceil($total / $per));
        $page = max(1, min($pages, (int)($opt['page'] ?? 1)));
        return [
            'items' => array_slice($list, ($page - 1) * $per, $per),
            'total' => $total, 'all_total' => count($rows), 'page' => $page, 'pages' => $pages, 'per' => $per,
            'counts' => $counts, 'filter' => $filter, 'stage' => $stage, 'manager' => $manager,
        ];
    }

    /** Ordenação. Padrão: pior saúde primeiro (quem precisa de atenção aparece em cima). */
    public static function sort(array $list, string $sort, string $dir): array
    {
        if (!in_array($sort, self::SORTS, true)) $sort = 'health';
        $defaultDir = in_array($sort, ['name', 'health', 'contact'], true) ? 'asc' : 'desc';
        $mul = (($dir === 'asc' || $dir === 'desc') ? $dir : $defaultDir) === 'asc' ? 1 : -1;
        $key = match ($sort) {
            'name' => fn($r) => self::fold($r['name']),
            'sales' => fn($r) => $r['sales_7d'],
            'delta' => fn($r) => $r['delta_pct'] ?? -INF,
            'pix' => fn($r) => $r['pix_paid_7d'],
            // contato: quem está há mais tempo sem contato primeiro (nunca contatado = o mais antigo)
            'contact' => fn($r) => $r['days_since_contact'] === null ? -PHP_INT_MAX : -$r['days_since_contact'],
            default => fn($r) => $r['health']['score'],
        };
        usort($list, function ($a, $b) use ($key, $mul) {
            $c = $key($a) <=> $key($b);
            return $c !== 0 ? $c * $mul : strcmp(self::fold($a['name']), self::fold($b['name']));
        });
        return $list;
    }

    public static function initials(string $name): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: [], fn($w) => $w !== ''));
        // "Rifa do Zé" → RZ (ignora de, da, do, dos, das, e)
        $main = array_values(array_filter($words, fn($w) => !in_array(mb_strtolower($w), ['de', 'da', 'do', 'dos', 'das', 'e', '&'], true)));
        $ini = '';
        foreach (array_slice($main ?: $words, 0, 2) as $w) $ini .= mb_strtoupper(mb_substr($w, 0, 1));
        return $ini ?: '?';
    }

    public static function fold(string $s): string
    {
        $s = mb_strtolower($s);
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        return $t !== false ? $t : $s;
    }
}
