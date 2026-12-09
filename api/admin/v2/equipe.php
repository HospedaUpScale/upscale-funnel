<?php

// upScale 2.0 (frente 1): equipe da agência. Só super admin.
// GET  → {team:[...], clients:[...], roles:[...]}
// POST {action:'invite', name, email, role, workspace_ids[]}       cria e manda o convite (link de senha por e-mail)
// POST {action:'set_role', user_id, role}                            super_admin | account_manager | operator
// POST {action:'assign', user_ids[], workspace_ids[], mode}          mode: add | remove | replace
// POST {action:'send_link', user_id}                                 reenvia o link para definir a senha
// Nenhuma resposta traz senha.

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\Access;
use App\Auth\AuthSessionRepository;
use App\Auth\PasswordLinks;
use App\Http\JsonResponse;
use App\Hub\Team;
use App\Security\RateLimiter;

$auth = Access::requireAuth($wsRepo, $config);
Access::require($auth, 'team.manage');

$team = new Team($pdo);
$roles = array_map(fn($r) => ['id' => $r, 'label' => Access::ROLE_LABELS[$r]], Team::ROLES);

if ($request->method() === 'GET') {
    $list = $team->list();
    JsonResponse::send([
        'status' => 'success',
        'me' => (int) ($auth['user_id'] ?? 0),
        'team' => $list,
        'clients' => $team->clients(),
        'roles' => $roles,
    ]);
}

if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed', 405);
}

$input = $request->all();
$action = (string) ($input['action'] ?? '');
$me = (int) ($auth['user_id'] ?? 0);

try {
    switch ($action) {
        case 'invite':
            $userId = $team->create(
                (string) ($input['name'] ?? ''),
                (string) ($input['email'] ?? ''),
                (string) ($input['role'] ?? ''),
                is_array($input['workspace_ids'] ?? null) ? $input['workspace_ids'] : []
            );
            $sent = (new PasswordLinks($pdo))->issue((string) $team->emailOf($userId), true);
            JsonResponse::send([
                'status' => 'success',
                'user_id' => $userId,
                'invite_sent' => $sent,
                'message' => $sent
                    ? 'Convite enviado. A pessoa define a senha pelo link do e-mail.'
                    : 'Pessoa cadastrada, mas o e-mail não saiu. Confira o envio de e-mails e use "Reenviar convite".',
            ], 201);

        case 'set_role':
            $userId = (int) ($input['user_id'] ?? 0);
            if ($userId > 0 && $userId === $me) {
                JsonResponse::error('Você não pode mudar o seu próprio papel.', 400);
            }
            $role = $team->setRole($userId, (string) ($input['role'] ?? ''));
            (new AuthSessionRepository($pdo))->revokeForUser($userId); // entra de novo já com o papel novo
            JsonResponse::send(['status' => 'success', 'role' => $role, 'message' => 'Papel alterado para ' . Access::ROLE_LABELS[$role] . '.']);

        case 'assign':
            $mode = (string) ($input['mode'] ?? 'add');
            $n = $team->assign(
                is_array($input['user_ids'] ?? null) ? $input['user_ids'] : [],
                is_array($input['workspace_ids'] ?? null) ? $input['workspace_ids'] : [],
                $mode
            );
            if ($n === 0) {
                JsonResponse::error('Nenhuma das pessoas escolhidas é Gestor de contas ou Operador (super admin já vê todos os clientes).', 400);
            }
            JsonResponse::send(['status' => 'success', 'changed' => $n, 'message' => $n === 1 ? 'Clientes atualizados.' : "Clientes atualizados para {$n} pessoas."]);

        case 'send_link':
            $userId = (int) ($input['user_id'] ?? 0);
            if ($team->roleOf($userId) === null) {
                JsonResponse::error('Pessoa não encontrada na equipe.', 404);
            }
            $limiter = new RateLimiter();
            $key = 'admin_password_email_' . $userId; // mesmo limite do api/admin/users.php
            if ($limiter->isTooManyAttempts($key, 5, 3600)) {
                JsonResponse::error('Limite de envios atingido. Tente de novo mais tarde.', 429);
            }
            $limiter->hit($key);
            if (!(new PasswordLinks($pdo))->issue((string) $team->emailOf($userId), true)) {
                JsonResponse::error('Não foi possível enviar o e-mail. Confira o envio de e-mails do servidor.', 503);
            }
            JsonResponse::send(['status' => 'success', 'message' => 'Convite reenviado por e-mail.']);

        default:
            JsonResponse::error('Ação desconhecida.', 400);
    }
} catch (\InvalidArgumentException $e) {
    JsonResponse::error($e->getMessage(), 400);
}
