<?php

// upScale 2.0 (frente 10): gestão de parceiros. Só quem tem 'partners.manage' (super admin).
// GET                         → {partners:[...], bases, cycles, weekdays}
// GET ?id=N                   → {partner, clients, candidates, payouts, entries, logins, pending_total, totals}
// POST {action:'create', name, pct (obrigatória), base, payout_cycle, payout_weekday, contact_name, contact_email}
// POST {action:'update', partner_id, name?, pct?, base?, payout_cycle?, payout_weekday?, contact_name?, contact_email?, notes?}
// POST {action:'link', partner_id, workspace_id, share_pct?, valid_from?}
// POST {action:'unlink', partner_id, workspace_id}
// POST {action:'exception', partner_id, workspace_id, pct ('' remove), base?}
// POST {action:'build_batch', partner_id}
// POST {action:'pay_batch', payout_id, receipt_url, note?}        comprovante via /api/admin/upload.php
// POST {action:'resolve', payout_id, resolution: repay|confirm|cancel, note?, receipt_url?}
// POST {action:'add_access', partner_id, email, name?}             convite por link de senha (nunca mostra senha)
// POST {action:'send_access_link', partner_id, user_id}
// POST {action:'signup_link', partner_id, renew?}                  link para o parceiro se cadastrar
// POST {action:'signup_accept'|'signup_reject', partner_id, signup_id}
// POST {action:'sync'}                                             reconcilia o extrato com as faturas

require_once __DIR__ . '/../../bootstrap.php';

use App\Approvals\SecondApproval;
use App\Auth\AdminAuth;
use App\Auth\PasswordLinks;
use App\Http\JsonResponse;
use App\Partners\Audit;
use App\Partners\Ledger;
use App\Partners\Partners;
use App\Partners\Payouts;
use App\Partners\Signups;
use App\Repositories\UserRepository;
use App\Security\RateLimiter;

if (class_exists(\App\Auth\Access::class)) {
    $auth = \App\Auth\Access::requireAuth($wsRepo, $config);
} else {
    $auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
    if (!$auth) JsonResponse::error('Não autenticado. Entre novamente.', 401);
}
if (!Partners::canManage($auth)) {
    JsonResponse::error('Seu acesso não permite gerir parceiros.', 403, ['code' => 'forbidden', 'perm' => 'partners.manage']);
}
Audit::setActor($auth);
$userId = !empty($auth['user_id']) ? (int)$auth['user_id'] : null;

$labels = [
    'bases' => array_map(fn($k, $v) => ['id' => $k, 'label' => $v], array_keys(Ledger::BASES), Ledger::BASES),
    'cycles' => array_map(fn($k, $v) => ['id' => $k, 'label' => $v], array_keys(Payouts::CYCLES), Payouts::CYCLES),
    'weekdays' => array_map(fn($k, $v) => ['id' => $k, 'label' => $v], array_keys(Payouts::WEEKDAYS), Payouts::WEEKDAYS),
];

/** Repasse acima do limite pede a segunda aprovação (D-35). Confere comprovante e situação antes de pedir. */
function partner_payout_gate(PDO $pdo, array $auth, array $in): void
{
    $b = Payouts::get($pdo, (int)($in['payout_id'] ?? 0));
    $receipt = trim((string)($in['receipt_url'] ?? ''));
    if (!$b || !in_array($b['status'], ['agendado', 'contestado'], true) || !SecondApproval::overLimit($b['total']) || !Payouts::validReceipt($receipt)) return;
    $partner = Partners::get($pdo, $b['partner_id']);
    SecondApproval::gate($pdo, $auth, $in, 'pay_payout', $b['id'], 'Pagar o lote #' . $b['id'] . ' de ' . ($partner['name'] ?? 'parceiro'), $b['total'],
        ['receipt_url' => $receipt, 'note' => (string)($in['note'] ?? '')]);
}

/** Dá acesso partner_admin ao parceiro sem nunca mostrar ou trocar senha de quem já existe. */
function partner_grant_access(PDO $pdo, int $partnerId, string $email, string $name): array
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new \InvalidArgumentException('Informe um e-mail válido para o acesso.');
    $users = new UserRepository($pdo);
    $existing = $users->findByEmail($email);
    if ($existing) {
        $uid = (int)$existing['id'];
        $st = $pdo->prepare('SELECT 1 FROM workspace_memberships WHERE workspace_id = ? AND user_id = ?');
        $st->execute([$partnerId, $uid]);
        if (!$st->fetchColumn()) {
            $pdo->prepare('INSERT INTO workspace_memberships (workspace_id, user_id, role) VALUES (?, ?, ?)')->execute([$partnerId, $uid, 'partner_admin']);
        }
        Audit::log($pdo, 'access', 'grant', $partnerId, $email, 'deu acesso ao painel do parceiro para ' . $email, [], $partnerId);
        return ['email' => $email, 'created' => false, 'invite_sent' => false,
            'message' => 'Este e-mail já tinha login: ele passa a ver o painel do parceiro com a senha que já usa.'];
    }
    // Usuário novo: senha aleatória que ninguém vê; a pessoa define a dela pelo link do e-mail.
    $r = $users->upsertForWorkspace($partnerId, 'partner_admin', $email, null, $name);
    $sent = (new PasswordLinks($pdo))->issue($email, true);
    Audit::log($pdo, 'access', 'invite', $partnerId, $email, 'convidou ' . $email . ' para o painel do parceiro', ['convite_enviado' => $sent], $partnerId);
    return ['email' => $email, 'created' => true, 'invite_sent' => $sent, 'user_id' => $r['user_id'],
        'message' => $sent ? 'Acesso criado. O convite para definir a senha foi enviado por e-mail.'
            : 'Acesso criado, mas o e-mail de convite não saiu agora. Use "Enviar link de senha" quando o envio de e-mails estiver ativo.'];
}

if ($request->method() === 'GET') {
    $id = (int)($request->get('id') ?? 0);
    if ($id <= 0) {
        Ledger::sync($pdo);
        JsonResponse::send(['status' => 'success', 'partners' => Partners::list($pdo)] + $labels);
    }
    $partner = Partners::get($pdo, $id);
    if (!$partner) JsonResponse::error('Parceiro não encontrado.', 404);
    Ledger::sync($pdo, $id);
    $logins = array_map(fn($u) => ['id' => $u['id'], 'name' => $u['name'], 'email' => $u['email']], (new UserRepository($pdo))->listForWorkspace($id));
    JsonResponse::send([
        'status' => 'success',
        'partner' => $partner,
        'clients' => Partners::clients($pdo, $id, $request->get('month')),
        'candidates' => Partners::candidates($pdo, $id),
        'payouts' => Payouts::list($pdo, $id),
        'entries' => Ledger::entries($pdo, $id, ['limit' => 100]),
        'totals' => Ledger::totals($pdo, $id),
        'pending_total' => Payouts::pendingTotal($pdo, $id),
        'logins' => $logins,
        'signups' => Signups::pending($pdo, $id),
    ] + $labels);
}

if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed', 405);
}

$in = $request->all();
$action = (string)($in['action'] ?? '');
$pid = (int)($in['partner_id'] ?? 0);
$ws = (int)($in['workspace_id'] ?? 0);

try {
    switch ($action) {
        case 'signup_link':
            $t = Signups::token($pdo, $pid, !empty($in['renew']));
            JsonResponse::send(['status' => 'success', 'link' => Signups::link($t), 'login_link' => Signups::loginLink($t)]);
        case 'signup_accept':
            $r = Signups::accept($pdo, $pid, (int)($in['signup_id'] ?? 0), $userId);
            JsonResponse::send(['status' => 'success'] + $r);
        case 'signup_reject':
            Signups::reject($pdo, $pid, (int)($in['signup_id'] ?? 0), $userId);
            JsonResponse::send(['status' => 'success', 'message' => 'Pedido recusado.']);
        case 'create':
            $p = Partners::create($pdo, $in, $userId);
            $access = null;
            if (!empty($in['contact_email'])) {
                try {
                    $access = partner_grant_access($pdo, $p['id'], (string)$in['contact_email'], (string)($in['contact_name'] ?? '') ?: $p['name']);
                } catch (\Throwable $e) {
                    $access = ['message' => 'Parceiro criado, mas o acesso não foi criado: ' . $e->getMessage()];
                }
            }
            JsonResponse::send(['status' => 'success', 'message' => 'Parceiro criado.', 'partner' => $p, 'access' => $access], 201);

        case 'update':
            JsonResponse::send(['status' => 'success', 'message' => 'Parceiro atualizado.', 'partner' => Partners::update($pdo, $pid, $in, $userId)]);

        case 'link':
            JsonResponse::send(['status' => 'success', 'message' => 'Cliente ligado ao parceiro.', 'clients' => Partners::link($pdo, $pid, $ws, $in['share_pct'] ?? 100, $in['valid_from'] ?? null, $userId)]);

        case 'unlink':
            JsonResponse::send(['status' => 'success', 'message' => 'Cliente desligado. O histórico fica guardado.', 'clients' => Partners::unlink($pdo, $pid, $ws)]);

        case 'exception':
            $clients = Partners::setException($pdo, $pid, $ws, $in['pct'] ?? null, $in['base'] ?? null, $userId);
            Ledger::sync($pdo, $pid);
            JsonResponse::send(['status' => 'success', 'message' => trim((string)($in['pct'] ?? '')) === '' ? 'Exceção removida.' : 'Exceção salva. Vale para faturas a partir de hoje.', 'clients' => $clients]);

        case 'build_batch':
            if (!Partners::get($pdo, $pid)) throw new \DomainException('Parceiro não encontrado.');
            Ledger::sync($pdo, $pid);
            JsonResponse::send(['status' => 'success', 'message' => 'Lote montado.', 'payout' => Payouts::build($pdo, $pid, $userId)]);

        case 'pay_batch':
            partner_payout_gate($pdo, $auth, $in);
            $p = Payouts::markPaid($pdo, (int)($in['payout_id'] ?? 0), (string)($in['receipt_url'] ?? ''), $userId, (string)($in['note'] ?? ''));
            JsonResponse::send(['status' => 'success', 'message' => 'Lote marcado como pago. O parceiro já pode confirmar o recebimento.', 'payout' => $p]);

        case 'resolve':
            if (($in['resolution'] ?? '') === 'repay') partner_payout_gate($pdo, $auth, $in);
            $p = Payouts::resolve($pdo, (int)($in['payout_id'] ?? 0), (string)($in['resolution'] ?? ''), (string)($in['note'] ?? ''), (string)($in['receipt_url'] ?? ''), $userId);
            JsonResponse::send(['status' => 'success', 'message' => 'Contestação resolvida.', 'payout' => $p]);

        case 'add_access':
            if (!Partners::get($pdo, $pid)) throw new \DomainException('Parceiro não encontrado.');
            JsonResponse::send(['status' => 'success', 'access' => $a = partner_grant_access($pdo, $pid, (string)($in['email'] ?? ''), (string)($in['name'] ?? '')), 'message' => $a['message']]);

        case 'send_access_link':
            $uid = (int)($in['user_id'] ?? 0);
            $st = $pdo->prepare('SELECT u.email FROM users u JOIN workspace_memberships m ON m.user_id = u.id WHERE u.id = ? AND m.workspace_id = ?');
            $st->execute([$uid, $pid]);
            $email = $st->fetchColumn();
            if (!$email) throw new \DomainException('Esse login não é deste parceiro.');
            $limiter = new RateLimiter();
            $key = 'admin_password_email_' . $uid;
            if ($limiter->isTooManyAttempts($key, 5, 3600)) JsonResponse::error('Limite de envios atingido. Tente mais tarde.', 429);
            $limiter->hit($key);
            if (!(new PasswordLinks($pdo))->issue((string)$email)) JsonResponse::error('Não foi possível enviar o link agora. Verifique o envio de e-mails.', 503);
            Audit::log($pdo, 'access', 'send_link', $pid, (string)$email, 'enviou link de senha para ' . $email, [], $pid);
            JsonResponse::send(['status' => 'success', 'message' => 'Link para definir a senha enviado para ' . $email . '.']);

        case 'sync':
            JsonResponse::send(['status' => 'success', 'message' => 'Extrato conferido com as faturas.', 'changed' => Ledger::sync($pdo)]);

        default:
            JsonResponse::error('Ação inválida.', 400);
    }
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
}
