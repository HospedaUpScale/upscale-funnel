<?php

namespace Tests\Integration;

use App\Funnel\FunnelStats;
use App\Metrics\Aggregator;
use App\Metrics\EventCounts;
use App\Metrics\EventRollup;
use PDO;
use Tests\TestCase;

/**
 * Resumo por hora dos eventos (migration 0068) e limpeza opcional do bruto de visitas.
 */
class EventRollupTest extends TestCase
{
    private static ?PDO $pdo = null;

    protected function setUp(): void
    {
        if (self::$pdo) {
            self::$pdo->exec('DELETE FROM conversion_events');
            self::$pdo->exec('DELETE FROM conversion_events_hourly');
            return;
        }
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_rollup_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        self::$pdo = new PDO('sqlite:' . $db);
        self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        self::$pdo->exec("INSERT INTO workspaces (id, type, name, slug, api_token_hash, admin_token_hash, status) VALUES (7, 'merchant', 'R', 'r-ws', 'a', 'b', 'active')");
        register_shutdown_function(fn() => @unlink($db));
    }

    private function ev(string $name, string $at, ?int $offer = null, ?int $funnel = null): void
    {
        self::$pdo->prepare('INSERT INTO conversion_events (workspace_id, event_name, offer_id, funnel_id, created_at) VALUES (7, ?, ?, ?, ?)')
            ->execute([$name, $offer, $funnel, $at]);
    }

    private function hourly(string $where = '1=1'): array
    {
        return self::$pdo->query("SELECT hour_utc, event_name, offer_id, funnel_id, n FROM conversion_events_hourly WHERE $where ORDER BY hour_utc, event_name, offer_id")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function testRollupCountsPerHourAndIsRepeatable(): void
    {
        $this->ev('view', '2026-12-10 15:05:00', 3);
        $this->ev('view', '2026-12-10 15:59:59', 3);
        $this->ev('view', '2026-12-10 15:30:00', 4);
        $this->ev('pix_generated', '2026-12-10 15:31:00', 3);
        $this->ev('page_view', '2026-12-10 16:00:00', null, 9);
        $this->ev('view', '2026-12-10 18:00:00', 3); // fora da janela

        EventRollup::rollup(self::$pdo, '2026-12-10 15:00:00', '2026-12-10 17:00:00');
        EventRollup::rollup(self::$pdo, '2026-12-10 15:00:00', '2026-12-10 17:00:00'); // de novo: mesmo resultado
        $h = $this->hourly();
        $this->assertEquals(4, count($h));
        $this->assertEquals(['hour_utc' => '2026-12-10 15:00:00', 'event_name' => 'pix_generated', 'offer_id' => 3, 'funnel_id' => 0, 'n' => 1], $h[0]);
        $this->assertEquals(2, (int)$h[1]['n'], 'Duas visitas à oferta 3 na hora 15.');
        $this->assertEquals(1, (int)$h[2]['n']);
        $this->assertEquals(['2026-12-10 16:00:00', 'page_view', 9], [$h[3]['hour_utc'], $h[3]['event_name'], (int)$h[3]['funnel_id']]);
    }

    public function testCleanupIsOffByDefaultAndKeepsTheNumbersWhenOn(): void
    {
        $now = strtotime('2026-12-14 12:00:00 UTC');
        $this->ev('view', '2026-09-01 10:10:00', 3);        // velho: pode sair (depois de resumido)
        $this->ev('view', '2026-09-01 10:20:00', 3);
        $this->ev('pix_generated', '2026-09-01 10:30:00', 3); // velho, mas não é visita: fica
        $this->ev('view', '2026-12-13 10:00:00', 3);        // recente: fica

        $this->assertEquals(0, EventRollup::cleanup(self::$pdo, 0, $now), 'Sem EVENTS_RAW_KEEP_DAYS não apaga nada.');
        $this->assertEquals(0, EventRollup::cleanup(self::$pdo, 10, $now), 'Abaixo de 45 dias não apaga nada.');
        $this->assertEquals(4, (int)self::$pdo->query('SELECT COUNT(*) FROM conversion_events')->fetchColumn());

        $this->assertEquals(2, EventRollup::cleanup(self::$pdo, 60, $now));
        $left = self::$pdo->query('SELECT event_name FROM conversion_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        $this->assertEquals(['pix_generated', 'view'], $left);
        // O número das visitas apagadas ficou no resumo.
        $h = $this->hourly("hour_utc = '2026-09-01 10:00:00' AND event_name = 'view'");
        $this->assertEquals(2, (int)($h[0]['n'] ?? 0));

        // Rodar de novo não apaga o resumo já feito.
        EventRollup::cleanup(self::$pdo, 60, $now);
        $this->assertEquals(2, (int)($this->hourly("hour_utc = '2026-09-01 10:00:00' AND event_name = 'view'")[0]['n'] ?? 0));
    }

    /** D-36: as telas dão o mesmo número antes do resumo, com o resumo, com ele atrasado e depois da limpeza. */
    public function testScreensShowTheSameVisitsBeforeAndAfterTheCleanup(): void
    {
        $now = time();
        $at = fn(int $daysAgo, string $hms) => gmdate('Y-m-d ', $now - $daysAgo * 86400) . $hms;
        foreach ([[120, '10:10:00'], [120, '10:50:00'], [120, '23:59:59'], [100, '00:00:00'], [95, '12:30:00'], [20, '15:00:00'], [20, '15:45:00'], [2, '08:00:00']] as [$d, $t]) $this->ev('view', $at($d, $t), 3);
        $this->ev('view', gmdate('Y-m-d H:i:s', $now - 5), 3);
        $this->ev('page_view', $at(120, '10:11:00'), null, 9);
        $this->ev('pix_generated', $at(120, '10:12:00'), 3);

        $day = fn(int $daysAgo) => gmdate('Y-m-d', $now - $daysAgo * 86400);
        $read = function () use ($day, $at, $now) {
            $all = function (string $event) {
                [$src, $p] = EventCounts::source(self::$pdo, 'event_name = ?', [$event]);
                $st = self::$pdo->prepare("SELECT COALESCE(SUM(n), 0) FROM $src ev");
                $st->execute($p);
                return (int)$st->fetchColumn();
            };
            $daily = (new Aggregator(self::$pdo))->compute($day(121), $day(119))['daily'][7] ?? [];
            return [
                'view' => $all('view'), 'page_view' => $all('page_view'), 'pix' => $all('pix_generated'),
                'oferta' => FunnelStats::offerStats(self::$pdo, 7, [3], $day(130), $day(90))[3]['views'],
                'meia_hora' => EventCounts::total(self::$pdo, 7, 'view', $at(20, '15:30:00'), $at(20, '16:00:00')),
                'recente' => EventCounts::total(self::$pdo, 7, 'view', $at(3, '00:00:00'), gmdate('Y-m-d H:i:s', $now + 60)),
                'painel' => (int)array_sum(array_column($daily, 'offer_views')),
            ];
        };
        $before = $read();
        $this->assertEquals(['view' => 9, 'page_view' => 1, 'pix' => 1, 'oferta' => 5, 'meia_hora' => 1, 'recente' => 2, 'painel' => 3], $before);

        EventRollup::runRecent(self::$pdo, $now);
        $this->assertEquals($at(120, '10:00:00'), $this->hourly()[0]['hour_utc'], 'Na primeira vez resume todo o histórico.');
        $this->assertEquals($before, $read(), 'Com o resumo.');
        $this->ev('view', gmdate('Y-m-d H:i:s', $now), 3); // visita depois do resumo aparece na hora
        $this->assertEquals(10, $read()['view']);
        self::$pdo->exec('DELETE FROM conversion_events WHERE id = (SELECT MAX(id) FROM conversion_events)');

        // Limpeza em lotes de 1, interrompida no meio da hora das 10h: refazer o resumo não pode perder a visita apagada.
        $this->assertEquals(1, EventRollup::cleanup(self::$pdo, 90, $now, 1, 1));
        $this->assertEquals($before, $read(), 'Limpeza pela metade.');
        $this->assertTrue(EventRollup::cleanup(self::$pdo, 90, $now) >= 5);
        EventRollup::rollupRange(self::$pdo, $at(130, '00:00:00'), $at(0, '00:00:00')); // refazer à mão também não apaga
        $this->assertEquals($before, $read(), 'Depois da limpeza.');
        $this->assertEquals(0, (int)self::$pdo->query("SELECT COUNT(*) FROM conversion_events WHERE event_name IN ('view', 'page_view') AND created_at < '" . $at(91, '00:00:00') . "'")->fetchColumn());

        // Rotina parada por dias: o que entrou nesse meio tempo é recuperado e nada conta em dobro.
        self::$pdo->exec("DELETE FROM conversion_events_hourly WHERE hour_utc >= '" . $at(10, '00:00:00') . "'");
        $this->assertEquals($before, $read(), 'Resumo atrasado.');
        EventRollup::runRecent(self::$pdo, $now);
        $this->assertEquals($before, $read(), 'Resumo recuperado.');
    }
}
