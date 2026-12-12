<?php
/**
 * upScale 2.0 — Saúde: monitor que confere sozinho, a cada 2 minutos, o funil, as páginas, o vídeo,
 * o Pix e a entrega das cotas de cada cliente com funil ativo (src/Monitor/HealthMonitor.php).
 *
 * GET  ?ws=            conferências de um cliente (+ rodadas das últimas 24 h)
 * GET                  resumo de todos os clientes visíveis
 * POST {action:"run", ws, pix?}   confere agora (pix=true força a cobrança Pix de teste)
 */

require_once __DIR__ . '/../../bootstrap.php';

use App\Auth\Access;
use App\Http\JsonResponse;
use App\Monitor\HealthMonitor;

header('Cache-Control: no-store');
$auth = Access::requireAuth($wsRepo, $config);
$input = $request->all();
$wsId = (int)($request->get('ws') ?? ($input['ws'] ?? 0));
if ($wsId > 0) Access::requireWorkspace($pdo, $auth, $wsId);

$checksOf = function (int $ws) use ($pdo): array {
    try {
        $st = $pdo->prepare('SELECT check_key, label, status, message, detail, fail_count, since_at, checked_at FROM health_checks WHERE workspace_id = ?
            ORDER BY CASE status WHEN \'fail\' THEN 0 WHEN \'warn\' THEN 1 ELSE 2 END, id');
        $st->execute([$ws]);
        return array_map(fn($r) => [
            'key' => $r['check_key'], 'label' => $r['label'], 'status' => $r['status'], 'message' => (string)$r['message'],
            'detail' => json_decode((string)$r['detail'], true) ?: [], 'fail_count' => (int)$r['fail_count'],
            'since' => $r['since_at'] ? gmdate('c', strtotime($r['since_at'] . ' UTC')) : null,
            'checked_at' => gmdate('c', strtotime($r['checked_at'] . ' UTC')),
        ], $st->fetchAll(PDO::FETCH_ASSOC));
    } catch (\PDOException $e) {
        return [];
    }
};
$lastRun = function (int $ws) use ($pdo): ?array {
    try {
        $st = $pdo->prepare('SELECT ok_count, warn_count, fail_count, ms, created_at FROM health_runs WHERE workspace_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$ws]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['ok' => (int)$r['ok_count'], 'warn' => (int)$r['warn_count'], 'fail' => (int)$r['fail_count'], 'ms' => (int)$r['ms'],
            'at' => gmdate('c', strtotime($r['created_at'] . ' UTC'))] : null;
    } catch (\PDOException $e) {
        return null;
    }
};

if ($request->method() === 'POST') {
    if (($input['action'] ?? '') !== 'run' || $wsId <= 0) JsonResponse::error('Informe o cliente.', 422);
    $m = new HealthMonitor($pdo, $config);
    $m->runWorkspace($wsId, filter_var($input['pix'] ?? false, FILTER_VALIDATE_BOOLEAN));
    JsonResponse::send(['status' => 'success', 'ws' => $wsId, 'last_run' => $lastRun($wsId), 'checks' => $checksOf($wsId)]);
}

if ($wsId > 0) {
    $runs = [];
    try {
        $st = $pdo->prepare('SELECT ok_count, warn_count, fail_count, created_at FROM health_runs WHERE workspace_id = ? ORDER BY id DESC LIMIT 720');
        $st->execute([$wsId]);
        foreach (array_reverse($st->fetchAll(PDO::FETCH_ASSOC)) as $r) {
            $runs[] = ['at' => gmdate('c', strtotime($r['created_at'] . ' UTC')), 'fail' => (int)$r['fail_count'], 'warn' => (int)$r['warn_count']];
        }
    } catch (\PDOException $e) {}
    $ws = $wsRepo->findById($wsId);
    JsonResponse::send(['status' => 'success', 'ws' => $wsId, 'name' => $ws ? $ws->name : '', 'interval_seconds' => 120,
        'last_run' => $lastRun($wsId), 'checks' => $checksOf($wsId), 'runs' => $runs]);
}

// Resumo: clientes com funil ativo visíveis para quem pergunta.
$visible = Access::visibleWorkspaceIds($pdo, $auth);
$list = [];
foreach ((new HealthMonitor($pdo, $config))->activeWorkspaces() as $id) {
    if ($visible !== null && !in_array($id, $visible, true)) continue;
    $ws = $wsRepo->findById($id);
    $checks = $checksOf($id);
    $list[] = ['ws' => $id, 'name' => $ws ? $ws->name : ('Cliente ' . $id), 'last_run' => $lastRun($id),
        'fail' => count(array_filter($checks, fn($c) => $c['status'] === 'fail')),
        'warn' => count(array_filter($checks, fn($c) => $c['status'] === 'warn')), 'total' => count($checks)];
}
JsonResponse::send(['status' => 'success', 'interval_seconds' => 120, 'clients' => $list]);
