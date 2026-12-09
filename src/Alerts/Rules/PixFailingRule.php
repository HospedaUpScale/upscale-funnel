<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use PDO;

/**
 * Pix falhando: parte das tentativas de pagar não gerou Pix na janela recente.
 *
 * Tentativas = Pix gerados (conversion_events 'pix_generated') + falhas.
 * Falhas vêm de duas fontes, as que existirem:
 *  - conversion_events com nome de falha de Pix (enviados pela página da oferta / servidor);
 *  - error_events da Central de erros (frente 6), quando a tabela existir: erros
 *    'pix_error', 'pix_timeout' e 'server_pix' (um por comprador/sessão).
 * Sem nenhuma falha registrada a regra nunca dispara, mas também não quebra.
 */
class PixFailingRule extends Rule
{
    public const FAIL_EVENTS = ['pix_error', 'pix_failed', 'pix_fail', 'pix_erro', 'pix_generate_failed'];

    public function key(): string { return 'pix_falhando'; }
    public function name(): string { return 'Pix falhando'; }
    public function description(): string { return 'Mais de X% das tentativas sem gerar Pix na janela de minutos.'; }
    public function defaultSeverity(): string { return 'critico'; }

    public function paramSpec(): array
    {
        return [
            'limite_pct'        => ['label' => 'Falhas acima de', 'default' => 2.0, 'min' => 0.1, 'max' => 100, 'step' => 0.1, 'unit' => '%'],
            'janela_min'        => ['label' => 'Janela', 'default' => 15, 'min' => 5, 'max' => 240, 'unit' => 'min'],
            'minimo_tentativas' => ['label' => 'Só com pelo menos', 'default' => 10, 'min' => 1, 'max' => 10000, 'unit' => 'tentativas'],
        ];
    }

    public function evaluate(Context $ctx, array $p): array
    {
        $since = $ctx->utc(-60 * (int)$p['janela_min']);
        $gen = [];
        $fail = [];

        $in = implode(',', array_fill(0, count(self::FAIL_EVENTS), '?'));
        $st = $ctx->pdo->prepare("SELECT workspace_id, SUM(CASE WHEN event_name = 'pix_generated' THEN 1 ELSE 0 END) AS g,
                SUM(CASE WHEN event_name IN ($in) THEN 1 ELSE 0 END) AS f
            FROM conversion_events WHERE created_at >= ? AND (event_name = 'pix_generated' OR event_name IN ($in))
            GROUP BY workspace_id");
        $st->execute(array_merge(self::FAIL_EVENTS, [$since], self::FAIL_EVENTS));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $gen[(int)$r['workspace_id']] = (int)$r['g'];
            $fail[(int)$r['workspace_id']] = (int)$r['f'];
        }

        foreach ($this->errorTableFailures($ctx, $since) as $ws => $n) {
            $fail[$ws] = ($fail[$ws] ?? 0) + $n;
        }

        $out = [];
        $names = $ctx->workspaces();
        foreach ($fail as $ws => $f) {
            if ($f <= 0 || !isset($names[$ws])) continue;
            $total = $f + ($gen[$ws] ?? 0);
            if ($total < (int)$p['minimo_tentativas']) continue;
            $rate = $f * 100 / $total;
            if ($rate <= (float)$p['limite_pct']) continue;
            $out[] = $this->finding(
                $ws,
                'Pix falhando',
                sprintf('%d de %d tentativas (%s) não geraram Pix nos últimos %d min.', $f, $total, self::fmtPct(round($rate, 1)), (int)$p['janela_min']),
                'Abrir erro',
                '/hub/v2/erros.html?ws=' . $ws
            );
        }
        return $out;
    }

    /** Eventos de erro da Central de erros (frente 6, migration 0048) que significam "Pix não gerou". */
    public const ERROR_CENTER_EVENTS = ['pix_error', 'pix_timeout', 'server_pix'];

    /**
     * Falhas de Pix registradas pela Central de erros (frente 6), se a tabela existir.
     * Conta compradores (session_id distintos), não toques repetidos no botão.
     */
    private function errorTableFailures(Context $ctx, string $since): array
    {
        $t = 'error_events';
        if (!$ctx->tableExists($t) || !$ctx->hasColumn($t, 'workspace_id') || !$ctx->hasColumn($t, 'created_at')) return [];
        try {
            if ($ctx->hasColumn($t, 'kind') && $ctx->hasColumn($t, 'event')) {
                $who = $ctx->hasColumn($t, 'session_id') ? 'COUNT(DISTINCT session_id)' : 'COUNT(*)';
                $in = implode(',', array_fill(0, count(self::ERROR_CENTER_EVENTS), '?'));
                $st = $ctx->pdo->prepare("SELECT workspace_id, $who AS n FROM $t
                    WHERE created_at >= ? AND workspace_id > 0 AND kind = 'error' AND event IN ($in) GROUP BY workspace_id");
                $st->execute(array_merge([$since], self::ERROR_CENTER_EVENTS));
            } else {
                // Formato diferente do esperado: procura "pix" no tipo/nome do erro.
                $fields = array_values(array_filter([$ctx->firstColumn($t, ['event', 'type', 'kind']), $ctx->firstColumn($t, ['signature', 'code', 'name'])]));
                if (!$fields) return [];
                $like = implode(' OR ', array_map(fn($c) => "LOWER($c) LIKE '%pix%'", $fields));
                $st = $ctx->pdo->prepare("SELECT workspace_id, COUNT(*) AS n FROM $t WHERE created_at >= ? AND workspace_id > 0 AND ($like) GROUP BY workspace_id");
                $st->execute([$since]);
            }
            $out = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['workspace_id']] = (int)$r['n'];
            return $out;
        } catch (\Throwable $e) {
            return [];
        }
    }
}
