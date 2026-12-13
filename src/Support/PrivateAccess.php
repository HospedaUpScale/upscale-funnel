<?php

namespace App\Support;

use PDO;

/**
 * Acesso restrito no domínio do cliente.
 *
 * As páginas pós-compra (oferta /o/, live /l/ e a raiz) saem num subdomínio do próprio
 * cliente (ex.: oferta.rifadocliente.com.br), apontado para a upScale. Nesse domínio elas
 * só abrem para quem chega pelo link da compra (token válido do card, 24 h) ou pelo link
 * de pré-visualização assinado que o painel gera. Qualquer outro acesso vai para o site
 * da rifa do cliente, e nada é indexado.
 *
 * No domínio do sistema (upscalefunnel.site) nada muda: editor, pré-visualização e testes.
 */
class PrivateAccess
{
    /** Domínios-raiz públicos: não dá para "subir" um nível a partir deles. */
    private const PUBLIC_SUFFIXES = ['com.br', 'net.br', 'org.br', 'app.br', 'art.br', 'blog.br', 'eco.br', 'tec.br', 'com', 'net', 'org', 'io', 'app', 'site', 'online', 'store', 'shop', 'club', 'bet'];

    public static function currentHost(): string
    {
        $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        return preg_replace('/:\d+$/', '', $host) ?? '';
    }

    /** Domínio do próprio sistema (painel, editor, pré-visualizações): nunca restrito. */
    public static function isSystemHost(string $host, array $config): bool
    {
        foreach (['upscalefunnel.site', strtolower((string)($config['base_domain'] ?? ''))] as $d) {
            if ($d !== '' && ($host === $d || $host === 'www.' . $d)) return true;
        }
        return in_array($host, ['localhost', '127.0.0.1'], true);
    }

    /** Workspace dono do domínio atual, quando ele é um domínio de cliente ativo. */
    public static function customDomainWorkspace(PDO $pdo, string $host): ?int
    {
        if ($host === '') return null;
        try {
            $st = $pdo->prepare("SELECT workspace_id FROM custom_domains WHERE domain = ? AND status = 'active' LIMIT 1");
            $st->execute([$host]);
            $id = $st->fetchColumn();
            return $id ? (int)$id : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function validCardToken(PDO $pdo, int $workspaceId, string $token): bool
    {
        if (!preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $token)) return false;
        try {
            $st = $pdo->prepare('SELECT 1 FROM order_access_tokens WHERE token = ? AND workspace_id = ? AND expires_at > CURRENT_TIMESTAMP LIMIT 1');
            $st->execute([$token, $workspaceId]);
            return (bool)$st->fetchColumn();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Chave das assinaturas de pré-visualização (valem 1 dia). Não depende mais do SUPER_ADMIN_TOKEN, que vai
     * ser desligado (decisão do CTO, 13/12/2026): APP_KEY quando houver, senão os segredos de postback/webhook.
     */
    private static function secret(array $config): string
    {
        $app = (string)(\App\Support\Env::get('APP_KEY', '') ?: '');
        if ($app !== '') return 'preview|' . $app;
        $s = (string)($config['postback_secret'] ?? '') . '|' . (string)($config['webhook_secret'] ?? '');
        return $s !== '|' ? $s : 'upscale-preview';
    }

    /** Assinatura de pré-visualização de um caminho (/o/slug ou /l/slug), válida no dia (UTC). */
    public static function previewSignature(array $config, string $path, ?string $day = null): string
    {
        $day = $day ?? gmdate('Y-m-d');
        return substr(hash_hmac('sha256', strtolower(rtrim($path, '/')) . '|' . $day, self::secret($config)), 0, 24);
    }

    public static function validPreview(array $config, string $path, string $sig): bool
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $sig)) return false;
        foreach ([gmdate('Y-m-d'), gmdate('Y-m-d', time() - 86400)] as $day) {
            if (hash_equals(self::previewSignature($config, $path, $day), $sig)) return true;
        }
        return false;
    }

    /** Link de pré-visualização para o painel: abre mesmo no domínio restrito (vale hoje e amanhã). */
    public static function previewUrl(array $config, string $url): string
    {
        if ($url === '') return $url;
        $path = (string)(parse_url($url, PHP_URL_PATH) ?: '');
        if (!preg_match('#^/[olg]/[a-z0-9-]+/?$#i', $path)) return $url;
        return $url . (str_contains($url, '?') ? '&' : '?') . 'preview=' . self::previewSignature($config, $path);
    }

    /** Site da rifa do cliente: o domínio um nível acima (oferta.rifa.com.br → rifa.com.br). */
    public static function parentSite(string $host): ?string
    {
        $parts = explode('.', $host);
        if (count($parts) < 3) return null;
        $parent = implode('.', array_slice($parts, 1));
        if (in_array($parent, self::PUBLIC_SUFFIXES, true) || !str_contains($parent, '.')) return null;
        return 'https://' . $parent . '/';
    }

    /**
     * Barra quem chega sem o link da compra no domínio do cliente.
     * Chamar antes de qualquer saída. Domínio do sistema: não faz nada.
     */
    public static function guard(PDO $pdo, array $config, ?string $path = null): void
    {
        $host = self::currentHost();
        if (self::isSystemHost($host, $config)) return;
        $wsId = self::customDomainWorkspace($pdo, $host);
        if ($wsId === null) return;

        header('X-Robots-Tag: noindex, nofollow, noarchive');
        $token = trim((string)($_GET['token'] ?? ''));
        if ($token !== '' && self::validCardToken($pdo, $wsId, $token)) return;
        $path = $path ?? (string)(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
        if (self::validPreview($config, $path, trim((string)($_GET['preview'] ?? '')))) return;

        header('Cache-Control: no-store');
        $site = self::parentSite($host);
        if ($site !== null) {
            header('Location: ' . $site, true, 302);
            exit;
        }
        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Página não encontrada</title>'
            . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#07080b;color:#9aa2ae;font:16px system-ui,-apple-system,sans-serif}</style></head>'
            . '<body><p>Página não encontrada.</p></body></html>';
        exit;
    }
}
