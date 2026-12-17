<?php

/**
 * upScale 2.0 — Manutenção de dados (somente master).
 *
 * GET                                        → clientes (com prévia do que cada um tem) e usuários do painel
 * POST {action:"reset_data",    workspace_id, confirm:"<nome do cliente>"} → zera o movimento, mantém o cadastro
 * POST {action:"delete_client", workspace_id, confirm:"<nome do cliente>"} → apaga o cliente inteiro
 * POST {action:"remove_users",  confirm:"APAGAR USUARIOS"}                → apaga os logins, menos o seu e o master
 *
 * Apagar cliente pede sempre a segunda aprovação (D-35): outro super admin ou, se só houver um, o código das 2 etapas.
 * A confirmação com o nome exato evita apagar o cliente errado. Nada aqui tem desfazer.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Approvals\SecondApproval;
use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Maintenance\ClientPurge;

header('Cache-Control: no-store');
$auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) JsonResponse::error('Sessão expirada. Entre de novo.', 401);
if (($auth['role'] ?? '') !== 'super_admin') JsonResponse::error('Só o master pode usar a manutenção.', 403);

$purge = new ClientPurge($pdo);
$myId = (int)($auth['user_id'] ?? 0);
$adminEmail = strtolower(trim((string)($config['admin_email'] ?? '')));

$users = function () use ($pdo, $myId, $adminEmail): array {
    $rows = $pdo->query('SELECT id, name, email FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    return array_map(fn($u) => [
        'id' => (int)$u['id'], 'name' => $u['name'], 'email' => $u['email'],
        'keep' => (int)$u['id'] === $myId || ($adminEmail !== '' && strtolower((string)$u['email']) === $adminEmail),
        'me' => (int)$u['id'] === $myId,
    ], $rows);
};

if ($request->method() === 'GET') {
    $clients = [];
    foreach ($pdo->query("SELECT id, name, slug, type, parent_id, custom_domain, status FROM workspaces ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $w) {
        $clients[] = $w + ['data' => $w['type'] === 'super_admin' ? [] : $purge->preview((int)$w['id'])];
    }
    JsonResponse::send(['status' => 'success', 'workspaces' => $clients, 'users' => $users(), 'me' => $myId]);
}

$input = $request->all();
$action = (string)($input['action'] ?? '');
$confirm = trim((string)($input['confirm'] ?? ''));

if ($action === 'remove_users') {
    if ($confirm !== 'APAGAR USUARIOS') JsonResponse::error('Digite APAGAR USUARIOS para confirmar.', 422);
    $keep = array_column(array_filter($users(), fn($u) => $u['keep']), 'id');
    if (!$keep && $myId === 0) {
        // Entrou pelo login do ambiente (sem usuário no banco): o acesso master não depende da tabela.
        $keep = [-1];
    }
    $done = $purge->removeUsersExcept($keep);
    JsonResponse::send(['status' => 'success', 'message' => 'Usuários removidos.', 'removed' => $done, 'users' => $users()]);
}

if (!in_array($action, ['reset_data', 'delete_client'], true)) JsonResponse::error('Ação inválida.', 400);

$wsId = (int)($input['workspace_id'] ?? 0);
$st = $pdo->prepare('SELECT id, name, type FROM workspaces WHERE id = ?');
$st->execute([$wsId]);
$ws = $st->fetch(PDO::FETCH_ASSOC);
if (!$ws) JsonResponse::error('Cliente não encontrado.', 404);
if ($ws['type'] === 'super_admin') JsonResponse::error('O workspace administrativo não pode ser apagado.', 422);
if ($confirm !== (string)$ws['name']) JsonResponse::error('Para confirmar, digite o nome exato do cliente: ' . $ws['name'], 422);

if ($action === 'delete_client') {
    SecondApproval::gate($pdo, $auth, $input, 'delete_client', $wsId, 'Apagar o cliente ' . $ws['name'], null, ['name' => (string)$ws['name']]);
}
$done = $action === 'reset_data' ? $purge->resetData($wsId) : $purge->deleteClient($wsId);
JsonResponse::send([
    'status'  => 'success',
    'message' => $action === 'reset_data' ? 'Dados de ' . $ws['name'] . ' zerados. O cadastro continua.' : $ws['name'] . ' foi apagado.',
    'removed' => $done,
]);
