<?php

namespace App\Campaigns;

use App\Support\OfferTheme;
use PDO;

/**
 * Ofertas que entram no fluxo de ofertas (upsell e downsell da campanha): lista para o construtor,
 * criação a partir de um modelo visual e edição rápida (nome, preço, preço "de", texto do botão...).
 * Usado pelo painel antigo (api/admin/offer-flow.php) e pelo Funil de vendas novo (api/admin/v2/funil.php).
 */
final class OfferFlowOffers
{
    /** Nome curto de cada modelo visual (biblioteca de modelos). */
    public const MODELS = [
        'vsl'        => ['name' => 'VSL em destaque', 'short' => 'VSL', 'hint' => 'Vídeo grande e botão logo abaixo.'],
        'stories'    => ['name' => 'Stories', 'short' => 'Stories', 'hint' => 'Tela cheia, no jeito do Instagram.'],
        'roleta'     => ['name' => 'Roleta com vídeo', 'short' => 'Roleta', 'hint' => 'O comprador gira e libera a oferta.'],
        'raspadinha' => ['name' => 'Raspadinha com vídeo', 'short' => 'Raspadinha', 'hint' => 'O comprador raspa e libera a oferta.'],
        'downsell'   => ['name' => 'Downsell com anel do tempo', 'short' => 'Downsell', 'hint' => 'Oferta menor com contagem regressiva.'],
    ];

    /** Ofertas ativas (upsell/downsell) da campanha, com o que o construtor precisa para desenhar o cartão. */
    public static function forCampaign(PDO $pdo, array $config, int $workspaceId, int $campaignId, string $publicBase): array
    {
        $st = $pdo->prepare("SELECT id, title, price, quota_count, slug, offer_role, is_published, is_active, theme_config, draft_config, published_config FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND is_active = 1 AND offer_role IN ('upsell', 'downsell') ORDER BY id ASC");
        $st->execute([$workspaceId, $campaignId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $o) {
            $theme = json_decode((string)($o['theme_config'] ?? ''), true) ?: [];
            $draft = json_decode((string)($o['draft_config'] ?? ''), true) ?: [];
            $t = array_merge($theme, is_array($draft['theme'] ?? null) ? $draft['theme'] : []);
            $layout = OfferTheme::LEGACY_LAYOUTS[$t['layout'] ?? ''] ?? ($t['layout'] ?? '');
            if (!in_array($layout, OfferTheme::LAYOUTS, true)) $layout = OfferTheme::layoutForMechanic($t['mechanic'] ?? null, (string)$o['offer_role']);
            $out[] = [
                'id' => (int)$o['id'],
                'title' => (string)($draft['title'] ?? $o['title']),
                'price' => (float)($draft['price'] ?? $o['price']),
                'quota_count' => (int)($draft['quota_count'] ?? $o['quota_count']),
                'role' => (string)$o['offer_role'],
                'is_published' => (bool)$o['is_published'],
                'layout' => $layout,
                'mechanic' => (string)($t['mechanic'] ?? 'scratch'),
                'color' => (string)($t['cta_bg'] ?? ($t['primary_color'] ?? '#1764FF')),
                'has_video' => !empty($t['vturb_embed']) || !empty($t['video_src']),
                'anchor_price' => isset($t['anchor_price']) ? (float)$t['anchor_price'] : null,
                'cta_label' => (string)($t['cta_label'] ?? ''),
                'public_url' => \App\Support\PrivateAccess::previewUrl($config, $publicBase . '/o/' . $o['slug']),
                'slug' => (string)$o['slug'],
                'pending' => self::pending($o, $draft),
            ];
        }
        return $out;
    }

    /** Rascunho com mudanças que ainda não estão na página publicada. */
    private static function pending(array $o, array $draft): bool
    {
        if (empty($o['is_published']) || !$draft) return false;
        $pub = json_decode((string)($o['published_config'] ?? ''), true) ?: [];
        $k = fn($c) => [(string)($c['title'] ?? ''), round((float)($c['price'] ?? 0), 2), (int)($c['quota_count'] ?? 0), (string)($c['theme']['layout'] ?? ''), (string)($c['theme']['cta_bg'] ?? ''),
            round((float)($c['theme']['anchor_price'] ?? 0), 2), (string)($c['theme']['cta_label'] ?? '')];
        return $pub ? $k($pub) !== $k($draft) : false;
    }

    /** Cria uma oferta em rascunho já com o modelo visual escolhido. Devolve o id. */
    public static function create(PDO $pdo, int $workspaceId, array $campaign, string $role, string $layout): int
    {
        $campaignId = (int)$campaign['id'];
        $role = $role === 'downsell' ? 'downsell' : 'upsell';
        if (!in_array($layout, OfferTheme::LAYOUTS, true)) $layout = 'vsl';
        $presets = json_decode((string)@file_get_contents(dirname(__DIR__, 2) . '/assets/experience-presets.json'), true) ?: [];
        $presetTheme = $presets[$layout]['theme'] ?? ['layout' => $layout];

        // Preço e números sugeridos a partir do upsell que a campanha já tem (o downsell sugere a metade).
        $st = $pdo->prepare("SELECT price, quota_count FROM upsell_offers WHERE workspace_id = ? AND campaign_id = ? AND offer_role = 'upsell' AND is_active = 1 ORDER BY id ASC LIMIT 1");
        $st->execute([$workspaceId, $campaignId]);
        $base = $st->fetch(PDO::FETCH_ASSOC) ?: ['price' => (float)$campaign['ticket_price'] ?: 90, 'quota_count' => 100];
        $price = $role === 'downsell' ? max(1, round((float)$base['price'] / 2)) : (float)$base['price'];
        $quotas = $role === 'downsell' ? max(1, (int)floor((int)$base['quota_count'] / 2)) : (int)$base['quota_count'];
        $cnt = $pdo->prepare('SELECT COUNT(*) FROM upsell_offers WHERE campaign_id = ?');
        $cnt->execute([$campaignId]);
        $count = (int)$cnt->fetchColumn();
        $title = ($role === 'downsell' ? 'Downsell ' : 'Upsell ') . ($count + 1);
        $theme = OfferTheme::fromInput(['theme' => $presetTheme], [], $title, $price);
        $slug = ($role === 'downsell' ? 'downsell-' : 'oferta-') . $campaignId . '-' . bin2hex(random_bytes(3));
        $themeJson = json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $draft = json_encode(['title' => $title, 'subtitle' => (string)$campaign['title'], 'price' => $price, 'quota_count' => $quotas,
            'vturb_account_id' => '', 'vturb_player_id' => '', 'legacy_checkout_url' => '', 'checkout_mode' => 'pix_native',
            'slug' => $slug, 'theme' => $theme], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $pdo->prepare("INSERT INTO upsell_offers (workspace_id, campaign_id, title, subtitle, price, quota_count, slug, is_published, is_active, offer_role, theme_config, draft_config, checkout_mode) VALUES (?, ?, ?, ?, ?, ?, ?, 0, 1, ?, ?, ?, 'pix_native')")
            ->execute([$workspaceId, $campaignId, $title, (string)$campaign['title'], $price, $quotas, $slug, $role, $themeJson, $draft]);
        return (int)$pdo->lastInsertId();
    }

    /**
     * Edição rápida: nome, preço, números, modelo, cor do botão, preço "de" (anchor_price) e texto do botão (cta_label).
     * Salva no rascunho; com $publish também publica (o que o comprador vê).
     * @throws \InvalidArgumentException com a mensagem para o usuário (código = status HTTP)
     */
    public static function quickEdit(PDO $pdo, int $workspaceId, int $campaignId, int $offerId, array $input, bool $publish): void
    {
        $st = $pdo->prepare("SELECT * FROM upsell_offers WHERE id = ? AND workspace_id = ? AND campaign_id = ? AND is_active = 1");
        $st->execute([$offerId, $workspaceId, $campaignId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new \InvalidArgumentException('Oferta não encontrada nesta campanha.', 404);
        if ($publish) \App\Pix\GatewayFactory::assertCheckout($pdo, $workspaceId, $row['checkout_mode'] ?? 'pix_native');

        $stored = json_decode((string)($row['theme_config'] ?? ''), true) ?: [];
        $draft = json_decode((string)($row['draft_config'] ?? ''), true) ?: [];
        $theme = array_merge($stored, is_array($draft['theme'] ?? null) ? $draft['theme'] : []);

        $title = mb_substr(trim(strip_tags((string)($input['title'] ?? ($draft['title'] ?? $row['title'])))), 0, 120);
        if ($title === '') throw new \InvalidArgumentException('Dê um nome para a oferta.', 422);
        $price = round((float)str_replace(',', '.', (string)($input['price'] ?? ($draft['price'] ?? $row['price']))), 2);
        if ($price <= 0 || $price > 100000) throw new \InvalidArgumentException('Preço inválido.', 422);
        $quotas = (int)($input['quota_count'] ?? ($draft['quota_count'] ?? $row['quota_count']));
        if ($quotas < 1 || $quotas > 1000000) throw new \InvalidArgumentException('Quantidade de números inválida.', 422);

        $patch = [];
        if (isset($input['layout']) && in_array($input['layout'], OfferTheme::LAYOUTS, true)) {
            $patch['layout'] = $input['layout'];
            $patch['mechanic'] = ['roleta' => 'wheel', 'raspadinha' => 'scratch'][$input['layout']] ?? 'direct';
        }
        if (isset($input['cta_bg']) && preg_match('/^#[0-9a-fA-F]{6}$/', (string)$input['cta_bg'])) {
            $patch['cta_bg'] = $input['cta_bg'];
            $patch['accent_color'] = $input['cta_bg'];
        }
        if (array_key_exists('anchor_price', $input) && $input['anchor_price'] !== null && $input['anchor_price'] !== '') {
            $anchor = round((float)str_replace(',', '.', (string)$input['anchor_price']), 2);
            if ($anchor < 0 || $anchor > 1000000) throw new \InvalidArgumentException('Preço "de" inválido.', 422);
            if ($anchor > 0 && $anchor <= $price) throw new \InvalidArgumentException('O preço "de" precisa ser maior que o preço da oferta.', 422);
            $patch['anchor_price'] = $anchor;
        }
        if (array_key_exists('cta_label', $input)) {
            $label = mb_substr(trim(strip_tags((string)$input['cta_label'])), 0, 60);
            if ($label === '') throw new \InvalidArgumentException('Escreva o texto do botão.', 422);
            $patch['cta_label'] = $label;
        }
        $theme = OfferTheme::fromInput(['theme' => $patch], $theme, $title, $price);

        $slug = (string)($draft['slug'] ?? '') ?: (string)$row['slug'];
        if ($slug === '') $slug = ($row['offer_role'] === 'downsell' ? 'downsell-' : 'oferta-') . $campaignId . '-' . bin2hex(random_bytes(3));
        $full = array_merge([
            'subtitle' => (string)$row['subtitle'], 'vturb_account_id' => (string)$row['vturb_account_id'], 'vturb_player_id' => (string)$row['vturb_player_id'],
            'legacy_checkout_url' => (string)$row['legacy_checkout_url'], 'checkout_mode' => (string)($row['checkout_mode'] ?: 'pix_native'),
        ], $draft, ['title' => $title, 'price' => $price, 'quota_count' => $quotas, 'slug' => $slug, 'theme' => $theme, 'updated_at' => date('Y-m-d H:i:s')]);
        $fullJson = json_encode($full, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $themeJson = json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($publish) {
            $dup = $pdo->prepare('SELECT id FROM upsell_offers WHERE slug = ? AND id <> ? LIMIT 1');
            $dup->execute([$slug, $offerId]);
            if ($dup->fetch()) {
                $slug .= '-' . bin2hex(random_bytes(2));
                $full['slug'] = $slug;
                $fullJson = json_encode($full, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $pdo->prepare('UPDATE upsell_offers SET title = ?, price = ?, quota_count = ?, slug = ?, theme_config = ?, draft_config = ?, published_config = ?,
                is_published = 1, published_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$title, $price, $quotas, $slug, $themeJson, $fullJson, $fullJson, $offerId]);
        } else {
            $pdo->prepare('UPDATE upsell_offers SET draft_config = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$fullJson, $offerId]);
        }
    }
}
