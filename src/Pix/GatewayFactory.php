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
 * - Sem gateway configurado → a venda é recusada antes (checkoutReady); o simulado aqui é só reserva.
 */
final class GatewayFactory
{
    public const PROVIDERS = ['fastsoft' => 'FastSoft Brasil'];
    /** Credenciais obrigatórias de cada gateway. Nova integração: entra aqui e em forWorkspace. */
    public const REQUIRED_CREDENTIALS = ['fastsoft' => ['secret_key']];

    public const CHECKOUT_MISSING = 'Configure o checkout (gateway de pagamento) deste cliente antes de publicar ou vender a oferta. Para testar a página antes, ligue o Pix de teste.';

    /** Gateway real escolhido e com as credenciais obrigatórias preenchidas. */
    public static function configured(?string $provider, ?array $creds): bool
    {
        $provider = strtolower(trim((string)$provider));
        $required = self::REQUIRED_CREDENTIALS[$provider] ?? null;
        if ($required === null) return false;
        foreach ($required as $k) {
            if (trim((string)($creds[$k] ?? '')) === '') return false;
        }
        return true;
    }

    /**
     * Regra do Lucas (14/12/2026): não existe oferta no ar sem checkout. Vale para qualquer gateway:
     * pronto = gateway real configurado, ou Pix de teste ligado (para testar a página).
     * Oferta com checkout externo (link de outro checkout) não usa o Pix do upScale.
     */
    public static function checkoutReady(PDO $pdo, int $workspaceId, ?string $checkoutMode = 'pix_native'): bool
    {
        if ($checkoutMode === 'external_redirect') return true;
        try {
            $st = $pdo->prepare('SELECT gateway_provider, gateway_credentials FROM workspaces WHERE id = ?');
            $st->execute([$workspaceId]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
        } catch (\PDOException $e) {
            return false;
        }
        if (!$row) return false;
        $creds = is_string($row['gateway_credentials'] ?? null) ? json_decode($row['gateway_credentials'], true) : ($row['gateway_credentials'] ?? null);
        return self::configured($row['gateway_provider'] ?? null, is_array($creds) ? $creds : [])
            || PixTestMode::active($pdo, $workspaceId);
    }

    /** @throws \InvalidArgumentException (código 409) com a mensagem para o usuário */
    public static function assertCheckout(PDO $pdo, int $workspaceId, ?string $checkoutMode = 'pix_native'): void
    {
        if (!self::checkoutReady($pdo, $workspaceId, $checkoutMode)) {
            throw new \InvalidArgumentException(self::CHECKOUT_MISSING, 409);
        }
    }

    public static function forWorkspace(PDO $pdo, array $config, Workspace $ws): PixGatewayInterface
    {
        if (PixTestMode::active($pdo, $ws->id)) return new MockPixGateway($config['pix'] ?? []);
        $provider = strtolower((string)$ws->gatewayProvider);
        $creds = is_array($ws->gatewayCredentials ?? null) ? $ws->gatewayCredentials : [];
        if ($provider === FastSoftGateway::PROVIDER && self::configured($provider, $creds)) {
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

    /**
     * É a vez de consultar a FastSoft por este Pix? No máximo uma vez a cada $seconds, valendo para todos os
     * containers (marca no banco, App\Support\SharedState); sem banco, marca em arquivo local como antes.
     */
    public static function pollDue(int $txId, int $seconds = 15): bool
    {
        if (\App\Support\SharedState::available()) {
            try {
                return \App\Support\SharedState::claim('fs-poll:' . $txId, $seconds);
            } catch (\PDOException $e) {
                // cai no arquivo
            }
        }
        $mark = sys_get_temp_dir() . '/upscale-fastsoft-poll-' . $txId;
        $last = is_file($mark) ? (int)@filemtime($mark) : 0;
        if (time() - $last < $seconds) return false;
        @touch($mark);
        return true;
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
