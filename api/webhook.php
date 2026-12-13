<?php

// ==============================================================================
// Confirmador genérico de pagamentos: DESATIVADO (decisão do CTO, 13/12/2026).
// ==============================================================================
// Era um receptor "universal" de avisos de pagamento (Mercado Pago, Asaas, Efí...), mas nenhum desses
// gateways foi integrado e, depois das correções, ele só confirmava Pix de teste. Pix real é confirmado
// pelo próprio gateway (FastSoft: /api/webhook/fastsoft.php) e Pix de teste tem o botão de simular.
// Um gateway novo ganha integração própria, como a FastSoft.
//
// Responde 410 (endereço desativado) e registra na Central de erros quem ainda chama (com o workspace,
// quando o token é válido), para alguém avisar o responsável. Não confunda com /api/v1/webhook.php
// (vendas da rifa), que continua funcionando.
// ==============================================================================

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../src/autoload.php';
$config = require __DIR__ . '/../config/config.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $pdo = \App\Database\Connection::make();
        $token = \App\Security\WebhookAuth::extractToken();
        $ws = $token !== ''
            ? (new \App\Security\WebhookAuth(new \App\Repositories\WorkspaceRepository($pdo), (string) ($config['webhook_secret'] ?? '')))->workspaceForToken($token)
            : null;
        // Uma entrada por origem (IP + navegador): o mesmo sistema chamando várias vezes não lota a Central.
        \App\Errors\Recorder::server($pdo, $ws?->id, 'webhook_refused',
            'Chamada ao confirmador genérico desativado (/api/webhook.php): o pagamento NÃO foi confirmado por aqui',
            ['http_status' => 410, 'token_valido' => $ws !== null, 'user_agent' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120)]);
    } catch (\Throwable $e) {
        // Registro é best-effort: a resposta é a mesma.
    }
}

http_response_code(410);
echo json_encode([
    'status'  => 'error',
    'message' => 'Este endereço foi desativado. Pix real é confirmado pelo próprio gateway; vendas da rifa vão para /api/v1/webhook.php.',
], JSON_UNESCAPED_UNICODE);
