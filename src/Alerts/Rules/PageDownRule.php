<?php

namespace App\Alerts\Rules;

use App\Alerts\Context;
use App\Alerts\Rule;
use App\Alerts\RuleResult;
use PDO;

/**
 * Página fora do ar: checagem HTTP leve (HEAD, sem seguir redirecionamento, tempo curto) das
 * ofertas publicadas, no endereço do sistema (/o/{slug}). Conta como fora do ar: sem resposta,
 * 404 ou 5xx, em X checagens seguidas (evita alarme por um soluço de rede).
 *
 * Com centenas de páginas, cada rodada confere no máximo N páginas, em rodízio; o cursor e as
 * falhas seguidas ficam no estado da regra. Só as páginas conferidas na rodada podem ter o
 * alerta resolvido sozinho.
 *
 * Endereço base: ALERTS_BASE_URL ou APP_URL do ambiente (padrão https://upscalefunnel.site).
 */
class PageDownRule extends Rule
{
    public function key(): string { return 'pagina_fora'; }
    public function name(): string { return 'Página fora do ar'; }
    public function description(): string { return 'Página publicada sem responder, com erro 404 ou 5xx.'; }
    public function defaultSeverity(): string { return 'critico'; }

    public function paramSpec(): array
    {
        return [
            'timeout_seg'     => ['label' => 'Esperar no máximo', 'default' => 4, 'min' => 1, 'max' => 15, 'unit' => 's'],
            'max_por_rodada'  => ['label' => 'Páginas por rodada', 'default' => 40, 'min' => 1, 'max' => 500, 'unit' => 'páginas'],
            'falhas_seguidas' => ['label' => 'Falhas seguidas para alertar', 'default' => 2, 'min' => 1, 'max' => 10, 'unit' => 'vezes'],
        ];
    }

    public function requiredTables(): array
    {
        return ['upsell_offers'];
    }

    public static function baseUrl(array $config): string
    {
        $b = (string)($config['alerts']['base_url'] ?? '');
        if ($b === '') $b = (string)(getenv('ALERTS_BASE_URL') ?: (getenv('APP_URL') ?: 'https://upscalefunnel.site'));
        return rtrim($b, '/');
    }

    public function evaluate(Context $ctx, array $p): RuleResult
    {
        if (!$ctx->hasColumn('upsell_offers', 'slug') || !$ctx->hasColumn('upsell_offers', 'is_published')) {
            return new RuleResult([], []);
        }
        $st = $ctx->pdo->query("SELECT o.id, o.workspace_id, o.slug, o.title FROM upsell_offers o
            INNER JOIN workspaces w ON w.id = o.workspace_id AND w.status = 'active'
            WHERE o.is_published = 1 AND o.is_active = 1 AND o.slug IS NOT NULL AND o.slug <> '' ORDER BY o.id");
        $pages = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$pages) return new RuleResult([], null);

        $max = (int)$p['max_por_rodada'];
        $cursor = (int)($ctx->state['cursor'] ?? 0);
        if ($cursor >= count($pages)) $cursor = 0;
        $batch = count($pages) <= $max ? $pages : array_slice(array_merge(array_slice($pages, $cursor), array_slice($pages, 0, $cursor)), 0, $max);
        $ctx->state['cursor'] = count($pages) <= $max ? 0 : ($cursor + $max) % count($pages);

        $fails = (array)($ctx->state['fails'] ?? []);
        $base = self::baseUrl($ctx->config);
        $findings = [];
        $covered = [];
        foreach ($batch as $pg) {
            $id = (int)$pg['id'];
            $ws = (int)$pg['workspace_id'];
            $url = $base . '/o/' . rawurlencode((string)$pg['slug']);
            $code = $ctx->http($url, (int)$p['timeout_seg']);
            if ($code < 0) continue; // não foi possível checar daqui (sem curl): não conclui nada
            $covered[] = $this->key() . ':' . $ws . ':offer' . $id;
            $down = $code === 0 || $code === 404 || $code >= 500;
            $fails[$id] = $down ? (int)($fails[$id] ?? 0) + 1 : 0;
            if ($down && $fails[$id] >= (int)$p['falhas_seguidas']) {
                $why = $code === 0 ? 'não respondeu em ' . (int)$p['timeout_seg'] . ' s' : 'respondeu erro ' . $code;
                $findings[] = $this->finding(
                    $ws,
                    'Página fora do ar',
                    sprintf('A página "%s" (/o/%s) %s em %d checagens seguidas.', (string)$pg['title'], (string)$pg['slug'], $why, $fails[$id]),
                    'Otimizar página',
                    '/hub/v2/estudio.html?ws=' . $ws,
                    'offer' . $id
                );
            } elseif ($down) {
                // Primeira falha: ainda não alerta, mas se já havia alerta aberto ele continua aberto.
                array_pop($covered);
            }
        }
        // Limpa contadores de páginas que não existem mais.
        $ids = array_flip(array_map(fn($x) => (int)$x['id'], $pages));
        $ctx->state['fails'] = array_filter(array_intersect_key($fails, $ids));
        return new RuleResult($findings, $covered);
    }
}
