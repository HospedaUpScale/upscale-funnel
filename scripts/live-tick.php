<?php
/**
 * Roteiro da live pelo cron (frente 12).
 *
 * O roteiro já roda sozinho sempre que alguém consulta a sala (comprador a cada 3 s, painel a cada 4 s).
 * Este script cobre o caso de ninguém estar com a sala aberta: fecha a oferta cujo tempo acabou,
 * dispara o item do roteiro na hora certa e fecha sessões esquecidas ligadas (12 h).
 * Disparar duas vezes é impossível (marcação condicional em live_schedule), então pode rodar
 * junto com as consultas sem problema.
 *
 * Cron sugerido (EasyPanel → Cron): a cada minuto
 *   * * * * * php /app/scripts/live-tick.php
 * Para precisão de segundos, use --loop (fica 55 s rodando, um tick a cada 5 s).
 */

require_once __DIR__ . '/../src/autoload.php';

use App\Database\Connection;
use App\Live\LiveRoom;
use App\Live\LiveSession;
use App\Live\LivePresence;

$pdo = Connection::make();
$loop = in_array('--loop', $argv ?? [], true);
$until = time() + 55;

do {
    $rooms = $pdo->query('SELECT * FROM live_rooms WHERE is_live = 1 OR current_offer_id IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rooms as $room) {
        try {
            LiveSession::tick($pdo, $room);
        } catch (\Throwable $e) {
            fwrite(STDERR, '[live-tick] sala ' . $room['id'] . ': ' . $e->getMessage() . "\n");
        }
    }
    if (!$loop) break;
    sleep(5);
} while (time() < $until);

LivePresence::purge($pdo);
echo '[live-tick] ' . date('c') . ' salas ao vivo: ' . count($rooms) . "\n";
