<?php
declare(strict_types=1);

namespace App\Support;

/**
 * Chave de consulta de um Pix (api/pix-status.php).
 *
 * O número da transação é sequencial: sem esta chave, qualquer pessoa no domínio do cliente via o status
 * e os números reservados de qualquer compra. A chave sai junto com o Pix (api/pix-upsell.php) e só quem
 * gerou o Pix a tem. Também vale o token do card do comprador ligado ao pedido.
 */
final class PixStatusKey
{
    public static function for(int $transactionId): string
    {
        return substr(hash_hmac('sha256', 'pix-status|' . $transactionId, self::secret()), 0, 32);
    }

    public static function valid(int $transactionId, ?string $key): bool
    {
        return is_string($key) && $key !== '' && hash_equals(self::for($transactionId), $key);
    }

    private static function secret(): string
    {
        foreach (['PIX_STATUS_SECRET', 'BUYER_HASH_SECRET', 'WEBHOOK_SECRET', 'POSTBACK_SECRET'] as $k) {
            $v = trim((string)Env::get($k, ''), " \t\n\r\0\x0B\"'");
            if ($v !== '') return $v;
        }
        return 'upscale-pix-status-v1';
    }
}
