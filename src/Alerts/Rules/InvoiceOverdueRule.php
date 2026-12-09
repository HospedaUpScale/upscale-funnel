<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use PDO;

/**
 * Fatura vencida: fatura da upScale (src/Billing, tabela billing_invoices) em aberto ou enviada,
 * com vencimento há mais de X dias (dia de Brasília). Um alerta por fatura; some quando ela é
 * paga ou cancelada.
 */
class InvoiceOverdueRule extends Rule
{
    public function key(): string { return 'fatura_vencida'; }
    public function name(): string { return 'Fatura vencida'; }
    public function description(): string { return 'Fatura em aberto vencida há mais de X dias.'; }
    public function defaultSeverity(): string { return 'atencao'; }

    public function paramSpec(): array
    {
        return [
            'dias' => ['label' => 'Vencida há mais de', 'default' => 2, 'min' => 0, 'max' => 90, 'unit' => 'dias'],
        ];
    }

    public function requiredTables(): array
    {
        return ['billing_invoices'];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        $today = $ctx->localToday();
        $limit = $today->modify('-' . (int)$p['dias'] . ' days')->format('Y-m-d');
        $st = $ctx->pdo->prepare("SELECT id, workspace_id, amount, due_date FROM billing_invoices
            WHERE status IN ('open', 'sent') AND due_date IS NOT NULL AND due_date < ? ORDER BY due_date");
        $st->execute([$limit]);
        $names = $ctx->workspaces();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ws = (int)$r['workspace_id'];
            if (!isset($names[$ws])) continue;
            $due = new \DateTimeImmutable(substr((string)$r['due_date'], 0, 10), $today->getTimezone());
            $late = (int)$due->diff($today)->days;
            $out[] = $this->finding(
                $ws,
                'Fatura vencida',
                sprintf('Fatura #%d de %s venceu em %s (%d dias atrás).', (int)$r['id'], self::fmtBrl((float)$r['amount']), $due->format('d/m/Y'), $late),
                'Ver fatura',
                '/hub/v2/financeiro.html?fatura=' . (int)$r['id'],
                'inv' . (int)$r['id']
            );
        }
        return $out;
    }
}
