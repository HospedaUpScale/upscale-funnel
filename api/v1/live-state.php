<?php
/**
 * Estado público da sala da live: GET ?sala={slug}
 * A página do comprador consulta a cada poucos segundos para saber se há oferta no ar.
 */
require_once __DIR__ . '/../bootstrap.php';

use App\Http\JsonResponse;
use App\Live\LiveRoom;

header('Cache-Control: no-store');
$room = LiveRoom::bySlug($pdo, strtolower(trim((string)$request->get('sala', ''))));
if (!$room) JsonResponse::error('Sala não encontrada.', 404);
JsonResponse::success(LiveRoom::state($pdo, $room));
