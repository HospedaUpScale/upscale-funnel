<?php

namespace App\Auth;

use PDO;

/**
 * Verificação em duas etapas dos usuários do painel (app autenticador + códigos de recuperação).
 *
 * Fluxo: start() gera o segredo (ainda inativo) → confirm() com um código do app ativa e devolve
 * 8 códigos de recuperação (mostrados uma vez) → no login, check() exige o código do app ou um de
 * recuperação (cada um vale uma vez). disable() pede um código válido.
 *
 * O master do ambiente (ADMIN_USER/ADMIN_PASSWORD, sem usuário no banco) usa ADMIN_TOTP_SECRET.
 */
final class TwoFactor
{
    public function __construct(private PDO $pdo) {}

    public function enabled(int $userId): bool
    {
        $row = $this->row($userId);
        return $row && !empty($row['totp_enabled_at']) && !empty($row['totp_secret']);
    }

    /**
     * Regra do CTO (13/12/2026, pergunta 8): verificação em duas etapas obrigatória para o super_admin e a
     * equipe da agência (Gestor de contas, Operador); opcional para clientes e parceiros.
     * ADMIN_2FA_REQUIRED=0 desliga a obrigatoriedade (só para emergência; deixe ligado).
     */
    public const REQUIRED_ROLES = ['super_admin', 'account_manager', 'operator'];

    public static function required(string $role): bool
    {
        $flag = strtolower(trim((string) (getenv('ADMIN_2FA_REQUIRED') === false ? '1' : getenv('ADMIN_2FA_REQUIRED'))));
        if (in_array($flag, ['0', 'false', 'off', 'nao', 'não'], true)) return false;
        return in_array($role, self::REQUIRED_ROLES, true);
    }

    /**
     * Cadastro durante o login (obrigatório): reaproveita o segredo ainda não confirmado, para quem já leu o QR
     * e recarregou a página não precisar ler de novo. @return array{secret:string,uri:string}
     */
    public function setup(int $userId, string $account): array
    {
        $row = $this->row($userId);
        if ($row && !empty($row['totp_secret']) && empty($row['totp_enabled_at'])) {
            $secret = self::open((string) $row['totp_secret']);
            if ($secret !== '') return ['secret' => $secret, 'uri' => Totp::uri($secret, $account)];
        }
        return $this->start($userId, $account);
    }

    /** @return array{secret:string,uri:string} */
    public function start(int $userId, string $account): array
    {
        if ($this->enabled($userId)) {
            throw new \RuntimeException('A verificação em duas etapas já está ativa.');
        }
        $secret = Totp::newSecret();
        $this->pdo->prepare('UPDATE users SET totp_secret = ?, totp_enabled_at = NULL, totp_last_step = NULL, totp_recovery = NULL WHERE id = ?')
            ->execute([self::seal($secret), $userId]);
        return ['secret' => $secret, 'uri' => Totp::uri($secret, $account)];
    }

    /** Ativa com um código do app. @return string[] códigos de recuperação (só aparecem agora) */
    public function confirm(int $userId, string $code): array
    {
        $row = $this->row($userId);
        if (!$row || empty($row['totp_secret']) || !empty($row['totp_enabled_at'])) {
            throw new \RuntimeException('Comece a ativação de novo.');
        }
        $step = Totp::verify(self::open((string) $row['totp_secret']), $code);
        if ($step === null) {
            throw new \InvalidArgumentException('Código incorreto. Confira o relógio do celular e tente o código atual.');
        }
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
        }
        $hashes = array_map(fn($c) => hash('sha256', self::normalizeRecovery($c)), $codes);
        $this->pdo->prepare('UPDATE users SET totp_enabled_at = ?, totp_last_step = ?, totp_recovery = ? WHERE id = ?')
            ->execute([gmdate('Y-m-d H:i:s'), $step, json_encode($hashes), $userId]);
        return $codes;
    }

    public function disable(int $userId, string $code): void
    {
        if (!$this->enabled($userId)) {
            return;
        }
        if (!$this->check($userId, $code)) {
            throw new \InvalidArgumentException('Código incorreto.');
        }
        $this->pdo->prepare('UPDATE users SET totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = NULL, totp_recovery = NULL WHERE id = ?')
            ->execute([$userId]);
    }

    /** Confere o código do app (uma vez por intervalo) ou um código de recuperação (gasto ao usar). */
    public function check(int $userId, string $code): bool
    {
        $row = $this->row($userId);
        if (!$row || empty($row['totp_enabled_at']) || empty($row['totp_secret'])) {
            return false;
        }
        $last = $row['totp_last_step'] !== null ? (int) $row['totp_last_step'] : null;
        $step = Totp::verify(self::open((string) $row['totp_secret']), $code, $last);
        if ($step !== null) {
            // Condição no UPDATE: duas tentativas simultâneas com o mesmo código não passam as duas.
            $st = $this->pdo->prepare('UPDATE users SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)');
            $st->execute([$step, $userId, $step]);
            return $st->rowCount() === 1;
        }
        $hash = hash('sha256', self::normalizeRecovery($code));
        $left = json_decode((string) ($row['totp_recovery'] ?? '[]'), true) ?: [];
        $i = array_search($hash, $left, true);
        if ($i === false) {
            return false;
        }
        array_splice($left, (int) $i, 1);
        $st = $this->pdo->prepare('UPDATE users SET totp_recovery = ? WHERE id = ? AND totp_recovery = ?');
        $st->execute([json_encode($left), $userId, $row['totp_recovery']]);
        return $st->rowCount() === 1;
    }

    public function recoveryLeft(int $userId): int
    {
        $row = $this->row($userId);
        return count(json_decode((string) ($row['totp_recovery'] ?? '[]'), true) ?: []);
    }

    /** Master do ambiente: ADMIN_TOTP_SECRET (base32) liga a verificação para ele. */
    public static function envMasterSecret(): string
    {
        return strtoupper(trim((string) (getenv('ADMIN_TOTP_SECRET') ?: '')));
    }

    public static function checkEnvMaster(string $code): bool
    {
        $secret = self::envMasterSecret();
        if ($secret === '') {
            return true;
        }
        $step = Totp::verify($secret, $code);
        if ($step === null) {
            return false;
        }
        // Sem coluna para gravar o último intervalo: o limitador guarda (impede reusar o mesmo código).
        $limiter = new \App\Security\RateLimiter();
        $key = 'totp_env_master_step_' . $step;
        if ($limiter->isTooManyAttempts($key, 1, 120)) {
            return false;
        }
        $limiter->hit($key);
        return true;
    }

    private function row(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $st = $this->pdo->prepare('SELECT totp_secret, totp_enabled_at, totp_last_step, totp_recovery FROM users WHERE id = ?');
        $st->execute([$userId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private static function normalizeRecovery(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private static function encKey(): string
    {
        return trim((string) (getenv('TOTP_ENCRYPTION_KEY') ?: ''));
    }

    private static function seal(string $secret): string
    {
        $k = self::encKey();
        if ($k === '') {
            return 'p:' . $secret;
        }
        $iv = random_bytes(12);
        $ct = openssl_encrypt($secret, 'aes-256-gcm', hash('sha256', $k, true), OPENSSL_RAW_DATA, $iv, $tag);
        return 'e:' . base64_encode($iv . $tag . $ct);
    }

    private static function open(string $stored): string
    {
        if (str_starts_with($stored, 'p:')) {
            return substr($stored, 2);
        }
        if (str_starts_with($stored, 'e:')) {
            $raw = base64_decode(substr($stored, 2), true) ?: '';
            $k = self::encKey();
            if ($k === '' || strlen($raw) < 29) {
                return '';
            }
            $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', $k, true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
            return $pt === false ? '' : $pt;
        }
        return $stored;
    }
}
