<?php

declare(strict_types=1);

namespace App\Campaigns;

use PDO;

/**
 * Comunidade VIP: página verde (tema WhatsApp) que fecha o fluxo de ofertas.
 * Depois da última oferta (pagou ou recusou) o comprador cai em /g/{slug} e entra no grupo.
 * A configuração fica em offer_flows.community (JSON) e o endereço em offer_flows.community_slug.
 */
final class Community
{
    public static function defaults(): array
    {
        return [
            'enabled'      => false,
            'group_url'    => '',
            'group_name'   => 'Grupo VIP',
            'headline'     => '{nome}, você ganhou acesso ao Grupo VIP!',
            'intro'        => 'Entre grátis e participe de um sorteio especial.',
            'prize_label'  => 'Sorteio gratuito',
            'prize'        => 'iPhone 18 Pro Max',
            'badge'        => 'Participação grátis',
            'subtitle'     => 'Basta entrar no grupo para participar.',
            'button'       => 'Entrar no grupo VIP',
            'cta_note'     => 'Entrada gratuita. Sem compra adicional.',
            'footer'       => 'Acompanhe as informações do sorteio no grupo.',
            'image_note'   => 'Imagem ilustrativa',
            'messages'     => "Seja bem-vindo(a)! 🎉\nAqui saem os sorteios exclusivos dos membros 🎁\nO iPhone 18 Pro Max vai ser sorteado só aqui dentro 📱\nEntra e fica de olho nos avisos 👀",
            'members'      => 0,
            'timer_minutes' => 0,
            'image_url'    => '',
            'auto_seconds' => 0,
        ];
    }

    public static function sanitize(array $in, array $base = []): array
    {
        $d = array_merge(self::defaults(), $base);
        $out = [];
        $out['enabled'] = filter_var($in['enabled'] ?? $d['enabled'], FILTER_VALIDATE_BOOLEAN);
        $url = trim((string)($in['group_url'] ?? $d['group_url']));
        $out['group_url'] = preg_match('#^https://[^\s<>"\']{4,500}$#i', $url) ? $url : '';
        foreach (['group_name' => 80, 'headline' => 160, 'intro' => 160, 'prize_label' => 80, 'prize' => 80, 'badge' => 60, 'subtitle' => 220, 'button' => 60, 'cta_note' => 120, 'footer' => 160, 'image_note' => 60] as $k => $max) {
            $out[$k] = mb_substr(trim(strip_tags((string)($in[$k] ?? $d[$k]))), 0, $max);
        }
        $msgs = array_filter(array_map(fn($l) => mb_substr(trim(strip_tags($l)), 0, 140), preg_split('/\r?\n/', (string)($in['messages'] ?? $d['messages']))));
        $out['messages'] = implode("\n", array_slice(array_values($msgs), 0, 6));
        $out['members'] = max(0, min(999999, (int)($in['members'] ?? $d['members'])));
        $out['timer_minutes'] = max(0, min(120, (int)($in['timer_minutes'] ?? $d['timer_minutes'])));
        $img = trim((string)($in['image_url'] ?? $d['image_url']));
        $out['image_url'] = preg_match('#^(https://[^\s<>"\']{4,500}|/(?:uploads|assets)/[A-Za-z0-9._-]{1,200})$#', $img) ? $img : '';
        $out['auto_seconds'] = max(0, min(60, (int)($in['auto_seconds'] ?? $d['auto_seconds'])));
        return $out;
    }

    public static function decode(?string $json): array
    {
        $dec = json_decode((string)$json, true);
        return self::sanitize(is_array($dec) ? $dec : []);
    }

    /** Fluxo + config pela página /g/{slug}. */
    public static function bySlug(PDO $pdo, string $slug): ?array
    {
        if (!preg_match('/^[a-z0-9-]{6,40}$/', $slug)) return null;
        try {
            $st = $pdo->prepare('SELECT f.*, c.title AS campaign_title FROM offer_flows f LEFT JOIN campaigns c ON c.id = f.campaign_id WHERE f.community_slug = ? LIMIT 1');
            $st->execute([$slug]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return null;
        }
        if (!$row) return null;
        return ['workspace_id' => (int)$row['workspace_id'], 'campaign_id' => (int)$row['campaign_id'],
            'campaign_title' => (string)($row['campaign_title'] ?? ''), 'slug' => $slug, 'config' => self::decode($row['community'] ?? null)];
    }

    /** Endereço da comunidade para o fim do fluxo ('' quando desligada ou sem link do grupo). */
    public static function urlFor(?array $flow, string $token = ''): string
    {
        if (!$flow || empty($flow['community_slug'])) return '';
        $c = $flow['community'] ?? [];
        if (empty($c['enabled']) || empty($c['group_url'])) return '';
        return '/g/' . rawurlencode((string)$flow['community_slug']) . ($token !== '' ? '?token=' . urlencode($token) : '');
    }
}
