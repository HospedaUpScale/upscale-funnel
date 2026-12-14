<?php
declare(strict_types=1);

namespace App\Pix;

use App\Repositories\WorkspaceRepository;
use PDO;

/**
 * Conciliação periódica com a FastSoft (scripts/reconcile-run.php, a cada 5 minutos).
 *
 * Se o aviso da FastSoft não chegar e o cliente fechar a página antes da consulta do Pix,
 * o pagamento ficaria sem baixa. Esta rotina pergunta à FastSoft o status das cobranças ainda
 * abertas e liquida as que foram pagas, pelo mesmo caminho do aviso (FastSoftSync).
 *
 * Janela: Pix pendente das últimas 48 horas e Pix expirado das últimas 3 horas (pago no último
 * segundo), criados há mais de 2 minutos. Até $limit cobranças por rodada, as mais antigas primeiro.
 */
final class FastSoftReconcile
{
    public const SOURCE = 'fastsoft_reconcile';

    /** @return array{checked:int, settled:int, errors:int} */
    public static function run(PDO $pdo, array $config, int $limit = 200): array
    {
        $now = time();
        $st = $pdo->prepare(
            "SELECT t.*, o.workspace_id AS ws_id FROM transactions t
               JOIN orders o ON o.id = t.order_id
              WHERE t.gateway = ? AND t.gateway_tx_id IS NOT NULL AND t.gateway_tx_id <> '' AND t.review_reason IS NULL
                AND t.created_at <= ?
                AND ((t.status = 'pending' AND t.created_at >= ?) OR (t.status = 'expired' AND t.created_at >= ?))
              ORDER BY t.id LIMIT " . max(1, $limit)
        );
        $st->execute([
            FastSoftGateway::PROVIDER,
            gmdate('Y-m-d H:i:s', $now - 120),
            gmdate('Y-m-d H:i:s', $now - 48 * 3600),
            gmdate('Y-m-d H:i:s', $now - 3 * 3600),
        ]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $st->closeCursor();

        $gateways = [];
        $repo = new WorkspaceRepository($pdo);
        $res = ['checked' => 0, 'settled' => 0, 'errors' => 0];
        foreach ($rows as $tx) {
            $ws = (int)$tx['ws_id'];
            unset($tx['ws_id']);
            if (!array_key_exists($ws, $gateways)) {
                $w = $repo->findById($ws);
                $creds = $w && is_array($w->gatewayCredentials) ? $w->gatewayCredentials : [];
                $gateways[$ws] = !empty($creds['secret_key']) ? new FastSoftGateway($creds) : null;
            }
            if (!$gateways[$ws]) continue; // cliente sem chave da FastSoft: não há como conferir
            $res['checked']++;
            try {
                $r = FastSoftSync::sync($pdo, $config, $gateways[$ws], $tx, self::SOURCE);
                if ($r['settled']) $res['settled']++;
            } catch (\Throwable $e) {
                $res['errors']++;
            }
        }
        return $res;
    }
}
