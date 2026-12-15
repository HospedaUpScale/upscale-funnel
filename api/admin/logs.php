<?php

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\AdminAuth;
use App\Http\JsonResponse;

$token = AdminAuth::extractBearerToken();
$adminAuth = new AdminAuth($wsRepo, $config['super_admin_token'] ?? '');
$auth = $adminAuth->authenticate($token);

if (!$auth && ($config['app_env'] ?? 'production') !== 'local') {
    JsonResponse::error('Unauthorized. Admin token required.', 401);
}

// Target workspace
$targetWsId = (int)($request->get('workspace_id') ?? $workspace->id);
\App\Auth\Guard::workspace($pdo, $auth, $targetWsId, 'finance.read'); // escopo + permissão pela matriz do Access (plano 2.2)

$logFile = \App\Support\LogPath::file($targetWsId . '.pedidos.log');
$logs = [];

if (file_exists($logFile)) {
    $lines = array_slice(file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES), -100);
    foreach (array_reverse($lines) as $line) {
        $decoded = json_decode($line, true);
        if ($decoded) $logs[] = $decoded;
    }
}

JsonResponse::send([
    'status' => 'success',
    'workspace_id' => $targetWsId,
    'total'  => count($logs),
    'logs'   => $logs
]);
