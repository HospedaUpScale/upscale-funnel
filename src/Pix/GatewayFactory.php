<?php
declare(strict_types=1);

namespace App\Pix;

use App\Support\PixTestMode;
use App\Tenancy\Workspace;
use PDO;

/**
 * Escolhe o gateway do Pix das ofertas de cada cliente.
 *
 * - Pix de teste ligado no cliente → Pix simulado (confirma pelo botão "Simular pagamento aprovado").
 * - gateway_provider = fastsoft com chave → FastSoft.
 * - Sem gateway configurado → Pix simulado (como antes). O painel avisa que não é cobrança real.
 */
final class GatewayFactory
{
    public const PROVIDERS = ['fastsoft' => 'FastSoft Brasil'];

    public static function forWorkspace(PDO $pdo, array $config, Workspace $ws): PixGatewayInterface
    {
        if (PixTestMode::active($pdo, $ws->id)) return new MockPixGateway($config['pix'] ?? []);
        $provider = strtolower((string)$ws->gatewayProvider);
        $creds = is_array($ws->gatewayCredentials ?? null) ? $ws->gatewayCredentials : [];
        if ($provider === FastSoftGateway::PROVIDER && !empty($creds['secret_key'])) {
            return new FastSoftGateway($creds, [
                'expiry_minutes' => (int)($config['pix']['expiry_minutes'] ?? 15),
                'postback_url'   => self::postbackUrl($config, $ws->id, (string)$creds['secret_key']),
            ]);
        }
        return new MockPixGateway($config['pix'] ?? []);
    }

    /** Nome gravado em transactions.gateway. */
    public static function name(PixGatewayInterface $g): string
    {
        return $g instanceof FastSoftGateway ? FastSoftGateway::PROVIDER : 'mock';
    }

    /** Endereço do aviso da FastSoft para este cliente: o "k" prova que o aviso é deste cliente. */
    public static function postbackUrl(array $config, int $workspaceId, string $secretKey): string
    {
        $base = rtrim((string)($config['public_url'] ?? (getenv('APP_URL') ?: 'https://upscalefunnel.site')), '/');
        return $base . '/api/webhook/fastsoft.php?ws=' . $workspaceId . '&k=' . self::postbackKey($workspaceId, $secretKey);
    }

    public static function postbackKey(int $workspaceId, string $secretKey): string
    {
        return substr(hash_hmac('sha256', 'fastsoft-postback|' . $workspaceId, $secretKey), 0, 32);
    }
}
