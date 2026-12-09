<?php

// upScale 2.0 (frente 1): números do menu — {alerts, errors} no escopo de quem pergunta.

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\Access;
use App\Http\JsonResponse;
use App\Hub\Badges;

if ($request->method() !== 'GET') {
    JsonResponse::error('Method not allowed', 405);
}

$auth = Access::requireAuth($wsRepo, $config);

JsonResponse::send(array_merge(['status' => 'success'], Badges::count($pdo, $auth)));
