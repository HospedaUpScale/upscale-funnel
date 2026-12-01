<?php

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;
use App\Support\SalePush;

$auth = (new AdminAuth($wsRepo, $config['super_admin_token'] ?? ''))->authenticate(AdminAuth::extractBearerToken());
if (!$auth) {
    JsonResponse::error('Entre no Hub para configurar notificações.', 401);
}
$userId = (int) ($auth['user_id'] ?? 0);
if (!$userId) {
    JsonResponse::error('Entre com uma conta individual para receber notificações.', 403);
}

$method = $request->method();
if ($method === 'GET') {
    JsonResponse::send(['status' => 'success', 'public_key' => SalePush::publicKey()]);
}
if ($method !== 'POST' && $method !== 'DELETE') {
    JsonResponse::error('Método inválido.', 405);
}

$data = $request->all();
$endpoint = $data['endpoint'] ?? '';
if (!is_string($endpoint) || !SalePush::allowedEndpoint($endpoint)) {
    JsonResponse::error('Serviço de notificações do navegador não reconhecido.', 400);
}
$hash = hash('sha256', $endpoint);
if ($method === 'DELETE') {
    $pdo->prepare('DELETE FROM sale_push_subscriptions WHERE endpoint_hash = ? AND user_id = ?')->execute([$hash, $userId]);
    JsonResponse::send(['status' => 'success']);
}
if (!SalePush::publicKey()) {
    JsonResponse::error('O servidor ainda não configurou o envio de notificações.', 503);
}
if (($data['action'] ?? '') === 'test') {
    $stmt = $pdo->prepare('SELECT subscription FROM sale_push_subscriptions WHERE endpoint_hash = ? AND user_id = ?');
    $stmt->execute([$hash, $userId]);
    $stored = $stmt->fetchColumn();
    if (!$stored) JsonResponse::error('Ative as notificações neste dispositivo primeiro.', 404);
    $limiter = new \App\Security\RateLimiter();
    $key = 'push_test_' . $userId;
    if ($limiter->isTooManyAttempts($key, 5, 60)) JsonResponse::error('Aguarde um minuto antes de testar novamente.', 429);
    $limiter->hit($key);
    try {
        $accepted = SalePush::testDevice(json_decode($stored, true, 512, JSON_THROW_ON_ERROR));
    } catch (Throwable $e) {
        $accepted = false;
    }
    if (!$accepted) JsonResponse::error('Falha no envio. Confira a permissão de notificações e reative este dispositivo.', 503);
    JsonResponse::send(['status' => 'success', 'message' => 'Teste enviado para este dispositivo.']);
}
$public = $data['keys']['p256dh'] ?? '';
$secret = $data['keys']['auth'] ?? '';
if (!is_string($public) || !is_string($secret) ||
    !preg_match('/\A[A-Za-z0-9_-]{87}\z/', $public) || !preg_match('/\A[A-Za-z0-9_-]{22}\z/', $secret)) {
    JsonResponse::error('Inscrição de notificações inválida.', 400);
}
$sql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
    ? 'INSERT INTO sale_push_subscriptions (endpoint_hash, user_id, subscription) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), subscription = VALUES(subscription)'
    : 'INSERT INTO sale_push_subscriptions (endpoint_hash, user_id, subscription) VALUES (?, ?, ?) ON CONFLICT(endpoint_hash) DO UPDATE SET user_id = excluded.user_id, subscription = excluded.subscription';
$pdo->prepare($sql)->execute([$hash, $userId, json_encode([
    'endpoint' => $endpoint, 'publicKey' => $public, 'authToken' => $secret, 'contentEncoding' => 'aes128gcm',
], JSON_THROW_ON_ERROR)]);
JsonResponse::send(['status' => 'success']);
