<?php

// ==============================================================================
// upScale — API v1: Eventos nativos da plataforma de rifa
// ==============================================================================
// Cadastrado no painel da rifa (Webhooks) de cada cliente, com o token de API do cliente
// no campo Authorization (chega como X-AUTH-WEBHOOK) ou em ?token=.
// Eventos usados: order.paid (faturamento), order.expired, order.create. user.create é ignorado.
// Sempre responde rápido; a mesma venda pode chegar mais de uma vez sem duplicar.
// ==============================================================================

require_once __DIR__ . '/../bootstrap.php';

use App\Http\JsonResponse;
use App\Raffle\RaffleEvents;
use App\Security\WebhookAuth;

header('Cache-Control: no-store');

$token = trim((string)($_SERVER['HTTP_X_AUTH_WEBHOOK'] ?? ''));
if ($token === '') $token = WebhookAuth::extractToken();
if (preg_match('/^Bearer\s+(\S+)$/i', $token, $m)) $token = $m[1];

$ws = (new WebhookAuth($wsRepo))->workspaceForToken($token);

if ($request->method() === 'GET') {
    // Sem token: só confirma que o endereço está no ar. Com token: confirma o cliente.
    JsonResponse::send(['status' => 'ok', 'service' => 'upscale-raffle-events', 'events' => RaffleEvents::EVENTS]
        + ($ws ? ['workspace' => $ws->name] : []));
}
if ($request->method() !== 'POST') JsonResponse::error('Use POST.', 405);
if (!$ws) JsonResponse::error('Token de API ausente ou inválido. Envie o token do cliente no Authorization do webhook.', 401);

$raw = (string)file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload)) JsonResponse::error('Corpo inválido: envie JSON.', 400);

$provider = strtolower(preg_replace('/[^a-z0-9_-]/i', '', (string)($_GET['provider'] ?? 'sorteamos'))) ?: 'sorteamos';
try {
    $headerEvent = '';
    foreach (['HTTP_X_WEBHOOK_EVENT', 'HTTP_X_EVENT', 'HTTP_X_EVENT_NAME', 'HTTP_X_EVENT_TYPE', 'HTTP_X_SORTEAMOS_EVENT', 'HTTP_X_HOOK_EVENT', 'HTTP_X_AUTH_WEBHOOK_EVENT'] as $h) {
        if (!empty($_SERVER[$h])) { $headerEvent = (string)$_SERVER[$h]; break; }
    }
    $secret = (string)($config['webhook_secret'] ?? '') !== '' ? (string)$config['webhook_secret'] : (string)($config['postback_secret'] ?? '');
    $r = (new RaffleEvents($pdo, $provider, $secret))->handle($ws->id, $payload, $headerEvent);
    if (($r['status'] ?? '') === 'ignored' && ($r['reason'] ?? '') === 'evento não usado pelo upScale') {
        // Guarda o formato recebido (só nomes de campos e do evento, sem dados do comprador) para ajustar a integração.
        try {
            \App\Errors\Recorder::server($pdo, $ws->id, 'raffle_event_ignored', 'Evento da rifa não reconhecido: "' . mb_substr((string)($r['received_event'] ?? ''), 0, 80) . '"',
                ['received_event' => $r['received_event'] ?? '', 'received_keys' => $r['received_keys'] ?? [], 'header_event' => $headerEvent,
                 'data_keys' => array_slice(array_map('strval', array_keys(RaffleEvents::dataOf($payload))), 0, 40)], 'raffle-events');
        } catch (\Throwable $ignore) {}
    }
} catch (\Throwable $e) {
    try {
        \App\Errors\Recorder::server($pdo, $ws->id, 'raffle_event', 'Falha ao gravar evento da rifa: ' . $e->getMessage(), [], 'raffle-events');
    } catch (\Throwable $ignore) {}
    // 500 faz a rifa reenviar depois.
    JsonResponse::error('Não foi possível gravar agora.', 500);
}
JsonResponse::send($r);
