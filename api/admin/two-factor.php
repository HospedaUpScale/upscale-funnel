<?php

/**
 * Verificação em duas etapas do próprio usuário (app autenticador: Google Authenticator, Authy, 1Password…).
 *   GET                              → {enabled, recovery_left}
 *   POST {action:"start"}            → segredo + QR para ler no app (ainda inativo)
 *   POST {action:"confirm", code}    → ativa e devolve os 8 códigos de recuperação (mostrados só agora)
 *   POST {action:"disable", code}    → desativa (pede o código do app ou um de recuperação)
 */

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\Access;
use App\Auth\TwoFactor;
use App\Http\JsonResponse;
use App\Repositories\WorkspaceRepository;

$auth = Access::requireAuth(new WorkspaceRepository($pdo), $config);
$userId = (int) ($auth['user_id'] ?? 0);
if ($userId <= 0) {
    JsonResponse::error('A verificação em duas etapas é por usuário: entre com seu e-mail e senha. '
        . 'Para o master do ambiente, configure ADMIN_TOTP_SECRET no servidor.', 400);
}

$tf = new TwoFactor($pdo);

if ($request->method() === 'GET') {
    $on = $tf->enabled($userId);
    JsonResponse::send(['status' => 'success', 'enabled' => $on, 'recovery_left' => $on ? $tf->recoveryLeft($userId) : 0]);
}
if ($request->method() !== 'POST') {
    JsonResponse::error('Method not allowed.', 405);
}

$action = (string) ($request->get('action') ?? '');
$code = trim((string) ($request->get('code') ?? ''));

try {
    if ($action === 'start') {
        $st = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $st->execute([$userId]);
        $email = (string) ($st->fetchColumn() ?: ('usuario-' . $userId));
        $r = $tf->start($userId, $email);
        JsonResponse::send([
            'status' => 'success',
            'secret' => $r['secret'],
            'uri'    => $r['uri'],
            'qr_svg' => \App\Pix\QrCode\SvgQrEncoder::encode($r['uri'], 220),
        ]);
    }
    if ($action === 'confirm') {
        $codes = $tf->confirm($userId, $code);
        JsonResponse::send(['status' => 'success', 'enabled' => true, 'recovery_codes' => $codes]);
    }
    if ($action === 'disable') {
        if (TwoFactor::required((string) ($auth['role'] ?? ''))) {
            JsonResponse::error('Para o seu perfil a verificação em duas etapas é obrigatória e não pode ser desligada. '
                . 'Trocou de celular? Peça a um super admin para refazer o cadastro.', 409);
        }
        $tf->disable($userId, $code);
        JsonResponse::send(['status' => 'success', 'enabled' => false]);
    }
} catch (\InvalidArgumentException $e) {
    JsonResponse::error($e->getMessage(), 422);
} catch (\RuntimeException $e) {
    JsonResponse::error($e->getMessage(), 409);
}

JsonResponse::error('Ação desconhecida.', 400);
