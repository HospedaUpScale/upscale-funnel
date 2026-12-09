<?php

namespace App\Live;

use PDO;

/**
 * Sala da live da campanha: o comprador assiste à live e compra as ofertas que o dono da rifa
 * lança na hora ("Horário premiado", pacotes de números), sem sair da tela.
 *
 * As ofertas da live são linhas de upsell_offers com offer_role = 'live'; o Pix, a liquidação e o
 * aviso de cotas para a rifa são os mesmos do upsell. A quantidade escolhida vai em
 * orders.quotas_requested.
 */
final class LiveRoom
{
    public const MAX_QTY = 100000;

    public static function forCampaign(PDO $pdo, int $workspaceId, int $campaignId, bool $create = false): ?array
    {
        try {
            $st = $pdo->prepare('SELECT * FROM live_rooms WHERE workspace_id = ? AND campaign_id = ? LIMIT 1');
            $st->execute([$workspaceId, $campaignId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return null; // banco ainda sem a migração 0040
        }
        if ($row || !$create) return $row ?: null;
        $slug = 'live-' . $campaignId . '-' . bin2hex(random_bytes(3));
        $pdo->prepare('INSERT INTO live_rooms (workspace_id, campaign_id, slug, title) VALUES (?, ?, ?, ?)')
            ->execute([$workspaceId, $campaignId, $slug, 'Ao vivo']);
        return self::forCampaign($pdo, $workspaceId, $campaignId);
    }

    public static function bySlug(PDO $pdo, string $slug): ?array
    {
        if (!preg_match('/^[a-z0-9-]{3,80}$/', $slug)) return null;
        try {
            $st = $pdo->prepare('SELECT * FROM live_rooms WHERE slug = ? LIMIT 1');
            $st->execute([$slug]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (\PDOException $e) {
            return null;
        }
    }

    /** Link da sala para o comprador (só quando a live está no ar), ou ''. */
    public static function urlIfLive(PDO $pdo, int $workspaceId, ?int $campaignId, string $token = ''): string
    {
        if (!$campaignId) return '';
        $room = self::forCampaign($pdo, $workspaceId, $campaignId);
        if (!$room || empty($room['is_live'])) return '';
        return '/l/' . rawurlencode($room['slug']) . ($token !== '' && preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $token) ? '?token=' . rawurlencode($token) : '');
    }

    /** Configuração da oferta da live (da versão publicada). */
    public static function config(array $offer): array
    {
        $pub = json_decode((string)($offer['published_config'] ?? ''), true) ?: [];
        $t = is_array($pub['theme'] ?? null) ? $pub['theme'] : (json_decode((string)($offer['theme_config'] ?? ''), true) ?: []);
        $mode = ($t['live_mode'] ?? 'fixed') === 'qty' ? 'qty' : 'fixed';
        $min = max(1, (int)($t['live_min'] ?? 1));
        $max = max($min, min(self::MAX_QTY, (int)($t['live_max'] ?? 1000)));
        $packages = array_values(array_unique(array_filter(array_map('intval', (array)($t['live_packages'] ?? [])), fn($q) => $q >= $min && $q <= $max)));
        sort($packages);
        return [
            'mode' => $mode,
            'badge' => mb_substr(strip_tags((string)($t['live_badge'] ?? 'Oferta ao vivo')), 0, 40),
            'title' => (string)($pub['title'] ?? $offer['title']),
            'subtitle' => (string)($pub['subtitle'] ?? $offer['subtitle'] ?? ''),
            'price' => (float)($pub['price'] ?? $offer['price']),
            'quotas' => (int)($pub['quota_count'] ?? $offer['quota_count']),
            'unit_price' => max(0.01, round((float)($t['live_unit_price'] ?? 0.5), 2)),
            'min' => $min,
            'max' => $max,
            'packages' => array_slice($packages, 0, 6),
            'highlight' => (int)($t['live_highlight'] ?? 0),
            'duration_min' => max(1, min(180, (int)($t['live_duration_min'] ?? 10))),
            'cta' => mb_substr(strip_tags((string)($t['cta_label'] ?? 'Comprar no Pix')), 0, 40),
            'color' => (string)($t['cta_bg'] ?? '#C6FF3D'),
        ];
    }

    /**
     * Preço e cotas de uma compra da live. Preço único: o da oferta. Quantidade livre: preço por número × quantidade.
     * @return array{price: float, quotas: int}
     */
    public static function priceFor(array $offer, ?int $qty): array
    {
        $c = self::config($offer);
        if ($c['mode'] === 'fixed') return ['price' => $c['price'], 'quotas' => $c['quotas']];
        $q = (int)$qty;
        if ($q < $c['min'] || $q > $c['max']) {
            throw new \InvalidArgumentException('Escolha de ' . $c['min'] . ' a ' . $c['max'] . ' números.');
        }
        return ['price' => round($c['unit_price'] * $q, 2), 'quotas' => $q];
    }

    /** Estado público da sala (o que a página do comprador consulta a cada poucos segundos). */
    public static function state(PDO $pdo, array $room): array
    {
        $offer = null;
        $now = time();
        if (!empty($room['is_live']) && !empty($room['current_offer_id']) && (int)$room['current_ends_at'] > $now) {
            $st = $pdo->prepare("SELECT * FROM upsell_offers WHERE id = ? AND workspace_id = ? AND offer_role = 'live' AND is_active = 1 LIMIT 1");
            $st->execute([(int)$room['current_offer_id'], (int)$room['workspace_id']]);
            if ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $offer = self::config($row) + ['id' => (int)$row['id'], 'ends_at' => (int)$room['current_ends_at']];
            }
        }
        return [
            'is_live' => (bool)$room['is_live'],
            'title' => (string)$room['title'],
            'offer' => $offer,
            'server_time' => $now,
        ];
    }

    /** Fonte do vídeo: YouTube (id), VTurb (embed), arquivo de vídeo (mp4) ou outro link https (iframe). */
    public static function video(?string $raw): array
    {
        $v = trim((string)$raw);
        if ($v === '') return ['type' => 'none'];
        if (preg_match('~(?:youtube\.com/(?:watch\?(?:.*&)?v=|live/|embed/|shorts/)|youtu\.be/)([A-Za-z0-9_-]{6,20})~', $v, $m)) {
            return ['type' => 'youtube', 'id' => $m[1]];
        }
        if (preg_match('~https://scripts\.converteai\.net/([A-Za-z0-9_-]+)/players/([A-Za-z0-9_-]+)/(?:v[0-9]+/)?player\.js~', $v, $m)) {
            return ['type' => 'vturb', 'script' => $m[0], 'player' => $m[2], 'smart' => (bool)preg_match('~/v[0-9]+/player\.js$~', $m[0])];
        }
        // Arquivo de vídeo (enviado na Mídia ou link direto .mp4/.webm/.mov): toca como live, sozinho e em loop.
        if (preg_match('~^(?:https://[^\s"\'<>]+|/uploads/[A-Za-z0-9._-]+)\.(?:mp4|webm|mov)(?:\?[^\s"\'<>]*)?$~i', $v)) return ['type' => 'file', 'url' => $v];
        if (preg_match('~^https://[^\s"\'<>]+$~', $v)) return ['type' => 'iframe', 'url' => $v];
        return ['type' => 'none'];
    }
}
