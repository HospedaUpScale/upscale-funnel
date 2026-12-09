<?php
/**
 * Central de erros: recebe da página do comprador (navigator.sendBeacon, text/plain com JSON)
 * os erros e os passos da jornada de quem teve erro. Responde sempre 204, rápido e sem corpo.
 * Limites: 16 KB por lote, 25 eventos, por IP e por sessão (ver src/Errors/Intake.php).
 * Não usa o bootstrap da API: não depende do domínio do cliente, o cliente vem da oferta.
 */

ini_set('display_errors', '0');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(204);
    exit;
}

$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($len <= 0 || $len > 16384) {
    http_response_code(204);
    exit;
}

try {
    require_once __DIR__ . '/../src/autoload.php';
    $raw = (string)file_get_contents('php://input', false, null, 0, 16385);
    $pdo = \App\Database\Connection::make();
    \App\Errors\Intake::handle($pdo, $raw, \App\Security\ClientIp::get(), (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
} catch (\Throwable $e) {
    // Registro de erro nunca pode atrapalhar a página da oferta.
}

http_response_code(204);
