<?php

namespace App\Partners;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Cadastro de parceiros (workspaces partner_whitelabel), clientes ligados, exceções de % e as
 * visões do painel do super admin e do portal do parceiro.
 *
 * Regra de negócio: a % é definida pelo super admin AO CRIAR o parceiro (obrigatória), com
 * exceção opcional por cliente. Mudar a % nunca reescreve o passado: a regra antiga ganha data
 * de fim e uma nova passa a valer a partir de hoje.
 */
class Partners
{
    // ── Permissão ──

    /** Pode gerir parceiros? Usa App\Auth\Access (frente 1) se existir; super admin sempre pode. */
    public static function canManage(?array $auth): bool
    {
        if (!$auth) return false;
        if (($auth['role'] ?? '') === 'super_admin') return true;
        $cls = '\\App\\Auth\\Access';
        if (class_exists($cls)) {
            foreach (['can', 'allows', 'has'] as $m) {
                if (!method_exists($cls, $m)) continue;
                try {
                    $r = $cls::$m($auth, 'partners.manage');
                    if (is_bool($r)) return $r;
                } catch (\Throwable $e) {
                }
            }
        }
        return false;
    }

    // ── Validação ──

    public static function normalizePct(mixed $v, string $label = 'A porcentagem do parceiro'): float
    {
        $s = trim(str_replace(['%', ' '], '', str_replace(',', '.', (string)($v ?? ''))));
        if ($s === '' || !is_numeric($s)) throw new \InvalidArgumentException($label . ' é obrigatória.');
        $pct = round((float)$s, 2);
        if ($pct <= 0 || $pct > 100) throw new \InvalidArgumentException($label . ' precisa ficar entre 0,01 e 100.');
        return $pct;
    }

    public static function normalizeBase(mixed $v): string
    {
        $b = (string)($v ?: 'agency_revenue');
        if (!isset(Ledger::BASES[$b])) throw new \InvalidArgumentException('Base de cálculo inválida.');
        return $b;
    }

    public static function normalizeShare(mixed $v): float
    {
        $s = trim(str_replace(['%', ' '], '', str_replace(',', '.', (string)($v ?? '100'))));
        if ($s === '') $s = '100';
        if (!is_numeric($s) || (float)$s <= 0 || (float)$s > 100) throw new \InvalidArgumentException('A divisão precisa ficar entre 0,01 e 100%.');
        return round((float)$s, 2);
    }

    private static function cleanDate(?string $d): string
    {
        $d = trim((string)$d);
        if ($d === '') return Ledger::today();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !strtotime($d)) throw new \InvalidArgumentException('Data inválida.');
        return $d;
    }

    private static function yesterday(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(Ledger::TZ)))->modify('-1 day')->format('Y-m-d');
    }

    private static function slug(PDO $pdo, string $name): string
    {
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name) ?: $name;
        $s = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($s)) ?? '', '-') ?: 'parceiro';
        $base = 'parceiro-' . substr($s, 0, 40);
        $slug = $base;
        $st = $pdo->prepare('SELECT 1 FROM workspaces WHERE slug = ?');
        for ($i = 2; $i < 500; $i++) {
            $st->execute([$slug]);
            if (!$st->fetchColumn()) return $slug;
            $slug = $base . '-' . $i;
        }
        return $base . '-' . bin2hex(random_bytes(3));
    }

    private static function isPartner(PDO $pdo, int $id): bool
    {
        $st = $pdo->prepare("SELECT 1 FROM workspaces WHERE id = ? AND type = 'partner_whitelabel'");
        $st->execute([$id]);
        return (bool)$st->fetchColumn();
    }

    private static function requirePartner(PDO $pdo, int $id): void
    {
        if ($id <= 0 || !self::isPartner($pdo, $id)) throw new \DomainException('Parceiro não encontrado.');
    }

    // ── Cadastro ──

    /** Cria o parceiro. % obrigatória. O acesso (login) é criado pelo endpoint, pelo fluxo de usuários. */
    public static function create(PDO $pdo, array $in, ?int $userId = null): array
    {
        $name = mb_substr(trim(strip_tags((string)($in['name'] ?? ''))), 0, 120);
        if (mb_strlen($name) < 2) throw new \InvalidArgumentException('Informe o nome do parceiro.');
        $pct = self::normalizePct($in['pct'] ?? null);
        $base = self::normalizeBase($in['base'] ?? null);
        $cycle = (string)($in['payout_cycle'] ?? 'weekly');
        if (!isset(Payouts::CYCLES[$cycle])) throw new \InvalidArgumentException('Frequência de repasse inválida.');
        $weekday = (int)($in['payout_weekday'] ?? 5);
        if (!isset(Payouts::WEEKDAYS[$weekday])) throw new \InvalidArgumentException('Dia do repasse inválido.');
        $email = strtolower(trim((string)($in['contact_email'] ?? $in['email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('E-mail inválido.');
        $contact = mb_substr(trim(strip_tags((string)($in['contact_name'] ?? ''))), 0, 120);

        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $now = Ledger::now();
            $pdo->prepare("INSERT INTO workspaces (parent_id, type, name, slug, api_token_hash, admin_token_hash, gateway_provider, status, created_at, updated_at)
                VALUES (NULL, 'partner_whitelabel', ?, ?, ?, ?, 'mock', 'active', ?, ?)")
                ->execute([$name, self::slug($pdo, $name), hash('sha256', bin2hex(random_bytes(32))), hash('sha256', bin2hex(random_bytes(32))), $now, $now]);
            $id = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO partner_profiles (partner_id, contact_name, contact_email, payout_cycle, payout_weekday, notes, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $contact ?: null, $email ?: null, $cycle, $weekday, mb_substr(trim(strip_tags((string)($in['notes'] ?? ''))), 0, 1000) ?: null, $userId, $now, $now]);
            $pdo->prepare('INSERT INTO partner_rules (partner_id, workspace_id, base, pct, valid_from, created_by, created_at) VALUES (?, NULL, ?, ?, ?, ?, ?)')
                ->execute([$id, $base, $pct, trim((string)($in['valid_from'] ?? '')) === '' ? '2000-01-01' : self::cleanDate($in['valid_from']), $userId, $now]);
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        Audit::log($pdo, 'partner', 'create', $id, $name, 'criou o parceiro "' . $name . '" com ' . rtrim(rtrim(number_format($pct, 2, ',', ''), '0'), ',') . '%', ['base' => $base], $id);
        return self::get($pdo, $id);
    }

    /** Altera dados do parceiro. Mudar % ou base fecha a regra atual e abre uma nova a partir de hoje. */
    public static function update(PDO $pdo, int $partnerId, array $in, ?int $userId = null): array
    {
        self::requirePartner($pdo, $partnerId);
        $now = Ledger::now();
        if (isset($in['name'])) {
            $name = mb_substr(trim(strip_tags((string)$in['name'])), 0, 120);
            if (mb_strlen($name) < 2) throw new \InvalidArgumentException('Informe o nome do parceiro.');
            $pdo->prepare('UPDATE workspaces SET name = ?, updated_at = ? WHERE id = ?')->execute([$name, $now, $partnerId]);
        }
        $p = Payouts::profile($pdo, $partnerId);
        $cycle = (string)($in['payout_cycle'] ?? $p['payout_cycle']);
        if (!isset(Payouts::CYCLES[$cycle])) throw new \InvalidArgumentException('Frequência de repasse inválida.');
        $weekday = (int)($in['payout_weekday'] ?? $p['payout_weekday']);
        if (!isset(Payouts::WEEKDAYS[$weekday])) throw new \InvalidArgumentException('Dia do repasse inválido.');
        $email = strtolower(trim((string)($in['contact_email'] ?? ($p['contact_email'] ?? ''))));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('E-mail inválido.');
        $exists = $pdo->prepare('SELECT 1 FROM partner_profiles WHERE partner_id = ?');
        $exists->execute([$partnerId]);
        $vals = [mb_substr(trim(strip_tags((string)($in['contact_name'] ?? ($p['contact_name'] ?? '')))), 0, 120) ?: null, $email ?: null, $cycle, $weekday,
            mb_substr(trim(strip_tags((string)($in['notes'] ?? ($p['notes'] ?? '')))), 0, 1000) ?: null];
        if ($exists->fetchColumn()) {
            $pdo->prepare('UPDATE partner_profiles SET contact_name = ?, contact_email = ?, payout_cycle = ?, payout_weekday = ?, notes = ?, updated_at = ? WHERE partner_id = ?')
                ->execute(array_merge($vals, [$now, $partnerId]));
        } else {
            $pdo->prepare('INSERT INTO partner_profiles (contact_name, contact_email, payout_cycle, payout_weekday, notes, partner_id, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute(array_merge($vals, [$partnerId, $userId, $now, $now]));
        }
        if (array_key_exists('pct', $in) || array_key_exists('base', $in)) {
            $cur = Ledger::ruleFor($pdo, $partnerId, 0, Ledger::today());
            $cur = ($cur && !$cur['exception']) ? $cur : null;
            $pct = self::normalizePct($in['pct'] ?? ($cur['pct'] ?? null));
            $base = self::normalizeBase($in['base'] ?? ($cur['base'] ?? null));
            if (!$cur || $cur['pct'] !== $pct || $cur['base'] !== $base) {
                self::replaceRule($pdo, $partnerId, null, $base, $pct, $userId);
                Audit::log($pdo, 'partner', 'rule', $partnerId, null, 'mudou a % do parceiro para ' . $pct . '% (' . Ledger::BASES[$base] . ')', [], $partnerId);
            }
        }
        Audit::log($pdo, 'partner', 'update', $partnerId, null, 'alterou o cadastro do parceiro #' . $partnerId, [], $partnerId);
        return self::get($pdo, $partnerId);
    }

    /** Fecha a regra vigente (padrão ou do cliente) ontem e abre outra a partir de hoje. */
    private static function replaceRule(PDO $pdo, int $partnerId, ?int $workspaceId, ?string $base, ?float $pct, ?int $userId): void
    {
        $today = Ledger::today();
        $cond = $workspaceId === null ? 'workspace_id IS NULL' : 'workspace_id = ?';
        $args = $workspaceId === null ? [$partnerId] : [$partnerId, $workspaceId];
        // Regra criada hoje mesmo é só substituída (fim antes do início = nunca valeu).
        $pdo->prepare("UPDATE partner_rules SET valid_to = ? WHERE partner_id = ? AND $cond AND valid_to IS NULL AND valid_from >= ?")
            ->execute(array_merge([self::yesterday()], $args, [$today]));
        $pdo->prepare("UPDATE partner_rules SET valid_to = ? WHERE partner_id = ? AND $cond AND valid_to IS NULL")
            ->execute(array_merge([self::yesterday()], $args));
        if ($pct !== null && $base !== null) {
            $pdo->prepare('INSERT INTO partner_rules (partner_id, workspace_id, base, pct, valid_from, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$partnerId, $workspaceId, $base, $pct, $today, $userId, Ledger::now()]);
        }
    }

    public static function get(PDO $pdo, int $partnerId): ?array
    {
        $st = $pdo->prepare("SELECT id, name, slug, status, created_at FROM workspaces WHERE id = ? AND type = 'partner_whitelabel'");
        $st->execute([$partnerId]);
        $w = $st->fetch(PDO::FETCH_ASSOC);
        if (!$w) return null;
        $p = Payouts::profile($pdo, $partnerId);
        $rule = Ledger::ruleFor($pdo, $partnerId, 0, Ledger::today());
        return [
            'id' => (int)$w['id'], 'name' => $w['name'], 'slug' => $w['slug'], 'status' => $w['status'], 'created_at' => $w['created_at'],
            'pct' => $rule ? $rule['pct'] : null, 'base' => $rule ? $rule['base'] : null, 'base_label' => $rule ? Ledger::BASES[$rule['base']] : null,
            'contact_name' => $p['contact_name'] ?? null, 'contact_email' => $p['contact_email'] ?? null,
            'payout_cycle' => $p['payout_cycle'], 'payout_weekday' => (int)$p['payout_weekday'],
            'payout_label' => Payouts::CYCLES[$p['payout_cycle']] . ' · ' . Payouts::WEEKDAYS[(int)$p['payout_weekday']],
            'next_payout' => Payouts::nextDate($p), 'notes' => $p['notes'] ?? null,
        ];
    }

    /** Lista para o super admin: clientes, %, saldo a pagar. */
    public static function list(PDO $pdo): array
    {
        $out = [];
        foreach ($pdo->query("SELECT id FROM workspaces WHERE type = 'partner_whitelabel' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $p = self::get($pdo, (int)$id);
            $t = Ledger::totals($pdo, (int)$id);
            $c = $pdo->prepare('SELECT COUNT(*) FROM partner_clients WHERE partner_id = ? AND active = 1');
            $c->execute([(int)$id]);
            $contested = $pdo->prepare("SELECT COUNT(*) FROM partner_payouts WHERE partner_id = ? AND status = 'contestado'");
            $contested->execute([(int)$id]);
            $p['clients'] = (int)$c->fetchColumn();
            $p['to_pay'] = round($t['disponivel'], 2);
            $p['forecast'] = round($t['previsto'], 2);
            $p['awaiting_confirmation'] = round($t['pago'], 2);
            $p['paid_total'] = round($t['pago'] + $t['confirmado'], 2);
            $p['contested'] = (int)$contested->fetchColumn();
            $out[] = $p;
        }
        return $out;
    }

    // ── Clientes ligados ──

    /** Clientes que podem ser ligados (workspaces de cliente) e quanto da divisão já está usada. */
    public static function candidates(PDO $pdo, int $partnerId): array
    {
        $rows = $pdo->query("SELECT id, name FROM workspaces WHERE type = 'merchant' AND status = 'active' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $used = [];
        foreach ($pdo->query('SELECT workspace_id, partner_id, share_pct FROM partner_clients WHERE active = 1')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $w = (int)$r['workspace_id'];
            $used[$w]['share'] = ($used[$w]['share'] ?? 0) + (float)$r['share_pct'];
            if ((int)$r['partner_id'] === $partnerId) $used[$w]['mine'] = true;
        }
        return array_values(array_map(fn($r) => [
            'id' => (int)$r['id'], 'name' => $r['name'],
            'share_used' => round($used[(int)$r['id']]['share'] ?? 0, 2),
            'linked' => !empty($used[(int)$r['id']]['mine']),
        ], $rows));
    }

    private static function shareUsedByOthers(PDO $pdo, int $partnerId, int $workspaceId): float
    {
        $st = $pdo->prepare('SELECT COALESCE(SUM(share_pct), 0) FROM partner_clients WHERE workspace_id = ? AND active = 1 AND partner_id <> ?');
        $st->execute([$workspaceId, $partnerId]);
        return round((float)$st->fetchColumn(), 2);
    }

    /**
     * Liga um cliente ao parceiro. Com mais de um parceiro no mesmo cliente, cada um tem sua
     * divisão (share) e a soma não passa de 100%.
     */
    public static function link(PDO $pdo, int $partnerId, int $workspaceId, mixed $share = 100, ?string $validFrom = null, ?int $userId = null): array
    {
        self::requirePartner($pdo, $partnerId);
        $st = $pdo->prepare("SELECT name FROM workspaces WHERE id = ? AND type = 'merchant'");
        $st->execute([$workspaceId]);
        $name = $st->fetchColumn();
        if (!$name) throw new \DomainException('Cliente não encontrado.');
        $share = self::normalizeShare($share);
        $others = self::shareUsedByOthers($pdo, $partnerId, $workspaceId);
        if ($others + $share > 100.001) {
            $free = max(0, 100 - $others);
            throw new \DomainException('Este cliente já tem ' . rtrim(rtrim(number_format($others, 2, ',', ''), '0'), ',') . '% da divisão com outro parceiro. '
                . ($free > 0 ? 'Use no máximo ' . rtrim(rtrim(number_format($free, 2, ',', ''), '0'), ',') . '%.' : 'Ajuste a divisão do outro parceiro primeiro.'));
        }
        $from = self::cleanDate($validFrom);
        $ex = $pdo->prepare('SELECT id FROM partner_clients WHERE partner_id = ? AND workspace_id = ?');
        $ex->execute([$partnerId, $workspaceId]);
        if ($id = $ex->fetchColumn()) {
            $pdo->prepare('UPDATE partner_clients SET share_pct = ?, active = 1, valid_from = ? WHERE id = ?')->execute([$share, $from, (int)$id]);
        } else {
            $pdo->prepare('INSERT INTO partner_clients (partner_id, workspace_id, share_pct, valid_from, active, created_by, created_at) VALUES (?, ?, ?, ?, 1, ?, ?)')
                ->execute([$partnerId, $workspaceId, $share, $from, $userId, Ledger::now()]);
        }
        Audit::log($pdo, 'client', 'link', $workspaceId, (string)$name, 'ligou o cliente "' . $name . '" ao parceiro #' . $partnerId . ' (divisão ' . $share . '%)', ['partner_id' => $partnerId], $workspaceId);
        Ledger::sync($pdo, $partnerId);
        return self::clients($pdo, $partnerId);
    }

    /** Desliga (mantém o histórico; faturas novas deixam de gerar lançamento). */
    public static function unlink(PDO $pdo, int $partnerId, int $workspaceId): array
    {
        self::requirePartner($pdo, $partnerId);
        $pdo->prepare('UPDATE partner_clients SET active = 0 WHERE partner_id = ? AND workspace_id = ?')->execute([$partnerId, $workspaceId]);
        Audit::log($pdo, 'client', 'unlink', $workspaceId, null, 'desligou o cliente #' . $workspaceId . ' do parceiro #' . $partnerId, ['partner_id' => $partnerId], $workspaceId);
        return self::clients($pdo, $partnerId);
    }

    /** Exceção de % (e base) só para um cliente. pct vazio remove a exceção. */
    public static function setException(PDO $pdo, int $partnerId, int $workspaceId, mixed $pct, mixed $base = null, ?int $userId = null): array
    {
        self::requirePartner($pdo, $partnerId);
        $chk = $pdo->prepare('SELECT 1 FROM partner_clients WHERE partner_id = ? AND workspace_id = ? AND active = 1');
        $chk->execute([$partnerId, $workspaceId]);
        if (!$chk->fetchColumn()) throw new \DomainException('Ligue o cliente ao parceiro antes de criar a exceção.');
        if ($pct === null || trim((string)$pct) === '') {
            self::replaceRule($pdo, $partnerId, $workspaceId, null, null, $userId);
            Audit::log($pdo, 'client', 'exception_remove', $workspaceId, null, 'removeu a exceção de % do cliente #' . $workspaceId, ['partner_id' => $partnerId], $workspaceId);
        } else {
            $p = self::normalizePct($pct, 'A porcentagem da exceção');
            $default = Ledger::ruleFor($pdo, $partnerId, 0, Ledger::today());
            $b = self::normalizeBase($base ?: ($default['base'] ?? null));
            self::replaceRule($pdo, $partnerId, $workspaceId, $b, $p, $userId);
            Audit::log($pdo, 'client', 'exception', $workspaceId, null, 'definiu ' . $p . '% para o cliente #' . $workspaceId . ' no parceiro #' . $partnerId, ['base' => $b], $workspaceId);
        }
        return self::clients($pdo, $partnerId);
    }

    /** Situação da última fatura do cliente: paid | open | overdue | none. */
    public static function invoiceState(PDO $pdo, int $workspaceId): array
    {
        $st = $pdo->prepare("SELECT id, status, due_date, amount, period_end FROM billing_invoices WHERE workspace_id = ? AND status <> 'cancelled' ORDER BY period_end DESC, id DESC LIMIT 1");
        $st->execute([$workspaceId]);
        $i = $st->fetch(PDO::FETCH_ASSOC);
        try {
            $cm = $pdo->prepare('SELECT collection_method FROM billing_accounts WHERE workspace_id = ?');
            $cm->execute([$workspaceId]);
            if ($cm->fetchColumn() === 'split') {
                // Recebe por split no gateway: a parte da upScale já entra a cada Pix.
                return ['state' => 'split', 'label' => 'Recebido no Pix', 'invoice_id' => $i ? (int)$i['id'] : null];
            }
        } catch (\PDOException $e) {}
        if (!$i) return ['state' => 'none', 'label' => 'Sem fatura', 'invoice_id' => null];
        if ($i['status'] === 'paid') return ['state' => 'paid', 'label' => 'Pagou', 'invoice_id' => (int)$i['id']];
        $late = !empty($i['due_date']) && $i['due_date'] < Ledger::today();
        return ['state' => $late ? 'overdue' : 'open', 'label' => $late ? 'Atrasado' : 'Em aberto', 'invoice_id' => (int)$i['id']];
    }

    /** Clientes ligados com a regra vigente, a situação de pagamento e os números do mês. */
    public static function clients(PDO $pdo, int $partnerId, ?string $month = null, bool $includeInactive = false): array
    {
        $month = self::month($month);
        [$from, $to] = [$month . '-01', date('Y-m-t', strtotime($month . '-01'))];
        $st = $pdo->prepare('SELECT pc.workspace_id, pc.share_pct, pc.valid_from, pc.active, w.name FROM partner_clients pc JOIN workspaces w ON w.id = pc.workspace_id
            WHERE pc.partner_id = ?' . ($includeInactive ? '' : ' AND pc.active = 1') . ' ORDER BY w.name');
        $st->execute([$partnerId]);
        $inv = $pdo->prepare("SELECT COALESCE(SUM(upsell_revenue), 0) AS gmv, COALESCE(SUM(amount), 0) AS fee, COUNT(*) AS n
            FROM billing_invoices WHERE workspace_id = ? AND status <> 'cancelled' AND period_end >= ? AND period_end <= ?");
        $mine = $pdo->prepare("SELECT status, COALESCE(SUM(amount), 0) AS s FROM partner_ledger WHERE partner_id = ? AND workspace_id = ? AND status <> 'cancelado' AND period_end >= ? AND period_end <= ? GROUP BY status");
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ws = (int)$r['workspace_id'];
            $rule = Ledger::ruleFor($pdo, $partnerId, $ws, Ledger::today());
            $inv->execute([$ws, $from, $to]);
            $i = $inv->fetch(PDO::FETCH_ASSOC);
            $mine->execute([$partnerId, $ws, $from, $to]);
            $byStatus = [];
            foreach ($mine->fetchAll(PDO::FETCH_ASSOC) as $m) $byStatus[$m['status']] = round((float)$m['s'], 2);
            $out[] = [
                'workspace_id' => $ws, 'name' => $r['name'], 'active' => (int)$r['active'] === 1,
                'share_pct' => round((float)$r['share_pct'], 2), 'linked_from' => $r['valid_from'],
                'pct' => $rule['pct'] ?? null, 'base' => $rule['base'] ?? null, 'exception' => (bool)($rule['exception'] ?? false),
                'client_sales' => round((float)$i['gmv'], 2), 'upscale_invoice' => round((float)$i['fee'], 2), 'invoices' => (int)$i['n'],
                'payment' => self::invoiceState($pdo, $ws),
                'your_share' => round(array_sum($byStatus), 2),
                'forecast' => $byStatus['previsto'] ?? 0.0,
                'available' => $byStatus['disponivel'] ?? 0.0,
            ];
        }
        return $out;
    }

    /**
     * Ao vivo: o que o parceiro já ganhou no período ainda aberto (desde o último fechamento até agora),
     * calculado das vendas pagas nas páginas. Vira "disponível" quando o período fecha.
     * @return array{date:string, updated_at:string, today:float, open:float, clients:array}
     */
    public static function live(PDO $pdo, int $partnerId): array
    {
        $today = Ledger::today();
        $st = $pdo->prepare('SELECT pc.workspace_id, pc.share_pct, pc.valid_from, w.name FROM partner_clients pc JOIN workspaces w ON w.id = pc.workspace_id
            WHERE pc.partner_id = ? AND pc.active = 1 AND pc.valid_from <= ? ORDER BY w.name');
        $st->execute([$partnerId, $today]);
        $last = $pdo->prepare("SELECT MAX(period_end) FROM billing_invoices WHERE workspace_id = ? AND status <> 'cancelled'");
        $out = ['date' => $today, 'updated_at' => gmdate('c'), 'today' => 0.0, 'open' => 0.0, 'clients' => []];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ws = (int)$r['workspace_id'];
            $rule = Ledger::ruleFor($pdo, $partnerId, $ws, $today);
            if (!$rule) continue;
            $last->execute([$ws]);
            $closed = (string)($last->fetchColumn() ?: '');
            $from = max((string)$r['valid_from'], $closed !== '' ? date('Y-m-d', strtotime($closed . ' +1 day')) : (string)$r['valid_from']);
            if ($from > $today) $from = $today;
            $share = fn(array $pv) => Ledger::compute($rule['base'] === 'client_gmv' ? (float)$pv['upsell_revenue'] : (float)$pv['amount'], $rule['pct'], (float)$r['share_pct']);
            $pToday = \App\Billing\Billing::preview($pdo, $ws, $today, $today);
            $pOpen = $from === $today ? $pToday : \App\Billing\Billing::preview($pdo, $ws, $from, $today);
            $c = [
                'workspace_id' => $ws, 'name' => (string)$r['name'], 'open_from' => $from,
                'today_sales' => (int)$pToday['sales_count'], 'today_client_sales' => round((float)$pToday['upsell_revenue'], 2),
                'today_upscale' => round((float)$pToday['amount'], 2), 'today_share' => $share($pToday),
                'open_share' => $share($pOpen),
            ];
            $out['today'] += $c['today_share'];
            $out['open'] += $c['open_share'];
            $out['clients'][] = $c;
        }
        $out['today'] = round($out['today'], 2);
        $out['open'] = round($out['open'], 2);
        return $out;
    }

    public static function month(?string $m): string
    {
        $m = trim((string)$m);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) return $m;
        return substr(Ledger::today(), 0, 7);
    }

    // ── Portal do parceiro ──

    /** Números do topo do portal. */
    public static function summary(PDO $pdo, int $partnerId, ?string $month = null): array
    {
        $month = self::month($month);
        $t = Ledger::totals($pdo, $partnerId);
        $st = $pdo->prepare("SELECT COALESCE(SUM(total), 0) FROM partner_payouts WHERE partner_id = ? AND status IN ('pago','confirmado') AND paid_at >= ? AND paid_at < ?");
        $start = $month . '-01 00:00:00';
        $end = date('Y-m-d 00:00:00', strtotime($month . '-01 +1 month'));
        $st->execute([$partnerId, $start, $end]);
        $profile = Payouts::profile($pdo, $partnerId);
        $awaiting = [];
        foreach (Payouts::list($pdo, $partnerId, 20) as $p) if ($p['status'] === 'pago') $awaiting[] = $p;
        $scheduled = null;
        foreach (Payouts::list($pdo, $partnerId, 20) as $p) if ($p['status'] === 'agendado') { $scheduled = $p; break; }
        return [
            'month' => $month,
            'available' => round($t['disponivel'], 2),
            'forecast' => round($t['previsto'], 2),
            'received_month' => round((float)$st->fetchColumn(), 2),
            'total' => round($t['pago'] + $t['confirmado'] + $t['contestado'], 2),
            'awaiting_confirmation' => $awaiting,
            'next_payout' => [
                'date' => $scheduled['scheduled_for'] ?? Payouts::nextDate($profile),
                'amount' => $scheduled ? $scheduled['total'] : Payouts::pendingTotal($pdo, $partnerId),
                'payout_id' => $scheduled['id'] ?? null,
                'label' => Payouts::CYCLES[$profile['payout_cycle']] . ' · ' . Payouts::WEEKDAYS[(int)$profile['payout_weekday']],
            ],
        ];
    }
}
