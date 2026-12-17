<?php
declare(strict_types=1);

namespace App\Approvals;

use App\Auth\TwoFactor;
use App\Billing\Billing;
use App\Http\JsonResponse;
use App\Maintenance\ClientPurge;
use App\Partners\Audit;
use App\Partners\Payouts;
use App\Security\RateLimiter;
use PDO;

/**
 * Segunda aprovação de operações sem volta (decisão D-35, 17/12/2026):
 *  - apagar cliente: sempre;
 *  - estorno de fatura e repasse a parceiro: acima de LIMIT (R$ 1.000).
 *
 * Quem aprova é outro super admin: o pedido fica em `approvals` e a operação roda quando ele aprova.
 * Enquanto só houver um super admin com as 2 etapas ativas, a segunda confirmação é o código dele.
 * O token fixo (SUPER_ADMIN_TOKEN) não é uma pessoa: não pede nem aprova.
 */
final class SecondApproval
{
    public const LIMIT = 1000.0;
    public const EXPIRES_HOURS = 72;
    public const LABELS = ['delete_client' => 'Apagar cliente', 'refund_invoice' => 'Estornar fatura', 'pay_payout' => 'Pagar repasse'];

    /** Acima de R$ 1.000 (o valor exato do limite ainda passa direto). */
    public static function overLimit(float $amount): bool
    {
        return round($amount, 2) > self::LIMIT;
    }

    /**
     * Chame antes da operação. Volta só se ela pode rodar agora (código das 2 etapas conferido);
     * senão responde e encerra: pedido registrado (202), código necessário (409) ou recusado.
     */
    public static function gate(PDO $pdo, array $auth, array $input, string $action, int $targetId, string $label, ?float $amount, array $payload): void
    {
        if (!array_key_exists('user_id', $auth)) {
            JsonResponse::error('Esta operação pede uma segunda aprovação: entre com o seu usuário (o token fixo não vale aqui).', 403, ['code' => 'approval_needs_person']);
        }
        $userId = (int)$auth['user_id'];
        Audit::setActor($auth);
        if (self::otherApprovers($pdo, $userId)) {
            $id = self::request($pdo, $userId, $action, $targetId, $label, $amount, $payload);
            JsonResponse::send(['status' => 'success', 'code' => 'approval_pending', 'approval_id' => $id,
                'message' => 'Pedido enviado. Outro super admin precisa aprovar em Aprovações.'], 202);
        }
        self::requireCode($pdo, $userId, trim((string)($input['approval_secret'] ?? '')));
        Audit::log($pdo, 'aprovacao', 'code', $targetId, $label, 'confirmou com o código das 2 etapas: ' . $label, ['acao' => $action, 'valor' => $amount]);
    }

    private static function requireCode(PDO $pdo, int $userId, string $code): void
    {
        $tf = new TwoFactor($pdo);
        $ready = $userId > 0 ? $tf->enabled($userId) : TwoFactor::envMasterSecret() !== '';
        if (!$ready) {
            JsonResponse::error('Ative a verificação em duas etapas no seu usuário para confirmar esta operação.', 409, ['code' => 'second_factor_missing']);
        }
        if ($code === '') {
            JsonResponse::error('Confirme com o código das 2 etapas.', 409, ['code' => 'second_factor_required']);
        }
        $limiter = new RateLimiter();
        $key = 'approval_code_' . $userId;
        if ($limiter->isTooManyAttempts($key, 5, 900)) {
            JsonResponse::error('Muitas tentativas. Espere 15 minutos e tente de novo.', 429);
        }
        $ok = $userId > 0 ? $tf->check($userId, $code) : TwoFactor::checkEnvMaster($code);
        if (!$ok) {
            $limiter->hit($key);
            JsonResponse::error('Código incorreto ou já usado. Espere o próximo código do aplicativo.', 409, ['code' => 'second_factor_required', 'wrong' => true]);
        }
        $limiter->clear($key);
    }

    /** Super admins (fora $userId) que conseguem entrar no painel: vínculo ativo e 2 etapas cadastradas. @return int[] */
    public static function otherApprovers(PDO $pdo, int $userId): array
    {
        $st = $pdo->prepare("SELECT DISTINCT u.id FROM users u
            JOIN workspace_memberships m ON m.user_id = u.id AND m.role = 'super_admin'
            JOIN workspaces w ON w.id = m.workspace_id AND w.type = 'super_admin' AND w.status = 'active'
            WHERE u.id <> ? AND u.totp_enabled_at IS NOT NULL");
        $st->execute([$userId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Registra o pedido; repetido para o mesmo alvo atualiza o que já está pendente da mesma pessoa. */
    public static function request(PDO $pdo, int $userId, string $action, int $targetId, string $label, ?float $amount, array $payload): int
    {
        self::expire($pdo);
        $now = gmdate('Y-m-d H:i:s');
        $until = gmdate('Y-m-d H:i:s', time() + self::EXPIRES_HOURS * 3600);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $st = $pdo->prepare("SELECT id, requested_by FROM approvals WHERE action = ? AND target_id = ? AND status = 'pendente' ORDER BY id DESC LIMIT 1");
        $st->execute([$action, $targetId]);
        if ($old = $st->fetch(PDO::FETCH_ASSOC)) {
            if ((int)$old['requested_by'] !== $userId) {
                JsonResponse::error('Já existe um pedido para esta operação. Veja em Aprovações.', 409, ['code' => 'approval_exists', 'approval_id' => (int)$old['id']]);
            }
            $pdo->prepare("UPDATE approvals SET label = ?, amount = ?, payload = ?, expires_at = ? WHERE id = ? AND status = 'pendente'")
                ->execute([mb_substr($label, 0, 255), $amount, $json, $until, (int)$old['id']]);
            return (int)$old['id'];
        }
        $pdo->prepare('INSERT INTO approvals (action, target_id, label, amount, payload, requested_by, requested_name, created_at, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$action, $targetId, mb_substr($label, 0, 255), $amount, $json, $userId, self::userName($pdo, $userId), $now, $until]);
        $id = (int)$pdo->lastInsertId();
        Audit::log($pdo, 'aprovacao', 'request', $id, $label, 'pediu aprovação: ' . $label, ['acao' => $action, 'valor' => $amount]);
        return $id;
    }

    /** Aprova e executa. Só outra pessoa aprova; o pedido roda uma vez só. */
    public static function approve(PDO $pdo, array $auth, int $id): array
    {
        $row = self::pending($pdo, $id);
        $userId = (int)($auth['user_id'] ?? 0);
        if ($userId <= 0) throw new \DomainException('Entre com o seu usuário para aprovar.');
        if ($userId === (int)$row['requested_by']) throw new \DomainException('Quem pediu não pode aprovar. Outro super admin precisa aprovar.');
        $name = self::userName($pdo, $userId);
        // Condição no UPDATE: dois cliques ao mesmo tempo não executam duas vezes.
        $st = $pdo->prepare("UPDATE approvals SET status = 'executando', decided_by = ?, decided_name = ?, decided_at = ? WHERE id = ? AND status = 'pendente'");
        $st->execute([$userId, $name, gmdate('Y-m-d H:i:s'), $id]);
        if ($st->rowCount() !== 1) throw new \DomainException('Este pedido já foi decidido.');
        Audit::setActor($auth);
        try {
            $message = self::execute($pdo, $row);
        } catch (\Throwable $e) {
            $msg = $e instanceof \DomainException || $e instanceof \InvalidArgumentException ? $e->getMessage() : 'Erro ao executar.';
            $pdo->prepare("UPDATE approvals SET status = 'falhou', note = ? WHERE id = ?")->execute([mb_substr($msg, 0, 255), $id]);
            throw $e;
        }
        $pdo->prepare("UPDATE approvals SET status = 'aprovado' WHERE id = ?")->execute([$id]);
        Audit::log($pdo, 'aprovacao', 'approve', $id, $row['label'], 'aprovou: ' . $row['label'] . ' (pedido de ' . $row['requested_name'] . ')', ['acao' => $row['action'], 'valor' => $row['amount']]);
        return ['message' => $message];
    }

    /** Recusa (outro super admin) ou desiste (quem pediu). */
    public static function reject(PDO $pdo, array $auth, int $id, string $note = ''): void
    {
        $row = self::pending($pdo, $id);
        $userId = (int)($auth['user_id'] ?? 0);
        $own = array_key_exists('user_id', $auth) && $userId === (int)$row['requested_by'];
        if (!$own && $userId <= 0) throw new \DomainException('Entre com o seu usuário para recusar.');
        $st = $pdo->prepare("UPDATE approvals SET status = ?, decided_by = ?, decided_name = ?, decided_at = ?, note = ? WHERE id = ? AND status = 'pendente'");
        $st->execute([$own ? 'cancelado' : 'recusado', $userId, self::userName($pdo, $userId), gmdate('Y-m-d H:i:s'), mb_substr(trim(strip_tags($note)), 0, 255), $id]);
        if ($st->rowCount() !== 1) throw new \DomainException('Este pedido já foi decidido.');
        Audit::setActor($auth);
        Audit::log($pdo, 'aprovacao', 'reject', $id, $row['label'], ($own ? 'desistiu do pedido: ' : 'recusou: ') . $row['label'], []);
    }

    /** Pedidos pendentes e os últimos decididos, para a tela. */
    public static function list(PDO $pdo, int $me): array
    {
        self::expire($pdo);
        $rows = $pdo->query("SELECT * FROM approvals ORDER BY CASE WHEN status = 'pendente' THEN 0 ELSE 1 END, id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) use ($me) {
            $mine = (int)$r['requested_by'] === $me;
            return [
                'id' => (int)$r['id'], 'action_label' => self::LABELS[$r['action']] ?? $r['action'], 'label' => $r['label'],
                'amount' => $r['amount'] !== null ? (float)$r['amount'] : null, 'status' => $r['status'], 'mine' => $mine,
                'can_approve' => $r['status'] === 'pendente' && !$mine && $me > 0,
                'requested_name' => $r['requested_name'], 'decided_name' => $r['decided_name'], 'note' => $r['note'],
                'created_at' => gmdate('c', strtotime($r['created_at'] . ' UTC')), 'expires_at' => gmdate('c', strtotime($r['expires_at'] . ' UTC')),
                'decided_at' => $r['decided_at'] ? gmdate('c', strtotime($r['decided_at'] . ' UTC')) : null,
            ];
        }, $rows);
    }

    public static function countPending(PDO $pdo): int
    {
        try {
            $st = $pdo->prepare("SELECT COUNT(*) FROM approvals WHERE status = 'pendente' AND expires_at > ?");
            $st->execute([gmdate('Y-m-d H:i:s')]);
            return (int)$st->fetchColumn();
        } catch (\PDOException $e) {
            return 0;
        }
    }

    private static function expire(PDO $pdo): void
    {
        $pdo->prepare("UPDATE approvals SET status = 'vencido' WHERE status = 'pendente' AND expires_at <= ?")->execute([gmdate('Y-m-d H:i:s')]);
    }

    private static function pending(PDO $pdo, int $id): array
    {
        self::expire($pdo);
        $st = $pdo->prepare('SELECT * FROM approvals WHERE id = ?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) throw new \DomainException('Pedido não encontrado.');
        if ($r['status'] !== 'pendente') throw new \DomainException('Este pedido já foi decidido ou venceu.');
        return $r;
    }

    private static function userName(PDO $pdo, int $userId): string
    {
        if ($userId <= 0) return 'Master (conta principal)';
        $st = $pdo->prepare('SELECT name FROM users WHERE id = ?');
        $st->execute([$userId]);
        return (string)($st->fetchColumn() ?: 'Usuário #' . $userId);
    }

    /** Roda o que foi pedido, conferindo de novo o alvo e o valor (podem ter mudado desde o pedido). */
    private static function execute(PDO $pdo, array $row): string
    {
        $p = json_decode((string)$row['payload'], true) ?: [];
        $target = (int)$row['target_id'];
        $requester = (int)$row['requested_by'];
        $actor = ['id' => $requester ?: null, 'name' => $row['requested_name'], 'role' => 'super_admin'];
        $sameAmount = fn(float $v) => abs($v - (float)$row['amount']) < 0.005;
        switch ($row['action']) {
            case 'delete_client':
                $st = $pdo->prepare("SELECT name FROM workspaces WHERE id = ? AND type <> 'super_admin'");
                $st->execute([$target]);
                $name = $st->fetchColumn();
                if ($name === false || (string)$name !== (string)($p['name'] ?? '')) throw new \DomainException('O cliente mudou ou não existe mais. Faça o pedido de novo.');
                (new ClientPurge($pdo))->deleteClient($target);
                return $name . ' foi apagado.';
            case 'refund_invoice':
                $inv = Billing::invoice($pdo, $target);
                if (!$inv || $inv['status'] !== 'paid' || !$sameAmount((float)$inv['amount'])) throw new \DomainException('A fatura mudou desde o pedido. Confira e peça de novo.');
                if (($p['status'] ?? '') === 'open') Billing::setStatus($pdo, $target, 'open', $actor);
                else Billing::cancel($pdo, $target, (string)($p['reason'] ?? 'Estorno aprovado'), $actor);
                return 'Fatura #' . $target . (($p['status'] ?? '') === 'open' ? ' reaberta.' : ' estornada.');
            case 'pay_payout':
                $b = Payouts::get($pdo, $target);
                if (!$b || !$sameAmount((float)$b['total'])) throw new \DomainException('O lote mudou desde o pedido. Confira e peça de novo.');
                Payouts::markPaid($pdo, $target, (string)($p['receipt_url'] ?? ''), $requester ?: null, (string)($p['note'] ?? ''));
                return 'Lote #' . $target . ' marcado como pago.';
        }
        throw new \DomainException('Operação desconhecida.');
    }
}
