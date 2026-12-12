<?php

namespace App\Auth;

/**
 * Sessão do painel em cookie HttpOnly (o JavaScript da página não consegue ler o token).
 *
 * - HttpOnly: um script injetado na página não rouba a sessão.
 * - SameSite=Strict: o navegador não envia o cookie em chamadas que partem de outro site.
 * - Secure quando a requisição chega por HTTPS.
 * - Path=/api/: o cookie só vai para a API.
 * Para escrita (POST/PUT/DELETE) com o cookie, a API exige também o cabeçalho X-Requested-With,
 * que formulários de outros sites não conseguem enviar (proteção extra contra CSRF).
 */
final class AdminCookie
{
    public const NAME = 'upscale_admin';

    public static function read(): ?string
    {
        $v = trim((string) ($_COOKIE[self::NAME] ?? ''));
        return $v !== '' && strlen($v) <= 200 ? $v : null;
    }

    public static function set(string $token, string $expiresAtUtc): void
    {
        $expires = strtotime($expiresAtUtc . ' UTC') ?: (time() + 12 * 3600);
        self::send($token, $expires);
    }

    public static function clear(): void
    {
        self::send('', time() - 3600);
    }

    /** Escrita com o cookie só vale com o cabeçalho que o próprio painel envia. */
    public static function writeAllowed(): bool
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        return trim((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== '';
    }

    private static function send(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }
        $https = (($_SERVER['HTTPS'] ?? '') === 'on') || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        setcookie(self::NAME, $value, [
            'expires'  => $expires,
            'path'     => '/api/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }
}
