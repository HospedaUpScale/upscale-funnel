<?php

// Cadastro do parceiro pelo link (público). Ver App\Partners\Signups.
// GET  ?t=TOKEN                          → {partner}
// POST {t, name, email, phone, password} → pedido fica aguardando a upScale aceitar em Parceiros

require_once __DIR__ . '/../bootstrap.php';

use App\Http\JsonResponse;
use App\Partners\Signups;
use App\Security\RateLimiter;

header('Cache-Control: no-store');

if ($request->method() === 'GET') {
    $p = Signups::partnerForToken($pdo, (string)($request->get('t') ?? ''));
    if (!$p) JsonResponse::error('Este link de cadastro não vale mais. Peça um link novo para a upScale.', 404);
    \App\Security\LoginGate::grant(); // libera a tela de login neste navegador
    JsonResponse::send(['status' => 'success', 'partner' => ['name' => $p['name']]]);
}
if ($request->method() !== 'POST') JsonResponse::error('Method not allowed', 405);

$limiter = new RateLimiter();
$key = 'partner_signup:' . ($_SERVER['REMOTE_ADDR'] ?? '-');
if ($limiter->isTooManyAttempts($key, 8, 3600)) JsonResponse::error('Muitas tentativas. Tente de novo mais tarde.', 429);
$limiter->hit($key);

$in = $request->all();
try {
    $r = Signups::submit($pdo, (string)($in['t'] ?? ''), $in);
} catch (\InvalidArgumentException | \DomainException $e) {
    JsonResponse::error($e->getMessage(), 422);
}
JsonResponse::send(['status' => 'success', 'message' => 'Cadastro enviado. Assim que a upScale aprovar, você entra com este e-mail e a senha que escolheu.']);
