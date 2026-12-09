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

    /** Relógio da sala (segundos Unix). Os testes fixam um valor; em produção é time(). */
    public static ?int $clock = null;

    public static function now(): int
    {
        return self::$clock ?? time();
    }

    public static function byId(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare('SELECT * FROM live_rooms WHERE id = ? LIMIT 1');
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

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
        $now = self::now();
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

    /** Fonte do vídeo: YouTube (id), VTurb (embed) ou outro link https (iframe). */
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
        // Vídeo enviado (mp4/webm/mov) ou link direto de arquivo: toca no <video> da sala, com som no primeiro toque.
        if (preg_match('~^(?:https://[^\s"\'<>?#]+|/uploads/[A-Za-z0-9_%.\-]+)\.(?:mp4|webm|mov)(?:\?[^\s"\'<>]*)?$~i', $v)) {
            return ['type' => 'mp4', 'url' => $v];
        }
        if (preg_match('~^https://[^\s"\'<>]+$~', $v)) return ['type' => 'iframe', 'url' => $v];
        return ['type' => 'none'];
    }

    /** Ofertas ativas da live de uma campanha, na ordem da fila (arrastar no painel). */
    public static function offers(PDO $pdo, array $room): array
    {
        $st = $pdo->prepare("SELECT * FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND offer_role = 'live' AND is_active = 1 ORDER BY id ASC");
        $st->execute([(int)$room['workspace_id'], (int)$room['campaign_id']]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) $out[] = self::config($o) + ['id' => (int)$o['id']];
        return self::ordered($out, $room['offer_order'] ?? null);
    }

    /** Aplica a ordem salva (lista de ids em JSON); ofertas novas vão para o fim. */
    public static function ordered(array $offers, ?string $orderJson): array
    {
        $order = array_values(array_map('intval', (array)(json_decode((string)$orderJson, true) ?: [])));
        if (!$order) return $offers;
        $pos = array_flip($order);
        usort($offers, function ($a, $b) use ($pos) {
            $pa = $pos[$a['id']] ?? PHP_INT_MAX; $pb = $pos[$b['id']] ?? PHP_INT_MAX;
            return $pa === $pb ? $a['id'] <=> $b['id'] : $pa <=> $pb;
        });
        return $offers;
    }

    public static function saveOrder(PDO $pdo, int $roomId, array $ids): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
        $pdo->prepare('UPDATE live_rooms SET offer_order = ? WHERE id = ?')->execute([json_encode(array_slice($ids, 0, 200)), $roomId]);
    }

    /** Oferta da live (linha de upsell_offers) desta campanha, ou null. */
    public static function offerRow(PDO $pdo, int $workspaceId, int $campaignId, int $offerId, bool $activeOnly = true): ?array
    {
        $st = $pdo->prepare("SELECT * FROM upsell_offers WHERE id = ? AND workspace_id = ? AND campaign_id = ? AND offer_role = 'live'" . ($activeOnly ? ' AND is_active = 1' : '') . ' LIMIT 1');
        $st->execute([$offerId, $workspaceId, $campaignId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Cria ou atualiza uma oferta da live (a mesma regra do painel antigo e do novo).
     * @throws \InvalidArgumentException com a mensagem para o usuário
     * @return int id da oferta
     */
    public static function saveOffer(PDO $pdo, int $workspaceId, int $campaignId, array $input): int
    {
        $offerId = (int)($input['offer_id'] ?? 0);
        $mode = ($input['mode'] ?? 'fixed') === 'qty' ? 'qty' : 'fixed';
        $title = mb_substr(trim(strip_tags((string)($input['title'] ?? ''))), 0, 150);
        if ($title === '') throw new \InvalidArgumentException('Dê um nome para a oferta (ex.: Horário premiado).');
        $price = round((float)($input['price'] ?? 0), 2);
        $quotas = (int)($input['quotas'] ?? 0);
        $unit = round((float)($input['unit_price'] ?? 0), 2);
        $min = max(1, (int)($input['min'] ?? 1));
        $max = max($min, min(self::MAX_QTY, (int)($input['max'] ?? 1000)));
        if ($mode === 'fixed' && ($price < 0.01 || $quotas < 1)) throw new \InvalidArgumentException('Informe o preço e quantos números a oferta dá.');
        if ($mode === 'qty' && $unit < 0.01) throw new \InvalidArgumentException('Informe o preço por número.');
        $packages = array_values(array_filter(array_map('intval', (array)($input['packages'] ?? [])), fn($q) => $q >= $min && $q <= $max));
        $theme = [
            'live_mode' => $mode,
            'live_badge' => mb_substr(trim(strip_tags((string)($input['badge'] ?? 'Oferta ao vivo'))), 0, 40) ?: 'Oferta ao vivo',
            'live_unit_price' => $unit,
            'live_min' => $min,
            'live_max' => $max,
            'live_packages' => array_slice($packages, 0, 6),
            'live_highlight' => (int)($input['highlight'] ?? 0),
            'live_duration_min' => max(1, min(180, (int)($input['duration_min'] ?? 10))),
            'cta_label' => mb_substr(trim(strip_tags((string)($input['cta'] ?? 'Comprar no Pix'))), 0, 40) ?: 'Comprar no Pix',
            'cta_bg' => \App\Support\OfferTheme::color($input['color'] ?? '', '#C6FF3D', false),
            'mechanic' => 'direct',
        ];
        $subtitle = mb_substr(trim(strip_tags((string)($input['subtitle'] ?? ''))), 0, 200);
        $priceCol = $mode === 'fixed' ? $price : $unit;
        $quotaCol = $mode === 'fixed' ? $quotas : $min;
        $themeJson = json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($offerId > 0) {
            $row = self::offerRow($pdo, $workspaceId, $campaignId, $offerId, false);
            if (!$row) throw new \InvalidArgumentException('Oferta da live não encontrada.');
            $slug = (string)$row['slug'];
        } else {
            $slug = 'live-oferta-' . $campaignId . '-' . bin2hex(random_bytes(3));
        }
        $pub = json_encode(['title' => $title, 'subtitle' => $subtitle, 'price' => $priceCol, 'quota_count' => $quotaCol, 'checkout_mode' => 'pix_native',
            'vturb_account_id' => '', 'vturb_player_id' => '', 'legacy_checkout_url' => '', 'slug' => $slug, 'theme' => $theme], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($offerId > 0) {
            $pdo->prepare('UPDATE upsell_offers SET title = ?, subtitle = ?, price = ?, quota_count = ?, theme_config = ?, draft_config = ?, published_config = ?, is_published = 1, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$title, $subtitle, $priceCol, $quotaCol, $themeJson, $pub, $pub, $offerId]);
            return $offerId;
        }
        // Publicada desde já: só aparece para o comprador quando for lançada na sala.
        $pdo->prepare("INSERT INTO upsell_offers (workspace_id, campaign_id, title, subtitle, price, quota_count, slug, is_published, published_at, is_active, offer_role, theme_config, draft_config, published_config, checkout_mode) VALUES (?, ?, ?, ?, ?, ?, ?, 1, CURRENT_TIMESTAMP, 1, 'live', ?, ?, ?, 'pix_native')")
            ->execute([$workspaceId, $campaignId, $title, $subtitle, $priceCol, $quotaCol, $slug, $themeJson, $pub, $pub]);
        return (int)$pdo->lastInsertId();
    }

    /** Duplica uma oferta da live (vai para o fim da fila com "(cópia)" no nome). */
    public static function duplicateOffer(PDO $pdo, int $workspaceId, int $campaignId, int $offerId): int
    {
        $row = self::offerRow($pdo, $workspaceId, $campaignId, $offerId);
        if (!$row) throw new \InvalidArgumentException('Oferta da live não encontrada.');
        $c = self::config($row);
        return self::saveOffer($pdo, $workspaceId, $campaignId, [
            'title' => mb_substr($c['title'], 0, 140) . ' (cópia)', 'badge' => $c['badge'], 'subtitle' => $c['subtitle'], 'mode' => $c['mode'],
            'price' => $c['price'], 'quotas' => $c['quotas'], 'unit_price' => $c['unit_price'], 'min' => $c['min'], 'max' => $c['max'],
            'packages' => $c['packages'], 'highlight' => $c['highlight'], 'duration_min' => $c['duration_min'], 'cta' => $c['cta'], 'color' => $c['color'],
        ]);
    }

    public static function deleteOffer(PDO $pdo, array $room, int $offerId): void
    {
        $pdo->prepare("UPDATE upsell_offers SET is_active = 0, is_published = 0 WHERE id = ? AND workspace_id = ? AND campaign_id = ? AND offer_role = 'live'")
            ->execute([$offerId, (int)$room['workspace_id'], (int)$room['campaign_id']]);
        if ((int)($room['current_offer_id'] ?? 0) === $offerId) LiveSession::endOffer($pdo, $room);
        try {
            $pdo->prepare('UPDATE live_schedule SET is_active = 0 WHERE room_id = ? AND offer_id = ?')->execute([(int)$room['id'], $offerId]);
        } catch (\PDOException $e) {} // banco sem a 0054
    }
}
