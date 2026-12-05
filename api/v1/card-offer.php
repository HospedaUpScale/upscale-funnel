<?php
/**
 * Link antigo do card (/?token=...): diz qual página de oferta abrir para este token.
 * GET ?token=tk_... → { path: "/o/{slug}" }
 */
require_once __DIR__ . '/../bootstrap.php';

use App\Http\JsonResponse;
use App\Repositories\OfferRepository;

header('Cache-Control: no-store');
$token = trim((string)$request->get('token', ''));
if (!preg_match('/^[A-Za-z0-9_\-]{8,64}$/', $token)) JsonResponse::error('Token inválido.', 422);
$st = $pdo->prepare('SELECT workspace_id FROM order_access_tokens WHERE token = ? LIMIT 1');
$st->execute([$token]);
$wsId = (int)($st->fetchColumn() ?: 0);
if (!$wsId) JsonResponse::error('Card não encontrado.', 404);
$offer = (new OfferRepository($pdo))->defaultActiveForWorkspace($wsId);
if (!$offer || empty($offer['is_published']) || empty($offer['slug'])) JsonResponse::error('Nenhuma oferta publicada neste workspace.', 404);
JsonResponse::success(['path' => '/o/' . $offer['slug']]);
