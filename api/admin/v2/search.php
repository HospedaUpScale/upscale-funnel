<?php

// upScale 2.0 (frente 1): busca única (Ctrl K). GET ?q= → {clientes, paginas, pedidos}, respeitando o acesso.

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\Access;
use App\Http\JsonResponse;
use App\Hub\Search;
use App\Security\RateLimiter;

if ($request->method() !== 'GET') {
    JsonResponse::error('Method not allowed', 405);
}

$auth = Access::requireAuth($wsRepo, $config);

// Busca por telefone não pode virar varredura: limite generoso por pessoa.
$limiter = new RateLimiter();
$key = 'v2_search_' . sha1(($auth['role'] ?? '') . ':' . ($auth['user_id'] ?? '') . ':' . (is_object($auth['workspace'] ?? null) ? $auth['workspace']->id : ''));
if ($limiter->isTooManyAttempts($key, 120, 60)) {
    JsonResponse::error('Muitas buscas seguidas. Espere alguns segundos.', 429);
}
$limiter->hit($key);

$q = (string) ($request->get('q') ?? '');
$groups = (new Search($pdo))->run($auth, $q);

JsonResponse::send(['status' => 'success', 'q' => $q] + $groups);
