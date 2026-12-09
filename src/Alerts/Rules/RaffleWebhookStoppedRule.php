<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use PDO;

/**
 * Webhook da rifa parado: nenhuma venda da rifa chegou (order_access_tokens, gravadas pelo
 * webhook) nas últimas X horas, num horário em que o cliente costuma vender — ou seja, nos
 * últimos N dias houve venda nessa mesma faixa de horário em pelo menos M dias.
 * Cliente sem venda há muitos dias (ação encerrada) é ignorado.
 */
class RaffleWebhookStoppedRule extends Rule
{
    public function key(): string { return 'webhook_parado'; }
    public function name(): string { return 'Webhook da rifa parado'; }
    public function description(): string { return 'Nenhuma venda da rifa em X horas num horário em que o cliente costuma vender.'; }
    public function defaultSeverity(): string { return 'critico'; }

    public function paramSpec(): array
    {
        return [
            'horas_sem_venda'    => ['label' => 'Sem venda há', 'default' => 2, 'min' => 1, 'max' => 48, 'unit' => 'horas'],
            'dias_historico'     => ['label' => 'Olhar os últimos', 'default' => 14, 'min' => 3, 'max' => 60, 'unit' => 'dias'],
            'dias_com_venda_min' => ['label' => 'Vendeu nesse horário em pelo menos', 'default' => 5, 'min' => 1, 'max' => 60, 'unit' => 'dias'],
            'ignorar_apos_dias'  => ['label' => 'Ignorar se não vende há mais de', 'default' => 3, 'min' => 1, 'max' => 60, 'unit' => 'dias'],
        ];
    }

    public function requiredTables(): array
    {
        return ['order_access_tokens'];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        $win = 3600 * (int)$p['horas_sem_venda'];
        $days = (int)$p['dias_historico'];
        $need = min((int)$p['dias_com_venda_min'], $days);

        // Um MAX(CASE ...) por dia: "teve venda nesta faixa de horário, d dias atrás?"
        $cols = [];
        $args = [];
        for ($d = 1; $d <= $days; $d++) {
            $cols[] = "MAX(CASE WHEN created_at >= ? AND created_at < ? THEN 1 ELSE 0 END) AS d$d";
            $args[] = $ctx->utc(-$d * 86400 - $win);
            $args[] = $ctx->utc(-$d * 86400);
        }
        $sql = 'SELECT workspace_id, MAX(created_at) AS last_sale, ' . implode(', ', $cols) . '
            FROM order_access_tokens WHERE created_at >= ? GROUP BY workspace_id';
        $args[] = $ctx->utc(-($days + 1) * 86400 - $win);
        $st = $ctx->pdo->prepare($sql);
        $st->execute($args);

        $names = $ctx->workspaces();
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $ws = (int)$r['workspace_id'];
            if (!isset($names[$ws])) continue;
            $last = strtotime((string)$r['last_sale'] . ' UTC');
            if ($last >= $ctx->ts() - $win) continue;                                   // vendeu na janela
            if ($last < $ctx->ts() - 86400 * (int)$p['ignorar_apos_dias']) continue;     // ação parada há dias
            $hits = 0;
            for ($d = 1; $d <= $days; $d++) $hits += (int)$r["d$d"];
            if ($hits < $need) continue;
            $hours = max(1, (int)floor(($ctx->ts() - $last) / 3600));
            $out[] = $this->finding(
                $ws,
                'Webhook da rifa parado',
                sprintf('Nenhuma venda da rifa há %d h. Nesse horário o cliente vendeu em %d dos últimos %d dias.', $hours, $hits, $days),
                'Ver cliente',
                '/hub/v2/cliente.html?id=' . $ws
            );
        }
        return $out;
    }
}
