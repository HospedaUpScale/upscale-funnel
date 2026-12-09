<?php

namespace App\Errors;

use App\Security\RateLimiter;
use PDO;

/**
 * Entrada do api/events.php: lote enviado pela página do comprador via navigator.sendBeacon
 * (text/plain com JSON). Valida tamanho e formato, aplica limite por IP e por sessão, descobre o
 * cliente pela oferta (nunca confia em workspace vindo do navegador) e grava erros + jornada.
 *
 * Formato: { v:1, s:"sessão anônima", o: id da oferta, st: passo atual, u:{s,m,c} utm, r: domínio de origem,
 *            e: [ { k:"error"|"journey", n: tipo/passo, m: mensagem, st: passo, d:{...}, t: ms desde a abertura } ] }
 */
class Intake
{
    public const MAX_BYTES = 16384;
    public const MAX_EVENTS = 25;
    public const IP_LIMIT = 60;        // lotes por minuto por IP
    public const IP_WINDOW = 60;
    public const SESSION_LIMIT = 30;   // lotes a cada 10 minutos por sessão
    public const SESSION_WINDOW = 600;

    /** @return array{accepted:int, reason:string} */
    public static function handle(PDO $pdo, string $raw, string $ip, string $ua, ?RateLimiter $limiter = null): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) return ['accepted' => 0, 'reason' => 'size'];
        $p = json_decode($raw, true);
        if (!is_array($p) || !isset($p['e']) || !is_array($p['e'])) return ['accepted' => 0, 'reason' => 'format'];

        $session = Recorder::cleanSession((string)($p['s'] ?? ''));
        if ($session === 'anon' || strlen($session) < 8) return ['accepted' => 0, 'reason' => 'session'];

        $limiter = $limiter ?? new RateLimiter();
        $ipKey = 'events_ip:' . $ip;
        $sesKey = 'events_ses:' . $session;
        if ($limiter->isTooManyAttempts($ipKey, self::IP_LIMIT, self::IP_WINDOW)) return ['accepted' => 0, 'reason' => 'limit_ip'];
        if ($limiter->isTooManyAttempts($sesKey, self::SESSION_LIMIT, self::SESSION_WINDOW)) return ['accepted' => 0, 'reason' => 'limit_session'];
        $limiter->hit($ipKey);
        $limiter->hit($sesKey);

        $offerId = (int)($p['o'] ?? 0);
        if ($offerId <= 0) return ['accepted' => 0, 'reason' => 'offer'];
        $st = $pdo->prepare('SELECT workspace_id FROM upsell_offers WHERE id = ? LIMIT 1');
        $st->execute([$offerId]);
        $workspaceId = (int)($st->fetchColumn() ?: 0);
        if ($workspaceId <= 0) return ['accepted' => 0, 'reason' => 'offer'];

        $agent = Recorder::parseUserAgent($ua);
        $utm = is_array($p['u'] ?? null) ? $p['u'] : [];
        $base = [
            'session_id'   => $session,
            'offer_id'     => $offerId,
            'device'       => $agent['device'],
            'browser'      => $agent['browser'],
            'os'           => $agent['os'],
            'utm_source'   => self::str($utm['s'] ?? null, 120),
            'utm_medium'   => self::str($utm['m'] ?? null, 120),
            'utm_campaign' => self::str($utm['c'] ?? null, 160),
            'origin'       => self::host($p['r'] ?? null),
        ];

        $now = time();
        $accepted = 0;
        foreach (array_slice($p['e'], 0, self::MAX_EVENTS) as $ev) {
            if (!is_array($ev)) continue;
            $k = (string)($ev['k'] ?? '');
            $n = (string)($ev['n'] ?? '');
            $step = (string)($ev['st'] ?? ($p['st'] ?? ''));
            // Horário: a página manda há quantos ms o evento aconteceu (lote atrasado pela rede/buffer).
            $ago = isset($ev['a']) ? max(0, min(86400, (int)$ev['a'] / 1000)) : 0;
            $at = gmdate('Y-m-d H:i:s', (int)($now - $ago));
            $detail = is_array($ev['d'] ?? null) ? $ev['d'] : [];
            try {
                if ($k === 'error' && isset(Recorder::CATALOG[$n]) && !in_array($n, ['server_pix', 'webhook_refused', 'raffle_notify', 'sale_refused'], true)) {
                    Recorder::recordError($pdo, $workspaceId, $base + [
                        'kind' => $n, 'message' => self::str($ev['m'] ?? '', 500) ?? '', 'step' => $step, 'detail' => $detail, 'at' => $at,
                    ]);
                    $accepted++;
                } elseif ($k === 'journey' && in_array($n, Recorder::JOURNEY, true)) {
                    Recorder::recordJourney($pdo, $workspaceId, $base + ['event' => $n, 'step' => $step, 'detail' => $detail, 'at' => $at]);
                    $accepted++;
                }
            } catch (\Throwable $e) {
                // Um evento ruim não derruba o lote.
            }
        }
        return ['accepted' => $accepted, 'reason' => 'ok'];
    }

    private static function str(mixed $v, int $len): ?string
    {
        if (!is_scalar($v)) return null;
        $s = trim((string)$v);
        return $s === '' ? null : mb_substr($s, 0, $len);
    }

    private static function host(mixed $v): ?string
    {
        if (!is_string($v) || $v === '') return null;
        $h = parse_url(str_contains($v, '://') ? $v : 'https://' . $v, PHP_URL_HOST);
        return is_string($h) ? mb_substr(strtolower($h), 0, 160) : null;
    }
}
