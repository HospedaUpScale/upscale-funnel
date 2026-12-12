<?php

/**
 * Sessões do próprio usuário no painel.
 *   GET                        → quantas sessões abertas ele tem (aparelhos/navegadores logados).
 *   POST {action:"revoke_all"} → encerra todas (inclusive a atual): use se perder um aparelho ou suspeitar de acesso.
 *   POST {action:"adopt"}      → passa a sessão enviada no cabeçalho (painel antigo, guardada no navegador)
 *                                para o cookie HttpOnly; o painel então apaga a cópia legível por JavaScript.
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\Access;
use App\Auth\AdminCookie;
use App\Auth\AuthSessionRepository;
use App\Http\JsonResponse;
use App\Repositories\WorkspaceRepository;

$auth = Access::requireAuth(new WorkspaceRepository($pdo), $config);
if (!array_key_exists('user_id', $auth)) {
    // Token fixo de workspace ou o token master do ambiente: não é sessão de login.
    JsonResponse::error('Este acesso não usa sessão de login.', 400);
}
$userId = (int) $auth['user_id'];
$sessions = new AuthSessionRepository($pdo);

if ($request->method() === 'GET') {
    JsonResponse::send(['status' => 'success', 'active' => $sessions->countForUser($userId)]);
}

if ($request->method() === 'POST' && ($request->get('action') ?? '') === 'adopt') {
    $raw = (string) \App\Auth\AdminAuth::extractBearerToken();
    $row = $raw !== '' ? $sessions->find($raw) : null;
    if (!$row || (int) $row['user_id'] !== $userId) {
        JsonResponse::error('Só sessões de login podem ir para o cookie.', 400);
    }
    AdminCookie::set($raw, (string) $row['expires_at']);
    JsonResponse::send(['status' => 'success']);
}

if ($request->method() !== 'POST' || ($request->get('action') ?? '') !== 'revoke_all') {
    JsonResponse::error('Use POST com action=revoke_all.', 400);
}

$ended = $sessions->countForUser($userId);
$sessions->revokeForUser($userId);
AdminCookie::clear();

JsonResponse::send(['status' => 'success', 'ended' => $ended]);
