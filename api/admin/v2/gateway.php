<?php

/**
 * upScale 2.0 — Gateway de Pix do cliente (cobrança das ofertas).
 *
 * GET  ?workspace_id=   → { provider, connected, key_hint, amount_unit, postback_url, providers }
 * POST {workspace_id, action:"connect", provider:"fastsoft", secret_key, amount_unit?}
 *        → confere a chave na FastSoft (lista transações, não cria nada) e salva.
 * POST {workspace_id, action:"disconnect"} → volta para o Pix simulado.
 *
 * A chave secreta nunca volta inteira para o navegador (só os 4 últimos caracteres).
 * Outras credenciais já guardadas no cliente (ex.: webhook_secret da fatura) são preservadas.
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Pix\FastSoftGateway;
use App\Pix\GatewayException;
use App\Pix\GatewayFactory;

header('Cache-Control: no-store');
$token = AdminAuth::extractBearerToken();
$adminAuth = new AdminAuth($wsRepo, $config['super_admin_token'] ?? '');
$auth = $adminAuth->authenticate($token);
if (!$auth) JsonResponse::error('Sessão expirada. Entre de novo.', 401);

$input = $request->all();
$targetWsId = (int)($request->get('workspace_id') ?? ($input['workspace_id'] ?? ($auth['workspace']->id ?? 0)));
if ($targetWsId <= 0) JsonResponse::error('Cliente não informado.', 400);

if ($auth['role'] !== 'super_admin' && $auth['workspace']->id !== $targetWsId) {
    $allowedIds = array_map(fn($w) => $w->id, $wsRepo->findDescendants($auth['workspace']->id));
    if (!in_array($targetWsId, $allowedIds, true)) JsonResponse::error('Você não tem acesso a este cliente.', 403);
}
if (class_exists('App\\Auth\\Access') && method_exists('App\\Auth\\Access', 'can')) {
    $allowed = true;
    try { $allowed = (bool)\App\Auth\Access::can($auth, 'gateway.edit', $targetWsId); }
    catch (\ArgumentCountError | \TypeError $e) { $allowed = true; }
    if (!$allowed) JsonResponse::error('Seu usuário não pode mexer no gateway deste cliente.', 403);
}

$ws = $wsRepo->findById($targetWsId);
if (!$ws) JsonResponse::error('Cliente não encontrado.', 404);
$creds = is_array($ws->gatewayCredentials) ? $ws->gatewayCredentials : [];

$state = function () use (&$ws, &$creds, $config, $pdo): array {
    $provider = strtolower((string)$ws->gatewayProvider);
    $key = (string)($creds['secret_key'] ?? '');
    $connected = $provider === FastSoftGateway::PROVIDER && $key !== '';
    return [
        'provider'     => $connected ? $provider : 'mock',
        'provider_name'=> $connected ? GatewayFactory::PROVIDERS[$provider] : 'Pix simulado (sem cobrança real)',
        'connected'    => $connected,
        'key_hint'     => $connected ? '…' . substr($key, -4) : null,
        'amount_unit'  => $creds['amount_unit'] ?? 'cents',
        'postback_url' => $connected ? GatewayFactory::postbackUrl($config, $ws->id, $key) : null,
        'pix_test_on'  => \App\Support\PixTestMode::active($pdo, $ws->id),
        'providers'    => GatewayFactory::PROVIDERS,
    ];
};

if ($request->method() === 'GET') JsonResponse::send(['status' => 'success', 'gateway' => $state()]);

$save = function (string $provider, array $newCreds) use ($pdo, $targetWsId, $wsRepo, &$ws, &$creds): void {
    $st = $pdo->prepare('UPDATE workspaces SET gateway_provider = ?, gateway_credentials = ? WHERE id = ?');
    $st->execute([$provider, $newCreds ? json_encode($newCreds, JSON_UNESCAPED_SLASHES) : null, $targetWsId]);
    $ws = $wsRepo->findById($targetWsId);
    $creds = is_array($ws->gatewayCredentials) ? $ws->gatewayCredentials : [];
};

$action = (string)($input['action'] ?? 'connect');

if ($action === 'disconnect') {
    unset($creds['secret_key'], $creds['amount_unit'], $creds['base_url']);
    $save('mock', $creds);
    JsonResponse::send(['status' => 'success', 'gateway' => $state()]);
}

if ($action !== 'connect') JsonResponse::error('Ação inválida.', 400);

$provider = strtolower((string)($input['provider'] ?? FastSoftGateway::PROVIDER));
if (!isset(GatewayFactory::PROVIDERS[$provider])) JsonResponse::error('Gateway não suportado.', 400);

$secret = trim((string)($input['secret_key'] ?? ''));
if ($secret === '' && $provider === strtolower((string)$ws->gatewayProvider)) $secret = (string)($creds['secret_key'] ?? '');
if ($secret === '' || strlen($secret) < 10 || preg_match('/\s/', $secret)) {
    JsonResponse::error('Cole a chave secreta da FastSoft (Configurações → Chave de API).', 422);
}
$unit = in_array($input['amount_unit'] ?? 'cents', ['cents', 'reais'], true) ? $input['amount_unit'] ?? 'cents' : 'cents';

try {
    $ok = (new FastSoftGateway(['secret_key' => $secret, 'amount_unit' => $unit]))->ping();
} catch (GatewayException $e) {
    JsonResponse::error('A FastSoft não respondeu agora. Tente de novo em instantes.', 502);
}
if (!$ok) JsonResponse::error('A FastSoft recusou essa chave. Confira se copiou a chave secreta inteira.', 422);

$creds['secret_key'] = $secret;
$creds['amount_unit'] = $unit;
$save($provider, $creds);
JsonResponse::send(['status' => 'success', 'gateway' => $state()]);
