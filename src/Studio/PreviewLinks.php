<?php

namespace App\Studio;

use App\Support\OfferTheme;
use PDO;

/**
 * "Abrir no meu celular": link temporário (24 h) que mostra o RASCUNHO da oferta no celular,
 * com a linha do tempo real do palco, sem Pix de verdade e sem contar visita.
 * Tabela studio_preview_links (migration 0049).
 */
final class PreviewLinks
{
    public const TTL_HOURS = 24;

    public function __construct(private PDO $pdo) {}

    public function create(int $workspaceId, int $offerId): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $expires = gmdate('Y-m-d H:i:s', time() + self::TTL_HOURS * 3600);
        // Limpa links vencidos (barato e mantém a tabela pequena).
        $this->pdo->prepare('DELETE FROM studio_preview_links WHERE expires_at < ?')->execute([gmdate('Y-m-d H:i:s')]);
        $this->pdo->prepare('INSERT INTO studio_preview_links (token, workspace_id, offer_id, expires_at) VALUES (?, ?, ?, ?)')
            ->execute([$token, $workspaceId, $offerId, $expires]);
        return ['token' => $token, 'expires_at' => DeviceChecks::iso($expires)];
    }

    /** Linha da oferta para um token válido, ou null. */
    public function resolve(string $token): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token)) return null;
        $st = $this->pdo->prepare('SELECT * FROM studio_preview_links WHERE token = ? AND expires_at >= ? LIMIT 1');
        $st->execute([$token, gmdate('Y-m-d H:i:s')]);
        $link = $st->fetch(PDO::FETCH_ASSOC);
        if (!$link) return null;
        $st = $this->pdo->prepare('SELECT * FROM upsell_offers WHERE id = ? AND workspace_id = ? LIMIT 1');
        $st->execute([(int)$link['offer_id'], (int)$link['workspace_id']]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Dados que a página da oferta (index.html) recebe para mostrar o rascunho.
     * id = 0 e modelo = true: não registra visita e o botão abre só a demonstração do Pix.
     */
    public static function payload(array $offer): array
    {
        $draft = json_decode((string)($offer['draft_config'] ?? ''), true);
        $draft = is_array($draft) ? $draft : [];
        $stored = json_decode((string)($offer['theme_config'] ?? ''), true);
        $theme = OfferTheme::merge(is_array($draft['theme'] ?? null) ? $draft['theme'] : (is_array($stored) ? $stored : []));
        return [
            'offer_role' => (string)($offer['offer_role'] ?? 'upsell'),
            'live_url' => '', 'next_url' => '', 'downsell_url' => '',
            'id' => 0,
            'workspace_id' => 0,
            'title' => (string)($draft['title'] ?? $offer['title'] ?? ''),
            'subtitle' => (string)($draft['subtitle'] ?? $offer['subtitle'] ?? ''),
            'price' => (float)($draft['price'] ?? $offer['price'] ?? 0),
            'quota_count' => (int)($draft['quota_count'] ?? $offer['quota_count'] ?? 0),
            'vturb_account_id' => (string)($draft['vturb_account_id'] ?? $offer['vturb_account_id'] ?? ''),
            'vturb_player_id' => (string)($draft['vturb_player_id'] ?? $offer['vturb_player_id'] ?? ''),
            'legacy_checkout_url' => '',
            'checkout_mode' => (string)($offer['checkout_mode'] ?? 'pix_native'),
            'slug' => (string)($offer['slug'] ?? ''),
            'theme' => $theme,
            'modelo' => true,
        ];
    }

    /** HTML da página da oferta com o rascunho injetado (mesmo esquema do modelo.php). */
    public static function render(string $indexHtml, array $payload): string
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $inject = '<meta name="robots" content="noindex, nofollow">' . "\n" . '<script>window.__INITIAL_OFFER_DATA__ = ' . $json . ';</script>' . "\n" . '</head>';
        $pos = stripos($indexHtml, '</head>');
        if ($pos === false) return $indexHtml;
        return substr($indexHtml, 0, $pos) . $inject . substr($indexHtml, $pos + 7);
    }
}
