<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use App\Support\PostbackOutbox;
use PDO;

/**
 * Cotas pagas que a rifa não confirmou (fila postback_outbox, ver App\Support\PostbackOutbox).
 *
 * Regra do CTO (13/12/2026, pergunta 3): o time é avisado já na primeira falha, e o sistema segue
 * reenviando sozinho por até 3 dias. Crítico, então vai para o canal do time (Telegram/WhatsApp do
 * Notifier). Um alerta por cliente; some sozinho quando a rifa confirma todos os pedidos.
 * Botão de ação: Central de erros, onde fica o "Reenviar cotas à rifa" de cada pedido.
 */
class RaffleQuotasNotConfirmedRule extends Rule
{
    public function key(): string { return 'cotas_sem_confirmacao_rifa'; }
    public function name(): string { return 'A rifa não confirmou cotas pagas'; }
    public function description(): string { return 'Um Pix foi pago e a rifa recusou ou não respondeu o aviso das cotas.'; }
    public function defaultSeverity(): string { return 'critico'; }

    public function requiredTables(): array
    {
        return ['postback_outbox'];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        $st = $ctx->pdo->query("SELECT workspace_id,
                SUM(CASE WHEN status = 'gave_up' THEN 1 ELSE 0 END) AS gave_up,
                COUNT(*) AS n, MIN(created_at) AS oldest
            FROM postback_outbox
            WHERE (status IN ('pending', 'sending') AND attempts >= 1) OR status = 'gave_up'
            GROUP BY workspace_id");
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $n = (int)$r['n'];
            $gaveUp = (int)$r['gave_up'];
            $detail = $n === 1 ? '1 pedido pago sem confirmação da rifa.' : $n . ' pedidos pagos sem confirmação da rifa.';
            $detail .= $gaveUp
                ? sprintf(' %d já passaram de %d h e o sistema parou de tentar: use "Reenviar cotas à rifa" ou credite na rifa.', $gaveUp, PostbackOutbox::giveUpHours())
                : sprintf(' O sistema segue reenviando sozinho por até %d h.', PostbackOutbox::giveUpHours());
            $ws = (int)$r['workspace_id'];
            $out[] = $this->finding($ws, 'Cotas pagas sem confirmação da rifa', $detail, 'Reenviar cotas', '/hub/v2/erros.html');
        }
        return $out;
    }
}
