<?php
declare(strict_types=1);

namespace App\Security;

use PDO;

/**
 * CORS das rotas do comprador e das integrações (plano 2.6): lista de origens.
 *
 * Origem conhecida = o próprio domínio da requisição, o domínio base (BASE_DOMAIN) e seus subdomínios,
 * os domínios próprios dos clientes (custom_domains) e os de CORS_EXTRA_ORIGINS (separados por vírgula).
 *
 * CORS_MODE:
 *  - report (padrão): continua liberando para todos (*), como antes, e registra na Central de erros cada
 *    origem desconhecida (uma vez por dia por origem). Serve para descobrir quem chama de fora antes de fechar.
 *  - enforce: só devolve Access-Control-Allow-Origin para origem conhecida. Ligar depois de alguns dias
 *    em report sem origens desconhecidas legítimas (ou com elas em CORS_EXTRA_ORIGINS).
 *  - off: libera para todos, sem registrar.
 * Chamadas de servidor para servidor (webhook da rifa) não mandam Origin e não são afetadas.
 */
final class Cors
{
    public static function mode(): string
    {
        $m = strtolower((string)(getenv('CORS_MODE') ?: 'report'));
        return in_array($m, ['report', 'enforce', 'off'], true) ? $m : 'report';
    }

    /** Host de uma origem (https://a.b.com:443 → a.b.com), ou null se inválida. */
    public static function originHost(string $origin): ?string
    {
        $h = parse_url($origin, PHP_URL_HOST);
        return is_string($h) && $h !== '' ? strtolower($h) : null;
    }

    public static function known(?PDO $pdo, string $origin, string $requestHost, string $baseDomain): bool
    {
        $host = self::originHost($origin);
        if ($host === null) return false;
        $req = strtolower((string)preg_replace('/:\d+$/', '', $requestHost));
        $base = strtolower(trim($baseDomain));
        if ($host === $req) return true;
        if ($base !== '' && ($host === $base || str_ends_with($host, '.' . $base))) return true;
        foreach (array_filter(array_map('trim', explode(',', (string)getenv('CORS_EXTRA_ORIGINS')))) as $extra) {
            $eh = self::originHost(str_contains($extra, '://') ? $extra : 'https://' . $extra);
            if ($eh !== null && $eh === $host) return true;
        }
        if ($pdo) {
            try {
                $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
                $st = $pdo->prepare('SELECT 1 FROM custom_domains WHERE domain IN (?, ?) LIMIT 1');
                $st->execute([$host, $bare]);
                if ($st->fetchColumn()) return true;
            } catch (\PDOException $e) {
                return true; // sem como conferir: não bloqueia
            }
        }
        return false;
    }

    /**
     * Manda os cabeçalhos de CORS para uma rota pública. Devolve a origem liberada ('*', a origem ou null).
     */
    public static function apply(?PDO $pdo, ?int $workspaceId, string $baseDomain): ?string
    {
        $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
        $mode = self::mode();
        $allow = '*';
        if ($origin !== '' && $mode !== 'off') {
            $known = self::known($pdo, $origin, (string)($_SERVER['HTTP_HOST'] ?? ''), $baseDomain);
            if (!$known && $mode === 'report') {
                self::report($pdo, $workspaceId, $origin);
            }
            if ($mode === 'enforce') {
                $allow = $known ? $origin : null;
            }
        }
        if ($allow !== null) {
            header('Access-Control-Allow-Origin: ' . $allow);
            if ($allow !== '*') header('Vary: Origin');
            header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Api-Token, Token, X-Admin-Token, X-Debug-Workspace, X-Workspace');
        }
        return $allow;
    }

    private static function report(?PDO $pdo, ?int $workspaceId, string $origin): void
    {
        try {
            $host = self::originHost($origin) ?? substr($origin, 0, 100);
            if (\App\Support\SharedState::available() && !\App\Support\SharedState::claim('cors:' . sha1($host), 86400)) return;
            $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
            \App\Errors\Recorder::server($pdo, $workspaceId, 'cors_origin', 'Chamada de um site fora da lista: ' . $host,
                ['origem' => $host, 'rota' => $path, 'modo' => 'report'], 'cors:' . $host);
        } catch (\Throwable $e) {
            // registro nunca atrapalha a resposta
        }
    }
}
