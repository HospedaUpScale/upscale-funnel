<?php

namespace App\Campaigns;

use PDO;

/**
 * Fluxo de ofertas da campanha: etapas em sequência, cada uma com um upsell e (opcional) um downsell.
 *
 *   Etapa 1: upsell 1 ──comprou──▶ Etapa 2 ...
 *                └─recusou─▶ downsell 1 ──▶ Etapa 2 ...
 *
 * Quando "nunca repetir" está ligado, o comprador (reconhecido pelo CPF ou telefone da venda) nunca
 * vê a mesma oferta duas vezes: numa compra nova ele começa na primeira oferta que ainda não viu.
 * Viu todas → vai direto para os números (sem oferta).
 */
final class OfferFlow
{
    public const MAX_STEPS = 5;

    /** Fluxo salvo da campanha (ativo ou não), ou null. */
    public static function load(PDO $pdo, int $workspaceId, int $campaignId): ?array
    {
        try {
            $st = $pdo->prepare('SELECT * FROM offer_flows WHERE workspace_id = ? AND campaign_id = ? LIMIT 1');
            $st->execute([$workspaceId, $campaignId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return null; // banco ainda sem a migração 0039
        }
        if (!$row) return null;
        $steps = json_decode((string)$row['steps'], true);
        return [
            'id' => (int)$row['id'],
            'campaign_id' => (int)$row['campaign_id'],
            'steps' => self::normalizeSteps(is_array($steps) ? $steps : []),
            'no_repeat' => (bool)$row['no_repeat'],
            'is_active' => (bool)$row['is_active'],
            'community' => Community::decode($row['community'] ?? null),
            'community_slug' => (string)($row['community_slug'] ?? ''),
        ];
    }

    /** Fluxo ativo e com ao menos uma etapa, ou null (a campanha segue com a oferta única de antes). */
    public static function active(PDO $pdo, int $workspaceId, int $campaignId): ?array
    {
        $flow = self::load($pdo, $workspaceId, $campaignId);
        return $flow && $flow['is_active'] && $flow['steps'] ? $flow : null;
    }

    /** @return list<array{upsell:int, downsell:?int}> */
    public static function normalizeSteps(array $steps): array
    {
        $out = [];
        foreach ($steps as $s) {
            if (!is_array($s)) continue;
            $up = (int)($s['upsell'] ?? 0);
            if ($up <= 0) continue;
            $down = (int)($s['downsell'] ?? 0);
            $out[] = ['upsell' => $up, 'downsell' => $down > 0 ? $down : null];
            if (count($out) >= self::MAX_STEPS) break;
        }
        return $out;
    }

    /** Sequência linear: upsell 1, downsell 1, upsell 2, downsell 2... */
    public static function sequence(array $flow): array
    {
        $seq = [];
        foreach ($flow['steps'] as $i => $s) {
            $seq[] = ['offer_id' => $s['upsell'], 'role' => 'upsell', 'step' => $i];
            if ($s['downsell']) $seq[] = ['offer_id' => $s['downsell'], 'role' => 'downsell', 'step' => $i];
        }
        return $seq;
    }

    /** Ofertas da campanha que podem ser exibidas (publicadas e ativas). @return int[] */
    public static function servableIds(PDO $pdo, int $workspaceId, int $campaignId): array
    {
        $st = $pdo->prepare('SELECT id FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND is_published = 1 AND is_active = 1');
        $st->execute([$workspaceId, $campaignId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Identifica o comprador entre compras (CPF; sem CPF, telefone), sem guardar o dado em claro. */
    public static function customerKey(array $card): ?string
    {
        $cpf = preg_replace('/\D/', '', (string)($card['customer_cpf'] ?? ''));
        if (strlen($cpf) === 11) return hash('sha256', 'cpf:' . $cpf);
        $phone = preg_replace('/\D/', '', (string)($card['customer_phone'] ?? ''));
        if (strlen($phone) >= 12 && str_starts_with($phone, '55')) $phone = substr($phone, 2);
        if (strlen($phone) >= 10) return hash('sha256', 'tel:' . $phone);
        return null;
    }

    /** @return int[] ofertas que este comprador já viu */
    public static function seen(PDO $pdo, int $workspaceId, ?string $customerKey): array
    {
        if (!$customerKey) return [];
        try {
            $st = $pdo->prepare('SELECT offer_id FROM offer_views WHERE workspace_id = ? AND customer_key = ?');
            $st->execute([$workspaceId, $customerKey]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (\PDOException $e) {
            return [];
        }
    }

    public static function markSeen(PDO $pdo, int $workspaceId, ?string $customerKey, int $offerId): void
    {
        if (!$customerKey || $offerId <= 0) return;
        try {
            $st = $pdo->prepare('SELECT 1 FROM offer_views WHERE workspace_id = ? AND customer_key = ? AND offer_id = ? LIMIT 1');
            $st->execute([$workspaceId, $customerKey, $offerId]);
            if ($st->fetchColumn()) return;
            $pdo->prepare('INSERT INTO offer_views (workspace_id, customer_key, offer_id) VALUES (?, ?, ?)')->execute([$workspaceId, $customerKey, $offerId]);
        } catch (\PDOException $e) {
            // visualização concorrente já registrada (chave única) ou banco sem a migração
        }
    }

    /** Primeira oferta a mostrar numa compra nova, ou null (já viu todas → vai para os números). */
    public static function entry(array $flow, array $servable, array $seen): ?int
    {
        return self::firstFrom(self::sequence($flow), 0, $flow, $servable, $seen, 0);
    }

    /**
     * Próxima oferta depois da atual.
     * $outcome 'accepted' (pagou) pula o downsell da etapa; 'declined' vai para o downsell da etapa (se houver).
     */
    public static function next(array $flow, int $currentOfferId, string $outcome, array $servable, array $seen): ?int
    {
        $seq = self::sequence($flow);
        $pos = null;
        foreach ($seq as $i => $item) {
            if ($item['offer_id'] === $currentOfferId) { $pos = $i; break; }
        }
        if ($pos === null) return null;
        $cur = $seq[$pos];
        $start = count($seq);
        foreach ($seq as $i => $item) {
            if ($i <= $pos) continue;
            $temDownAqui = $outcome === 'declined' && $cur['role'] === 'upsell' && $item['step'] === $cur['step'] && $item['role'] === 'downsell';
            if ($temDownAqui || $item['step'] > $cur['step']) { $start = $i; break; }
        }
        return self::firstFrom($seq, $start, $flow, $servable, $seen, $currentOfferId);
    }

    private static function firstFrom(array $seq, int $start, array $flow, array $servable, array $seen, int $exclude): ?int
    {
        for ($i = $start, $n = count($seq); $i < $n; $i++) {
            $id = $seq[$i]['offer_id'];
            if ($id === $exclude || !in_array($id, $servable, true)) continue;
            if ($flow['no_repeat'] && in_array($id, $seen, true)) continue;
            return $id;
        }
        return null;
    }
}
