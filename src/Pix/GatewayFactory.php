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
                // Criação do Pix na requisição do comprador: no máximo 10 s esperando a FastSoft.
                'timeout'        => (int)(getenv('FASTSOFT_CREATE_TIMEOUT') ?: 10),
                'expiry_minutes' => (int)($config['pix']['expiry_minutes'] ?? 15),
                'postback_url'   => self::postbackUrl($config, $ws->id, (string)$creds['secret_key']),
            ]);
        }
        return new MockPixGateway($config['pix'] ?? []);
    }

    /**
     * Consulta rápida para requisições que alguém está esperando (tela do comprador, aviso da FastSoft):
     * 4 s e uma tentativa. Um processo do PHP preso esperando a FastSoft deixa de atender o site inteiro;
     * as rotinas de fundo (conciliação a cada minuto) usam o padrão, mais paciente.
     */
    public static function quickFastSoft(array $creds): FastSoftGateway
    {
        return new FastSoftGateway($creds, ['timeout' => (int)(getenv('FASTSOFT_QUICK_TIMEOUT') ?: 4), 'get_tries' => 1]);
    }

    /**
     * Vaga para consultar a FastSoft a partir da tela do comprador. No máximo FASTSOFT_POLL_SLOTS (padrão 4)
     * consultas ao mesmo tempo neste servidor: com a FastSoft lenta, o resto das telas responde na hora com o
     * que está no banco, em vez de ocupar todos os processos do PHP. Devolve o arquivo travado (solte com
     * releaseSlot) ou null se não há vaga.
     * @return resource|null
     */
    public static function pollSlot()
    {
        $n = max(1, (int)(getenv('FASTSOFT_POLL_SLOTS') ?: 4));
        $start = random_int(0, $n - 1);
        for ($i = 0; $i < $n; $i++) {
            $f = @fopen(sys_get_temp_dir() . '/upscale-fastsoft-slot-' . (($start + $i) % $n), 'c');
            if ($f && flock($f, LOCK_EX | LOCK_NB)) return $f;
            if ($f) fclose($f);
        }
        return null;
    }

    /** @param resource|null $slot */
    public static function releaseSlot($slot): void
    {
        if (is_resource($slot)) { flock($slot, LOCK_UN); fclose($slot); }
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
