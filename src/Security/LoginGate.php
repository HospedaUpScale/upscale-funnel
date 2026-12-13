<?php

namespace App\Security;

use App\Support\Env;

/**
 * Entrada escondida do painel. Com ADMIN_LOGIN_CODE definido (EasyPanel → Ambiente), a tela de login
 * só abre para quem passou por /admin/<código> (ou pelo link de entrada do parceiro, ou por um convite
 * de senha), que grava um cookie neste navegador. Quem não tem o cookie recebe 404.
 * É uma camada extra: o login continua exigindo e-mail e senha.
 */
final class LoginGate
{
    public const COOKIE = 'ups_gate';

    public static function code(): string
    {
        return trim((string)(Env::get('ADMIN_LOGIN_CODE', '') ?: ''));
    }

    public static function enabled(): bool
    {
        return strlen(self::code()) >= 6;
    }

    /** Valor do cookie (e do ?g= dos convites). Muda se o código mudar. */
    public static function pass(): string
    {
        return substr(hash_hmac('sha256', 'login-gate', self::code()), 0, 32);
    }

    public static function allowed(): bool
    {
        if (!self::enabled()) return true;
        $c = (string)($_COOKIE[self::COOKIE] ?? '');
        return $c !== '' && hash_equals(self::pass(), $c);
    }

    public static function checkCode(string $given): bool
    {
        return self::enabled() && $given !== '' && hash_equals(self::code(), $given);
    }

    public static function checkPass(string $given): bool
    {
        return self::enabled() && $given !== '' && hash_equals(self::pass(), $given);
    }

    public static function grant(): void
    {
        if (!self::enabled() || headers_sent()) return;
        setcookie(self::COOKIE, self::pass(), [
            'expires' => time() + 365 * 86400, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }

    /** Sufixo para links de convite/senha: deixa a pessoa abrir a tela de login. */
    public static function inviteQuery(): string
    {
        return self::enabled() ? '?g=' . self::pass() : '';
    }
}
