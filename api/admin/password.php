<?php

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\PasswordLinks;
use App\Http\JsonResponse;
use App\Security\ClientIp;
use App\Security\RateLimiter;

if ($request->method() !== 'POST') {
    JsonResponse::error('Use POST.', 405);
}

$input = $request->all();
$links = new PasswordLinks($pdo);
$limiter = new RateLimiter();
$ipKey = 'password_links_' . ClientIp::get();
if ($limiter->isTooManyAttempts($ipKey, 15, 900)) {
    JsonResponse::error('Muitas tentativas. Tente novamente em alguns minutos.', 429);
}
$limiter->hit($ipKey);

if (($input['action'] ?? '') === 'request') {
    $email = strtolower(trim((string) ($input['email'] ?? '')));
    $emailKey = 'password_email_' . hash('sha256', $email);
    if (filter_var($email, FILTER_VALIDATE_EMAIL) && !$limiter->isTooManyAttempts($emailKey, 3, 3600)) {
        $limiter->hit($emailKey);
        // Responde antes de consultar a conta ou transmitir o e-mail no PHP-FPM.
        if (function_exists('fastcgi_finish_request')) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['status' => 'success', 'message' => 'Se o e-mail estiver cadastrado, você receberá um link.']);
            ignore_user_abort(true);
            fastcgi_finish_request();
            $links->issue($email);
            exit;
        }
        $links->issue($email);
    }
    JsonResponse::send(['status' => 'success', 'message' => 'Se o e-mail estiver cadastrado, você receberá um link.']);
}

if (($input['action'] ?? '') !== 'redeem') {
    JsonResponse::error('Ação inválida.', 400);
}
$token = (string) ($input['token'] ?? '');
$password = (string) ($input['password'] ?? '');
if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0") || trim($password) !== $password) {
    JsonResponse::error('Use de 8 a 72 bytes, sem espaços nas extremidades.', 400);
}
if (!preg_match('/\A[a-f0-9]{64}\z/', $token) || !$links->redeem($token, $password)) {
    JsonResponse::error('Link inválido ou expirado. Solicite outro na tela de login.', 400);
}
JsonResponse::send(['status' => 'success', 'message' => 'Senha definida. Você já pode entrar.']);
