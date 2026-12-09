<?php

namespace App\Funnel;

use App\Campaigns\OfferFlow;

/**
 * Definição do funil como o painel novo edita (rascunho, publicação e versões guardam este formato):
 *
 *   {
 *     "steps": [ { "upsell": 12, "downsell": 13,
 *                  "ab": { "upsell": { "offer_id": 20, "share": 50 }, "downsell": null } } ],
 *     "no_repeat": true,
 *     "rules": { "min_ticket": 50, "hours": { "from": "08:00", "to": "23:00" } }
 *   }
 *
 * "share" = % dos compradores que vão para a oferta B do passo (o resto fica na oferta principal).
 */
final class FunnelDefinition
{
    public const SHARE_MIN = 5;
    public const SHARE_MAX = 95;

    public static function empty(): array
    {
        return ['steps' => [], 'no_repeat' => true, 'rules' => OfferFlow::normalizeRules(null)];
    }

    /** Definição a partir do fluxo publicado (OfferFlow::load). */
    public static function fromFlow(?array $flow): array
    {
        if (!$flow) return self::empty();
        $steps = [];
        foreach ($flow['steps'] as $i => $s) {
            $ab = ['upsell' => null, 'downsell' => null];
            foreach (OfferFlow::ROLES as $role) {
                $opts = $flow['variants'][$i][$role] ?? [];
                if (count($opts) < 2 || !$s[$role]) continue;
                $total = array_sum(array_column($opts, 'weight'));
                foreach ($opts as $o) {
                    if ($o['offer_id'] === $s[$role]) continue;
                    $ab[$role] = ['offer_id' => $o['offer_id'], 'share' => self::clampShare((int)round($o['weight'] * 100 / max(1, $total)))];
                    break; // o painel trabalha com duas ofertas por passo
                }
            }
            $steps[] = ['upsell' => $s['upsell'], 'downsell' => $s['downsell'], 'ab' => $ab];
        }
        return ['steps' => $steps, 'no_repeat' => (bool)$flow['no_repeat'], 'rules' => OfferFlow::normalizeRules($flow['rules'] ?? null)];
    }

    /** Limpa o que veio do navegador (ou de uma versão antiga). Nunca falha: descarta o que não serve. */
    public static function sanitize($in): array
    {
        $in = is_array($in) ? $in : [];
        $steps = [];
        foreach ((array)($in['steps'] ?? []) as $s) {
            if (!is_array($s)) continue;
            $up = (int)($s['upsell'] ?? 0);
            if ($up <= 0) continue;
            $down = (int)($s['downsell'] ?? 0) ?: null;
            $ab = ['upsell' => null, 'downsell' => null];
            foreach (OfferFlow::ROLES as $role) {
                $v = $s['ab'][$role] ?? null;
                $primary = $role === 'upsell' ? $up : $down;
                if (!is_array($v) || !$primary) continue;
                $bid = (int)($v['offer_id'] ?? 0);
                if ($bid <= 0 || $bid === $primary) continue;
                $ab[$role] = ['offer_id' => $bid, 'share' => self::clampShare((int)($v['share'] ?? 50))];
            }
            $steps[] = ['upsell' => $up, 'downsell' => $down, 'ab' => $ab];
            if (count($steps) >= OfferFlow::MAX_STEPS) break;
        }
        return [
            'steps' => $steps,
            'no_repeat' => filter_var($in['no_repeat'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'rules' => OfferFlow::normalizeRules($in['rules'] ?? null),
        ];
    }

    public static function clampShare(int $share): int
    {
        return max(self::SHARE_MIN, min(self::SHARE_MAX, $share));
    }

    /** @return int[] todas as ofertas usadas (principais e variantes B) */
    public static function offerIds(array $def): array
    {
        $ids = [];
        foreach ($def['steps'] as $s) {
            foreach ([$s['upsell'], $s['downsell'], $s['ab']['upsell']['offer_id'] ?? null, $s['ab']['downsell']['offer_id'] ?? null] as $id) {
                if ($id) $ids[] = (int)$id;
            }
        }
        return $ids;
    }

    /**
     * Mensagem de erro para o usuário, ou null se está tudo certo.
     * @param int[] $campaignOfferIds ofertas ativas da campanha
     */
    public static function validate(array $def, array $campaignOfferIds, bool $forPublish = false): ?string
    {
        if ($forPublish && !$def['steps']) return 'Coloque pelo menos uma oferta no funil antes de publicar.';
        $ids = self::offerIds($def);
        foreach ($ids as $id) {
            if (!in_array($id, $campaignOfferIds, true)) return 'Uma das ofertas do funil não pertence a esta campanha (ou foi apagada).';
        }
        if (count($ids) !== count(array_unique($ids))) return 'A mesma oferta aparece duas vezes no funil. Cada passo precisa de uma oferta diferente.';
        return null;
    }

    /** Steps no formato de offer_flows.steps (só as ofertas principais). */
    public static function plainSteps(array $def): array
    {
        return array_map(fn($s) => ['upsell' => $s['upsell'], 'downsell' => $s['downsell']], $def['steps']);
    }

    /** Linhas de flow_variants: [step_index, role, offer_id, weight] (principal + B de cada teste). */
    public static function variantRows(array $def): array
    {
        $rows = [];
        foreach ($def['steps'] as $i => $s) {
            foreach (OfferFlow::ROLES as $role) {
                $ab = $s['ab'][$role] ?? null;
                if (!$ab || !$s[$role]) continue;
                $rows[] = [$i, $role, (int)$s[$role], 100 - $ab['share']];
                $rows[] = [$i, $role, (int)$ab['offer_id'], $ab['share']];
            }
        }
        return $rows;
    }

    /** Mesma definição? (para saber se o rascunho tem mudanças não publicadas) */
    public static function same(array $a, array $b): bool
    {
        return json_encode(self::sanitize($a)) === json_encode(self::sanitize($b));
    }

    /** Usa a vencedora do teste A/B: ela vira a oferta do passo e o teste acaba. */
    public static function useWinner(array $def, int $step, string $role, int $winnerId): array
    {
        if (!isset($def['steps'][$step]) || !in_array($role, OfferFlow::ROLES, true)) return $def;
        $s = $def['steps'][$step];
        $b = (int)($s['ab'][$role]['offer_id'] ?? 0);
        if ($winnerId !== (int)$s[$role] && $winnerId !== $b) return $def;
        $s[$role] = $winnerId;
        $s['ab'][$role] = null;
        $def['steps'][$step] = $s;
        return $def;
    }
}
