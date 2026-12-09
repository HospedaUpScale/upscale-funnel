<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use App\Support\PixTestMode;
use PDO;

/**
 * Pix de teste ligado em produção: o modo de teste do cliente (workspaces.pix_test_until,
 * migrations 0032/0042, ver App\Support\PixTestMode) está ligado há mais de X minutos.
 * Enquanto ligado, a oferta real mostra o botão "Simular pagamento aprovado" e, com a
 * confirmação automática (pix_test_auto_seconds), qualquer Pix gerado se paga sozinho.
 * O modo desliga sozinho em PixTestMode::HOURS horas; ligado = pix_test_until no futuro.
 */
class PixTestOnRule extends Rule
{
    public function key(): string { return 'pix_teste_ligado'; }
    public function name(): string { return 'Pix de teste ligado em produção'; }
    public function description(): string { return 'Modo de Pix de teste ligado há mais de X minutos numa oferta real.'; }
    public function defaultSeverity(): string { return 'atencao'; }

    public function paramSpec(): array
    {
        return [
            'minutos_ligado' => ['label' => 'Ligado há mais de', 'default' => 30, 'min' => 0, 'max' => 1440, 'unit' => 'min'],
        ];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        if (!$ctx->hasColumn('workspaces', 'pix_test_until')) return [];
        $auto = $ctx->hasColumn('workspaces', 'pix_test_auto_seconds');
        $st = $ctx->pdo->query("SELECT id, pix_test_until" . ($auto ? ', pix_test_auto_seconds' : '') . " FROM workspaces
            WHERE type = 'merchant' AND status = 'active' AND pix_test_until IS NOT NULL");
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            // Gravado com date() do PHP (PixTestMode::enable): compara no mesmo relógio.
            $until = strtotime((string)$r['pix_test_until']);
            if (!$until || $until <= $ctx->ts()) continue;
            $since = $until - PixTestMode::HOURS * 3600;
            $minutes = (int)floor(($ctx->ts() - $since) / 60);
            if ($minutes < (int)$p['minutos_ligado']) continue;
            $sec = $auto ? (int)$r['pix_test_auto_seconds'] : 0;
            $left = max(1, (int)ceil(($until - $ctx->ts()) / 3600));
            $detail = sprintf('Ligado há %s; desliga sozinho em %d h.', $minutes >= 120 ? floor($minutes / 60) . ' h' : $minutes . ' min', $left)
                . ($sec > 0 ? sprintf(' Confirmação automática em %d s: todo Pix gerado se paga sozinho.', $sec) : ' O botão "Simular pagamento" aparece para o comprador.');
            $ws = (int)$r['id'];
            $out[] = $this->finding($ws, 'Pix de teste ligado', $detail, 'Ver cliente', '/hub/v2/cliente.html?id=' . $ws);
        }
        return $out;
    }
}
