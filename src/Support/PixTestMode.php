<?php

namespace App\Support;

use PDO;

/**
 * Pix de teste por workspace: enquanto ligado, a janela do Pix da oferta mostra o botão
 * "Simular pagamento aprovado", que liquida o Pix pelo mesmo caminho de um pagamento real
 * (cotas, eventos e aviso upsell.quotas_paid para a rifa). Desliga sozinho depois de HOURS horas.
 * Opcional: confirmação automática alguns segundos depois de gerar o Pix (AUTO_OPTIONS), para testar
 * o fluxo inteiro sem clicar em nada.
 */
class PixTestMode
{
    public const HOURS = 24;
    /** Segundos aceitos para a confirmação automática (0 = só pelo botão). */
    public const AUTO_OPTIONS = [0, 5, 15, 30];

    /** Horário em que o modo de teste desliga, ou null se estiver desligado. */
    public static function until(PDO $pdo, int $workspaceId): ?string
    {
        try {
            $st = $pdo->prepare('SELECT pix_test_until FROM workspaces WHERE id = ?');
            $st->execute([$workspaceId]);
            $until = $st->fetchColumn();
        } catch (\PDOException $e) {
            return null; // banco ainda sem a migração 0032
        }
        if (!$until || strtotime((string)$until) <= time()) {
            return null;
        }
        return (string)$until;
    }

    /** O mesmo horário com fuso (ISO 8601), para o painel mostrar na hora local de quem vê. */
    public static function untilIso(PDO $pdo, int $workspaceId): ?string
    {
        $until = self::until($pdo, $workspaceId);
        return $until === null ? null : date('c', strtotime($until));
    }

    public static function active(PDO $pdo, int $workspaceId): bool
    {
        return self::until($pdo, $workspaceId) !== null;
    }

    /** Liga por HOURS horas e devolve o horário em que desliga. */
    public static function enable(PDO $pdo, int $workspaceId): string
    {
        $until = date('Y-m-d H:i:s', time() + self::HOURS * 3600);
        $pdo->prepare('UPDATE workspaces SET pix_test_until = ? WHERE id = ?')->execute([$until, $workspaceId]);
        return $until;
    }

    public static function disable(PDO $pdo, int $workspaceId): void
    {
        $pdo->prepare('UPDATE workspaces SET pix_test_until = NULL WHERE id = ?')->execute([$workspaceId]);
    }

    /** Segundos até confirmar sozinho (0 = desligado ou só pelo botão). Só vale com o modo de teste ligado. */
    public static function autoSeconds(PDO $pdo, int $workspaceId): int
    {
        if (!self::active($pdo, $workspaceId)) {
            return 0;
        }
        try {
            $st = $pdo->prepare('SELECT pix_test_auto_seconds FROM workspaces WHERE id = ?');
            $st->execute([$workspaceId]);
            $s = (int)$st->fetchColumn();
        } catch (\PDOException $e) {
            return 0; // banco ainda sem a migração 0042
        }
        return in_array($s, self::AUTO_OPTIONS, true) ? $s : 0;
    }

    public static function setAuto(PDO $pdo, int $workspaceId, int $seconds): int
    {
        $seconds = in_array($seconds, self::AUTO_OPTIONS, true) ? $seconds : 0;
        $pdo->prepare('UPDATE workspaces SET pix_test_auto_seconds = ? WHERE id = ?')->execute([$seconds ?: null, $workspaceId]);
        return $seconds;
    }

    /** Pix gerado pelo gateway de demonstração (sem cobrança real que o gateway confirme sozinho). */
    public static function isTestTransaction(array $transaction): bool
    {
        $gateway = strtolower((string)($transaction['gateway'] ?? ''));
        return in_array($gateway, ['', 'mock', 'sandbox', 'teste'], true)
            || stripos((string)($transaction['pix_copy_paste'] ?? ''), 'UPSCALE SANDBOX') !== false;
    }
}
