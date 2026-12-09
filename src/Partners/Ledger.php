<?php

namespace App\Partners;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Extrato do parceiro: quanto ele ganha em cada fatura da upScale dos clientes ligados a ele.
 *
 * Ciclo de um lançamento:
 *   fatura emitida  → "previsto"   (onInvoiceIssued)
 *   fatura paga     → "disponivel" (onInvoicePaid) — só o que o cliente já pagou entra no disponível
 *   lote pago       → "pago"       (Payouts::markPaid)
 *   parceiro confirma → "confirmado" / contesta → "contestado"
 * Estorno (fatura cancelada ou desfeita depois de paga) nunca apaga nem altera o passado:
 * entra um lançamento NEGATIVO "disponivel", que é descontado no próximo lote.
 *
 * O valor de cada parceiro = base × % × divisão:
 *   base "agency_revenue" = o que a upScale cobra do cliente (valor da fatura);
 *   base "client_gmv"     = faturamento bruto do cliente nas páginas (vendas da fatura);
 *   % = exceção do cliente, se houver, senão a % do cadastro do parceiro (vigente no dia em que a fatura foi emitida);
 *   divisão = parte do parceiro quando mais de um parceiro está no mesmo cliente (padrão 100%).
 *
 * Tudo aqui é idempotente: chamar duas vezes não duplica lançamento. Por isso sync() pode
 * reconciliar a qualquer momento a partir de billing_invoices, mesmo sem os ganchos do Billing.
 */
class Ledger
{
    public const TZ = 'America/Sao_Paulo';
    public const BASES = [
        'agency_revenue' => 'O que a upScale recebe do cliente',
        'client_gmv'     => 'Faturamento bruto do cliente',
    ];
    public const STATUSES = ['previsto', 'disponivel', 'pago', 'confirmado', 'contestado', 'cancelado'];
    /** Status que já contam como dinheiro do parceiro (o cliente pagou). */
    public const EARNED = ['disponivel', 'pago', 'confirmado', 'contestado'];

    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone(self::TZ)))->format('Y-m-d');
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function compute(float $baseAmount, float $pct, float $sharePct = 100.0): float
    {
        return round($baseAmount * $pct / 100 * $sharePct / 100, 2);
    }

    public static function baseAmount(array $invoice, string $base): float
    {
        return round((float)($base === 'client_gmv' ? ($invoice['upsell_revenue'] ?? 0) : ($invoice['amount'] ?? 0)), 2);
    }

    /** Regra vigente na data: exceção do cliente primeiro, senão a regra padrão do parceiro. */
    public static function ruleFor(PDO $pdo, int $partnerId, int $workspaceId, string $date): ?array
    {
        $sql = 'SELECT * FROM partner_rules WHERE partner_id = ? AND %s AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
                ORDER BY valid_from DESC, id DESC LIMIT 1';
        $st = $pdo->prepare(sprintf($sql, 'workspace_id = ?'));
        $st->execute([$partnerId, $workspaceId, $date, $date]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) {
            $st = $pdo->prepare(sprintf($sql, 'workspace_id IS NULL'));
            $st->execute([$partnerId, $date, $date]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
        }
        if (!$r) return null;
        return [
            'id' => (int)$r['id'], 'partner_id' => (int)$r['partner_id'],
            'workspace_id' => $r['workspace_id'] !== null ? (int)$r['workspace_id'] : null,
            'base' => (string)$r['base'], 'pct' => (float)$r['pct'],
            'valid_from' => (string)$r['valid_from'], 'valid_to' => $r['valid_to'],
            'exception' => $r['workspace_id'] !== null,
        ];
    }

    /** Parceiros ligados ao cliente que valem para uma fatura que termina em $date. */
    public static function linksFor(PDO $pdo, int $workspaceId, string $date): array
    {
        $st = $pdo->prepare('SELECT partner_id, share_pct FROM partner_clients WHERE workspace_id = ? AND active = 1 AND valid_from <= ? ORDER BY partner_id');
        $st->execute([$workspaceId, $date]);
        return array_map(fn($r) => ['partner_id' => (int)$r['partner_id'], 'share_pct' => (float)$r['share_pct']], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    private static function invoice(PDO $pdo, int $invoiceId): ?array
    {
        $st = $pdo->prepare('SELECT id, workspace_id, period_start, period_end, upsell_revenue, amount, status, created_at FROM billing_invoices WHERE id = ?');
        $st->execute([$invoiceId]);
        $i = $st->fetch(PDO::FETCH_ASSOC);
        return $i ?: null;
    }

    /** Linhas do parceiro naquela fatura. */
    private static function rows(PDO $pdo, int $invoiceId, int $partnerId): array
    {
        $st = $pdo->prepare('SELECT * FROM partner_ledger WHERE invoice_id = ? AND partner_id = ? ORDER BY id');
        $st->execute([$invoiceId, $partnerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Saldo já ganho (disponível em diante) do parceiro naquela fatura. */
    private static function earned(array $rows): float
    {
        $s = 0.0;
        foreach ($rows as $r) if (in_array($r['status'], self::EARNED, true)) $s += (float)$r['amount'];
        return round($s, 2);
    }

    /** Parceiros que precisam de linha nesta fatura: os ligados hoje + os que já têm lançamento nela. */
    private static function partnersOf(PDO $pdo, array $inv): array
    {
        $out = [];
        foreach (self::linksFor($pdo, (int)$inv['workspace_id'], (string)$inv['period_end']) as $l) $out[$l['partner_id']] = $l['share_pct'];
        $st = $pdo->prepare('SELECT DISTINCT partner_id FROM partner_ledger WHERE invoice_id = ?');
        $st->execute([(int)$inv['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) if (!isset($out[(int)$p])) $out[(int)$p] = null;
        return $out;
    }

    private static function insert(PDO $pdo, array $row): int
    {
        $row += ['reverses_id' => null, 'payout_id' => null, 'available_at' => null, 'note' => null];
        $now = self::now();
        $pdo->prepare('INSERT INTO partner_ledger (partner_id, workspace_id, invoice_id, kind, reverses_id, base, base_amount, pct, share_pct, amount, status,
                payout_id, period_start, period_end, available_at, note, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$row['partner_id'], $row['workspace_id'], $row['invoice_id'], $row['kind'], $row['reverses_id'], $row['base'], $row['base_amount'],
                $row['pct'], $row['share_pct'], $row['amount'], $row['status'], $row['payout_id'], $row['period_start'], $row['period_end'],
                $row['available_at'], $row['note'], $now, $now]);
        return (int)$pdo->lastInsertId();
    }

    private static function commissionRow(PDO $pdo, array $inv, int $partnerId, float $share, string $status): ?array
    {
        $rule = self::ruleFor($pdo, $partnerId, (int)$inv['workspace_id'], self::ruleDate($inv));
        if (!$rule) return null;
        $baseAmount = self::baseAmount($inv, $rule['base']);
        return [
            'partner_id' => $partnerId, 'workspace_id' => (int)$inv['workspace_id'], 'invoice_id' => (int)$inv['id'], 'kind' => 'comissao',
            'base' => $rule['base'], 'base_amount' => $baseAmount, 'pct' => $rule['pct'], 'share_pct' => $share,
            'amount' => self::compute($baseAmount, $rule['pct'], $share), 'status' => $status,
            'period_start' => $inv['period_start'], 'period_end' => $inv['period_end'],
            'available_at' => $status === 'disponivel' ? self::now() : null,
        ];
    }

    /** Data que escolhe a regra: o dia em que a fatura foi emitida (mudança de % vale para faturas emitidas a partir dela). */
    public static function ruleDate(array $inv): string
    {
        $d = substr((string)($inv['created_at'] ?? ''), 0, 10);
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : (string)$inv['period_end'];
    }

    /** Fatura emitida: um lançamento "previsto" por parceiro ligado ao cliente. Devolve quantos criou. */
    public static function onInvoiceIssued(PDO $pdo, int $invoiceId): int
    {
        $inv = self::invoice($pdo, $invoiceId);
        if (!$inv || $inv['status'] === 'cancelled') return 0;
        $created = 0;
        foreach (self::linksFor($pdo, (int)$inv['workspace_id'], (string)$inv['period_end']) as $l) {
            if (self::rows($pdo, $invoiceId, $l['partner_id'])) continue;
            $row = self::commissionRow($pdo, $inv, $l['partner_id'], $l['share_pct'], 'previsto');
            if ($row) { self::insert($pdo, $row); $created++; }
        }
        return $created;
    }

    /** Cliente pagou a fatura: o previsto vira disponível (com o valor final da fatura). */
    public static function onInvoicePaid(PDO $pdo, int $invoiceId): int
    {
        $inv = self::invoice($pdo, $invoiceId);
        if (!$inv) return 0;
        self::onInvoiceIssued($pdo, $invoiceId);
        $changed = 0;
        foreach (self::partnersOf($pdo, $inv) as $partnerId => $share) {
            $rows = self::rows($pdo, $invoiceId, $partnerId);
            if (self::earned($rows) > 0) continue; // já está disponível (chamada repetida)
            $previsto = null;
            foreach ($rows as $r) if ($r['status'] === 'previsto') $previsto = $r;
            if ($previsto) {
                $row = self::commissionRow($pdo, $inv, $partnerId, (float)$previsto['share_pct'], 'disponivel');
                if (!$row) continue;
                $pdo->prepare('UPDATE partner_ledger SET status = ?, base = ?, base_amount = ?, pct = ?, amount = ?, available_at = ?, updated_at = ? WHERE id = ?')
                    ->execute(['disponivel', $row['base'], $row['base_amount'], $row['pct'], $row['amount'], $row['available_at'], self::now(), (int)$previsto['id']]);
                $changed++;
            } elseif ($share !== null) {
                // Já tinha sido estornada e foi paga de novo: entra um novo lançamento.
                $row = self::commissionRow($pdo, $inv, $partnerId, $share, 'disponivel');
                if ($row) { self::insert($pdo, $row); $changed++; }
            }
        }
        return $changed;
    }

    /**
     * Estorno: fatura cancelada ou desfeita. Previsto vira "cancelado"; o que já tinha sido ganho
     * recebe um lançamento negativo que é descontado no próximo lote. O passado fica como está.
     */
    public static function onInvoiceReversed(PDO $pdo, int $invoiceId, string $reason = 'Fatura cancelada'): int
    {
        $inv = self::invoice($pdo, $invoiceId);
        if (!$inv) return 0;
        $changed = 0;
        foreach (array_keys(self::partnersOf($pdo, $inv)) as $partnerId) {
            $rows = self::rows($pdo, $invoiceId, $partnerId);
            foreach ($rows as $r) {
                if ($r['status'] === 'previsto') {
                    $pdo->prepare("UPDATE partner_ledger SET status = 'cancelado', note = ?, updated_at = ? WHERE id = ?")
                        ->execute([mb_substr($reason, 0, 255), self::now(), (int)$r['id']]);
                    $changed++;
                }
            }
            $net = self::earned($rows);
            if ($net <= 0) continue;
            $last = null;
            foreach ($rows as $r) if ($r['kind'] === 'comissao' && in_array($r['status'], self::EARNED, true)) $last = $r;
            self::insert($pdo, [
                'partner_id' => $partnerId, 'workspace_id' => (int)$inv['workspace_id'], 'invoice_id' => (int)$inv['id'], 'kind' => 'estorno',
                'reverses_id' => $last ? (int)$last['id'] : null, 'base' => $last['base'] ?? 'agency_revenue',
                'base_amount' => -1 * (float)($last['base_amount'] ?? 0), 'pct' => (float)($last['pct'] ?? 0), 'share_pct' => (float)($last['share_pct'] ?? 100),
                'amount' => -$net, 'status' => 'disponivel', 'period_start' => $inv['period_start'], 'period_end' => $inv['period_end'],
                'available_at' => self::now(), 'note' => mb_substr($reason, 0, 255),
            ]);
            $changed++;
        }
        return $changed;
    }

    /**
     * Reconcilia o extrato com as faturas (idempotente). Roda ao abrir os painéis, então o
     * extrato fica certo mesmo que alguma baixa tenha sido feita sem passar pelos ganchos.
     */
    public static function sync(PDO $pdo, ?int $partnerId = null): int
    {
        $sql = 'SELECT DISTINCT i.id, i.status FROM billing_invoices i
                JOIN partner_clients pc ON pc.workspace_id = i.workspace_id AND pc.active = 1 AND pc.valid_from <= i.period_end'
            . ($partnerId ? ' WHERE pc.partner_id = ?' : '')
            . ' UNION SELECT DISTINCT i.id, i.status FROM billing_invoices i JOIN partner_ledger l ON l.invoice_id = i.id'
            . ($partnerId ? ' WHERE l.partner_id = ?' : '');
        $st = $pdo->prepare($sql);
        $st->execute($partnerId ? [$partnerId, $partnerId] : []);
        $n = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $id = (int)$i['id'];
            if ($i['status'] === 'paid') {
                $n += self::onInvoicePaid($pdo, $id);
            } elseif ($i['status'] === 'cancelled') {
                $n += self::onInvoiceReversed($pdo, $id, 'Fatura cancelada');
            } else {
                $n += self::onInvoiceIssued($pdo, $id);
                // Estava paga e voltou para em aberto: estorna o que já tinha sido liberado.
                $chk = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM partner_ledger WHERE invoice_id = ? AND status IN ('disponivel','pago','confirmado','contestado')");
                $chk->execute([$id]);
                if ((float)$chk->fetchColumn() > 0) $n += self::onInvoiceReversed($pdo, $id, 'Pagamento da fatura desfeito');
            }
        }
        return $n;
    }

    // ── Leitura ──

    public static function cast(array $r): array
    {
        foreach (['id', 'partner_id', 'workspace_id'] as $k) $r[$k] = (int)$r[$k];
        foreach (['invoice_id', 'reverses_id', 'payout_id'] as $k) if (array_key_exists($k, $r)) $r[$k] = $r[$k] !== null ? (int)$r[$k] : null;
        foreach (['base_amount', 'pct', 'share_pct', 'amount'] as $k) $r[$k] = round((float)$r[$k], 2);
        return $r;
    }

    /** Extrato do parceiro (mais recente primeiro). */
    public static function entries(PDO $pdo, int $partnerId, array $f = []): array
    {
        $where = ['l.partner_id = ?'];
        $args = [$partnerId];
        if (!empty($f['status']) && in_array($f['status'], self::STATUSES, true)) { $where[] = 'l.status = ?'; $args[] = $f['status']; }
        if (!empty($f['workspace_id'])) { $where[] = 'l.workspace_id = ?'; $args[] = (int)$f['workspace_id']; }
        if (!empty($f['from'])) { $where[] = 'l.period_end >= ?'; $args[] = $f['from']; }
        if (!empty($f['to'])) { $where[] = 'l.period_end <= ?'; $args[] = $f['to']; }
        $limit = max(1, min(5000, (int)($f['limit'] ?? 1000)));
        $st = $pdo->prepare('SELECT l.*, w.name AS client_name FROM partner_ledger l LEFT JOIN workspaces w ON w.id = l.workspace_id
            WHERE ' . implode(' AND ', $where) . ' ORDER BY l.id DESC LIMIT ' . $limit);
        $st->execute($args);
        return array_map([self::class, 'cast'], $st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Totais do parceiro por status. */
    public static function totals(PDO $pdo, int $partnerId): array
    {
        $out = array_fill_keys(self::STATUSES, 0.0);
        $st = $pdo->prepare('SELECT status, SUM(amount) AS s FROM partner_ledger WHERE partner_id = ? GROUP BY status');
        $st->execute([$partnerId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['status']] = round((float)$r['s'], 2);
        return $out;
    }

    /** CSV do extrato (separador ; e vírgula decimal, abre direto no Excel em português). */
    public static function csv(array $entries): string
    {
        $map = ['previsto' => 'Previsto', 'disponivel' => 'Disponível', 'pago' => 'Pago', 'confirmado' => 'Recebido', 'contestado' => 'Contestado', 'cancelado' => 'Cancelado'];
        $num = fn($v) => number_format((float)$v, 2, ',', '');
        $q = function ($v) {
            $v = (string)$v;
            if ($v !== '' && strpbrk($v[0], '=+-@') !== false && !is_numeric($v)) $v = "'" . $v; // evita fórmula no Excel
            return '"' . str_replace('"', '""', $v) . '"';
        };
        $lines = [implode(';', ['Data', 'Cliente', 'Fatura', 'Período', 'Tipo', 'Base', 'Valor da base', '%', 'Divisão %', 'Sua parte', 'Situação', 'Lote'])];
        foreach ($entries as $e) {
            $lines[] = implode(';', [
                $q(substr((string)$e['created_at'], 0, 10)), $q($e['client_name'] ?? ''), $q($e['invoice_id'] ? '#' . $e['invoice_id'] : ''),
                $q(($e['period_start'] ?? '') . ($e['period_end'] && $e['period_end'] !== $e['period_start'] ? ' a ' . $e['period_end'] : '')),
                $q($e['kind'] === 'estorno' ? 'Estorno' : 'Comissão'), $q(self::BASES[$e['base']] ?? $e['base']),
                $num($e['base_amount']), $num($e['pct']), $num($e['share_pct']), $num($e['amount']),
                $q($map[$e['status']] ?? $e['status']), $q($e['payout_id'] ? '#' . $e['payout_id'] : ''),
            ]);
        }
        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }
}
