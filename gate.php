<?php

// Entrada escondida do painel (ver App\Security\LoginGate). O nginx manda para cá:
//   /admin/<código>           → libera este navegador e abre o login
//   /entrar/<link do parceiro> → idem, para o parceiro
//   /hub/v2/login.html        → só abre para quem já foi liberado (ou com ?g= de convite)

require_once __DIR__ . '/src/autoload.php';

use App\Security\LoginGate;

$path = rawurldecode((string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$query = (string)(parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY) ?? '');
parse_str($query, $q);
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');

$notFound = function (): void {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo "<html>\r\n<head><title>404 Not Found</title></head>\r\n<body>\r\n<center><h1>404 Not Found</h1></center>\r\n<hr><center>nginx</center>\r\n</body>\r\n</html>\r\n";
    exit;
};
$toLogin = function () use ($q): void {
    $next = isset($q['next']) && is_string($q['next']) && str_starts_with($q['next'], '/') && !str_starts_with($q['next'], '//') ? '?next=' . rawurlencode($q['next']) : '';
    header('Location: /hub/v2/login.html' . $next, true, 302);
    exit;
};

if (preg_match('#^/admin(?:/([^/]*))?/?$#', $path, $m)) {
    if (!LoginGate::enabled()) $toLogin();
    if (LoginGate::checkCode((string)($m[1] ?? ''))) { LoginGate::grant(); $toLogin(); }
    usleep(300000);
    $notFound();
}

if (preg_match('#^/entrar/([a-f0-9]{32})/?$#', $path, $m)) {
    try {
        $pdo = \App\Database\Connection::make();
        $ok = \App\Partners\Signups::partnerForToken($pdo, $m[1]) !== null;
    } catch (\Throwable $e) {
        $ok = false;
    }
    if (!$ok) $notFound();
    LoginGate::grant();
    $toLogin();
}

// /hub/v2/login.html
if (!LoginGate::allowed()) {
    if (LoginGate::checkPass((string)($q['g'] ?? ''))) LoginGate::grant();
    else $notFound();
}
header('Content-Type: text/html; charset=utf-8');
readfile(__DIR__ . '/hub/v2/login.html');
