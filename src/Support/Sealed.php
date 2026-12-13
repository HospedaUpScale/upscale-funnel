<?php

namespace App\Support;

/**
 * Valor guardado cifrado no banco (AES-256-GCM) com uma chave derivada da chave do app.
 * Formato: base64(iv[12] . tag[16] . texto cifrado).
 *
 * $purpose separa as chaves de cada uso (o token de API do kit de implantação não abre a chave
 * do aviso para o Bring e vice-versa). 'onboarding-token' é o uso original e não pode mudar:
 * os tokens já guardados foram cifrados com ele.
 */
final class Sealed
{
    public static function seal(string $plain, string $purpose): string
    {
        $iv = random_bytes(12);
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key($purpose), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $ct);
    }

    /** Texto original, ou null se vazio, corrompido ou cifrado com outra chave/uso. */
    public static function open(string $sealed, string $purpose): ?string
    {
        $b = base64_decode($sealed, true);
        if ($b === false || strlen($b) < 29) return null;
        $p = openssl_decrypt(substr($b, 28), 'aes-256-gcm', self::key($purpose), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16));
        return $p === false ? null : $p;
    }

    private static function key(string $purpose): string
    {
        $E = '\\App\\Support\\Env';
        $k = '';
        foreach (['APP_KEY', 'POSTBACK_SECRET', 'SUPER_ADMIN_TOKEN', 'DB_PASSWORD'] as $n) {
            $k = (string)(class_exists($E) ? $E::get($n, '') : (getenv($n) ?: ''));
            if ($k !== '') break;
        }
        if ($k === '') $k = 'upscale-local';
        return hash('sha256', $purpose . '|' . $k, true);
    }
}
