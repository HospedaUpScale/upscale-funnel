<?php

namespace App\Studio;

use App\Support\OfferTheme;
use PDO;

/**
 * Rascunho e publicação das chaves que o Estúdio edita. Mesmo formato do api/admin/offer.php
 * (theme_config = tema de trabalho, draft_config = oferta completa congelada, published_config = versão no ar),
 * mas só aceita as chaves do Estúdio e nunca mexe em vídeo, slug, preço ou checkout.
 */
final class Draft
{
    public const KEYS = ['layout', 'lx_booster_title', 'lx_booster_chance', 'cta_label', 'lx_booster_at', 'lx_cta_at',
        'cta_bg', 'primary_color', 'lx_card_color', 'lx_video_pos', 'lx_gradient_height', Optimizer::VIDEO_HEIGHT_KEY];

    public function __construct(private PDO $pdo) {}

    /** Só as chaves permitidas (e que existem no OfferTheme). */
    public static function pick(mixed $theme): array
    {
        if (!is_array($theme)) return [];
        $defaults = OfferTheme::defaults();
        $out = [];
        foreach (self::KEYS as $k) {
            if (array_key_exists($k, $theme) && array_key_exists($k, $defaults) && !is_array($theme[$k])) $out[$k] = $theme[$k];
        }
        return $out;
    }

    public static function storedTheme(array $offer): array
    {
        $draft = json_decode((string)($offer['draft_config'] ?? ''), true);
        if (is_array($draft) && is_array($draft['theme'] ?? null)) return $draft['theme'];
        $t = json_decode((string)($offer['theme_config'] ?? ''), true);
        return is_array($t) ? $t : [];
    }

    /** Grava o rascunho (e publica se $publish). Devolve a linha atualizada. */
    public function save(array $offer, array $changes, bool $publish = false): array
    {
        $stored = self::storedTheme($offer);
        $theme = OfferTheme::fromInput(['theme' => self::pick($changes), 'offer_role' => (string)($offer['offer_role'] ?? 'upsell')],
            $stored, (string)$offer['title'], (float)$offer['price']);
        // fromInput não conhece o embed salvo: mantém os dados do vídeo como estavam.
        foreach (['vturb_script_url', 'vturb_aspect_ratio', 'vturb_embed', 'video_src'] as $k) {
            if (array_key_exists($k, $stored)) $theme[$k] = $stored[$k];
        }
        $prev = json_decode((string)($offer['draft_config'] ?? ''), true);
        $full = (is_array($prev) ? $prev : []);
        $full = array_merge([
            'title' => (string)$offer['title'], 'subtitle' => (string)($offer['subtitle'] ?? ''),
            'price' => (float)$offer['price'], 'quota_count' => (int)$offer['quota_count'],
            'vturb_account_id' => (string)($offer['vturb_account_id'] ?? ''), 'vturb_player_id' => (string)($offer['vturb_player_id'] ?? ''),
            'legacy_checkout_url' => (string)($offer['legacy_checkout_url'] ?? ''), 'checkout_mode' => (string)($offer['checkout_mode'] ?? 'pix_native'),
            'slug' => (string)($offer['slug'] ?? ''),
        ], $full, ['theme' => $theme, 'updated_at' => date('Y-m-d H:i:s')]);
        $themeJson = json_encode($theme, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $draftJson = json_encode($full, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($publish) {
            $this->pdo->prepare('UPDATE upsell_offers SET theme_config = ?, draft_config = ?, published_config = ?, is_published = 1,
                published_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND workspace_id = ?')
                ->execute([$themeJson, $draftJson, $draftJson, (int)$offer['id'], (int)$offer['workspace_id']]);
        } else {
            $this->pdo->prepare('UPDATE upsell_offers SET theme_config = ?, draft_config = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND workspace_id = ?')
                ->execute([$themeJson, $draftJson, (int)$offer['id'], (int)$offer['workspace_id']]);
        }
        $st = $this->pdo->prepare('SELECT * FROM upsell_offers WHERE id = ?');
        $st->execute([(int)$offer['id']]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: $offer;
    }
}
