<?php

namespace Tests\Unit;

use App\Live\LivePresence;
use App\Live\LivePulse;
use App\Live\LiveRoom;
use App\Live\LiveSchedule;
use App\Live\LiveSession;
use App\Live\LiveStats;
use PDO;
use Tests\TestCase;

/**
 * Frente 12 (Live): sessões, relatório, roteiro e presença.
 * Banco SQLite em memória com o esquema mínimo + a migração 0054 de verdade.
 */
class LiveSessionTest extends TestCase
{
    private PDO $pdo;
    private int $t0 = 1800000000;

    protected function setUp(): void
    {
        LiveRoom::$clock = $this->t0;
        LiveStats::forget();
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $root = dirname(__DIR__, 2) . '/migrations/';
        $pdo->exec("CREATE TABLE customers (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER, name TEXT)");
        $pdo->exec("CREATE TABLE upsell_offers (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER, campaign_id INTEGER, title TEXT, subtitle TEXT, price NUMERIC, quota_count INTEGER, slug TEXT,
            is_published INTEGER DEFAULT 0, published_at TEXT, is_active INTEGER DEFAULT 1, offer_role TEXT DEFAULT 'upsell', theme_config TEXT, draft_config TEXT, published_config TEXT, checkout_mode TEXT, updated_at TEXT)");
        $pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER, customer_id INTEGER, offer_id INTEGER, status TEXT DEFAULT 'pending',
            total_amount NUMERIC DEFAULT 0, paid_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
        $pdo->exec(file_get_contents($root . '0040_live_rooms.sqlite.sql') ?: '');
        $pdo->exec(file_get_contents($root . '0054_live_sessions.sqlite.sql') ?: '');
        $this->pdo = $pdo;
    }

    protected function tearDown(): void
    {
        LiveRoom::$clock = null;
        LiveStats::forget();
    }

    private function at(int $seconds): void
    {
        LiveRoom::$clock = $this->t0 + $seconds;
    }

    private function room(): array
    {
        return LiveRoom::forCampaign($this->pdo, 1, 7, true);
    }

    private function offer(string $title, float $price = 20, int $quotas = 100): array
    {
        $id = LiveRoom::saveOffer($this->pdo, 1, 7, ['title' => $title, 'mode' => 'fixed', 'price' => $price, 'quotas' => $quotas, 'duration_min' => 5]);
        return LiveRoom::offerRow($this->pdo, 1, 7, $id);
    }

    private function sale(array $offer, int $atSeconds, float $amount, string $name = 'Maria Souza', bool $paid = true): void
    {
        $this->pdo->prepare('INSERT INTO customers (workspace_id, name) VALUES (1, ?)')->execute([$name]);
        $cid = (int)$this->pdo->lastInsertId();
        $when = LiveStats::toDb($this->pdo, $this->t0 + $atSeconds);
        $this->pdo->prepare('INSERT INTO orders (workspace_id, customer_id, offer_id, status, total_amount, created_at, paid_at) VALUES (1, ?, ?, ?, ?, ?, ?)')
            ->execute([$cid, (int)$offer['id'], $paid ? 'paid' : 'pending', $amount, $when, $paid ? $when : null]);
    }

    private function count(string $sql): int
    {
        return (int)$this->pdo->query($sql)->fetchColumn();
    }

    public function testSessionOpensAndClosesWithReportAggregates(): void
    {
        $a = $this->offer('Horário premiado', 20, 100);
        $b = $this->offer('Números em dobro', 50, 300);
        $s = LiveSession::setLive($this->pdo, $this->room(), true);
        $this->assertTrue($s !== null && (int)$s['started_at'] === $this->t0, 'Ligar o ao vivo abre a sessão');
        $this->assertEquals($s['id'], LiveSession::setLive($this->pdo, $this->room(), true)['id'], 'Ligar de novo não abre outra sessão');

        $this->at(60);
        LiveSession::launch($this->pdo, $this->room(), $a, 5);
        $this->sale($a, 90, 20);
        $this->sale($a, 120, 20, 'joão');
        $this->sale($a, 130, 20, 'Ana', false); // Pix gerado e não pago
        $this->at(400); // oferta A acabou aos 360 s
        LiveSession::tick($this->pdo, $this->room());
        $closedA = $this->pdo->query('SELECT * FROM live_launches ORDER BY id LIMIT 1')->fetch();
        $this->assertEquals($this->t0 + 360, (int)$closedA['ended_at'], 'O lançamento fecha no fim planejado');
        LiveSession::launch($this->pdo, $this->room(), $b, 10);
        $this->sale($b, 420, 50, 'Carla');
        $this->sale($a, 500, 20, 'Fora'); // A saiu do ar aos 360 s (+120 s de folga): não conta para o lançamento de A

        $this->at(700);
        $closed = LiveSession::setLive($this->pdo, $this->room(), false);
        $this->assertTrue($closed !== null && (int)$closed['ended_at'] === $this->t0 + 700, 'Desligar fecha a sessão');
        $this->assertEquals(null, LiveSession::current($this->pdo, (int)$this->room()['id']));
        $this->assertEquals(0, (int)$this->room()['is_live']);
        $this->assertEquals(110.0, round((float)$closed['total_sold'], 2), 'Total vendido gravado na sessão (só pagos)');
        $this->assertEquals(4, (int)$closed['orders_count']);

        $rep = LiveStats::report($this->pdo, $this->room(), $closed);
        $this->assertEquals(700, $rep['session']['duration_sec']);
        $this->assertEquals(110.0, $rep['totals']['sold']);
        $this->assertEquals(5, $rep['totals']['pix']);
        $this->assertEquals(4, $rep['totals']['buyers']);
        $this->assertEquals(2, count($rep['launches']));
        $this->assertEquals(40.0, $rep['launches'][0]['revenue'], 'A: só as vendas no ar (+2 min de folga)');
        $this->assertEquals(2, $rep['launches'][0]['sold_count']);
        $this->assertEquals(50.0, $rep['launches'][1]['revenue']);
        $this->assertEquals(300, $rep['launches'][1]['duration_sec'], 'B encerrou ao desligar a live');
        $this->assertEquals('Números em dobro', $rep['best']['offer_title']);
        $this->assertEquals(110.0, round(array_sum(array_column($rep['per_minute'], 'revenue')), 2), 'Gráfico por minuto soma o total');
        $this->assertEquals(20.0, $rep['per_minute'][1]['revenue'], 'Venda dos 90 s cai no minuto 1');
        $this->assertEquals(40.0, (float)$this->pdo->query('SELECT revenue FROM live_launches ORDER BY id LIMIT 1')->fetchColumn(), 'Totais do lançamento gravados');

        $hist = LiveStats::history($this->pdo, $this->room());
        $this->assertEquals(1, count($hist));
        $this->assertEquals('Números em dobro', $hist[0]['best_offer']);
    }

    public function testRelaunchSameOfferOnlyExtendsTime(): void
    {
        $a = $this->offer('Horário premiado');
        LiveSession::launch($this->pdo, $this->room(), $a, 5);
        $this->assertEquals(1, (int)$this->room()['is_live'], 'Lançar liga o ao vivo');
        $this->at(120);
        LiveSession::launch($this->pdo, $this->room(), $a, 8); // "+5 min"
        $this->assertEquals(1, $this->count('SELECT COUNT(*) FROM live_launches'));
        $this->assertEquals($this->t0 + 120 + 480, (int)$this->pdo->query('SELECT planned_end_at FROM live_launches')->fetchColumn());
        LiveSession::endOffer($this->pdo, $this->room());
        $this->assertEquals(0, $this->count('SELECT COUNT(*) FROM live_launches WHERE ended_at IS NULL'));
        $this->assertEquals(null, LiveRoom::state($this->pdo, $this->room())['offer']);
    }

    public function testScheduleFiresOnceAtTheRightMinute(): void
    {
        $a = $this->offer('Horário premiado');
        $room = $this->room();
        LiveSchedule::save($this->pdo, $room, ['offer_id' => $a['id'], 'at_minute' => 2, 'duration_min' => 3]);
        LiveSession::setLive($this->pdo, $room, true);

        $this->at(110);
        LiveSession::tick($this->pdo, $this->room());
        $this->assertEquals(0, $this->count('SELECT COUNT(*) FROM live_launches'), 'Antes do minuto 2 não lança');

        $this->at(125);
        $after = LiveSession::tick($this->pdo, $this->room());
        $this->assertEquals((int)$a['id'], (int)$after['current_offer_id'], 'No minuto 2 a oferta entra no ar sozinha');
        $this->assertEquals('schedule', (string)$this->pdo->query('SELECT source FROM live_launches')->fetchColumn());
        $this->assertEquals($this->t0 + 125 + 180, (int)$after['current_ends_at']);

        LiveSession::endOffer($this->pdo, $this->room());
        $this->at(200);
        LiveSession::tick($this->pdo, $this->room());
        LiveSession::tick($this->pdo, $this->room());
        $this->assertEquals(1, $this->count('SELECT COUNT(*) FROM live_launches'), 'Não dispara de novo na mesma live');
        $session = LiveSession::current($this->pdo, (int)$room['id']);
        $this->assertEquals(null, LiveSchedule::due($this->pdo, $this->room(), $session, $this->t0 + 300), 'Marcação condicional: segunda consulta não pega o item');
        $this->assertTrue(LiveSchedule::list($this->pdo, $this->room(), $session)[0]['done']);

        // Próxima live: o roteiro vale de novo
        LiveSession::setLive($this->pdo, $this->room(), false);
        $this->at(1000);
        LiveSession::setLive($this->pdo, $this->room(), true);
        $this->at(1000 + 130);
        LiveSession::tick($this->pdo, $this->room());
        $this->assertEquals(2, $this->count('SELECT COUNT(*) FROM live_launches'));
    }

    public function testScheduleItemCreatedAfterItsMinuteWaitsForNextLive(): void
    {
        $a = $this->offer('Horário premiado');
        LiveSession::setLive($this->pdo, $this->room(), true);
        $this->at(600);
        $r = LiveSchedule::save($this->pdo, $this->room(), ['offer_id' => $a['id'], 'at_minute' => 5]);
        $this->assertTrue($r['late']);
        LiveSession::tick($this->pdo, $this->room());
        $this->assertEquals(0, $this->count('SELECT COUNT(*) FROM live_launches'), 'Minuto que já passou não dispara atrasado');
        $erro = false;
        try { LiveSchedule::save($this->pdo, $this->room(), ['offer_id' => 999, 'at_minute' => 5]); } catch (\InvalidArgumentException $e) { $erro = true; }
        $this->assertTrue($erro, 'Oferta de outra campanha é recusada');
    }

    public function testPresenceCountsLast30SecondsAndPulseIsCached(): void
    {
        $room = $this->room();
        $rid = (int)$room['id'];
        LiveSession::setLive($this->pdo, $room, true);
        LivePresence::beat($this->pdo, $rid, 'visitante0001', $this->t0 - 40); // saiu
        LivePresence::beat($this->pdo, $rid, 'visitante0002', $this->t0 - 10);
        LivePresence::beat($this->pdo, $rid, 'visitante0002', $this->t0 - 5); // mesma pessoa, uma linha só
        LivePresence::beat($this->pdo, $rid, 'bad id!', $this->t0);
        $this->assertEquals(1, LivePresence::count($this->pdo, $rid));
        $this->assertEquals(2, $this->count('SELECT COUNT(*) FROM live_presence'));

        $st = LivePulse::state($this->pdo, $this->room(), 'visitante0003');
        $this->assertEquals(2, $st['viewers']);
        $this->assertEquals(2, (int)LiveSession::current($this->pdo, $rid)['peak_viewers'], 'Pico de pessoas gravado na sessão');

        $this->at(2);
        $st = LivePulse::state($this->pdo, $this->room(), 'visitante0004');
        $this->assertEquals(2, $st['viewers'], 'Dentro de 5 s usa o resumo em cache');
        $this->at(6);
        $st = LivePulse::state($this->pdo, $this->room(), '');
        $this->assertEquals(3, $st['viewers'], 'Depois de 5 s recalcula');
        $this->at(60);
        $this->assertEquals(0, LivePresence::count($this->pdo, $rid), 'Sem sinal há mais de 30 s: saiu da sala');
        $this->assertEquals(3, (int)LiveSession::current($this->pdo, $rid)['peak_viewers']);
    }

    public function testPulseShowsSoldOnCurrentOfferAndMaskedFeed(): void
    {
        $a = $this->offer('Horário premiado', 20, 100);
        LiveSession::launch($this->pdo, $this->room(), $a, 5);
        $this->sale($a, 10, 20, 'MARIANA silva');
        $this->sale($a, 20, 20, 'Jo');
        $this->at(30);
        $st = LivePulse::state($this->pdo, $this->room(), 'visitante0001');
        $this->assertEquals(2, $st['offer']['sold']);
        $this->assertEquals('J***', $st['feed'][0]['name'], 'Mais recente primeiro, nome mascarado');
        $this->assertEquals('M***a', $st['feed'][1]['name']);
        $this->assertEquals(100, $st['feed'][1]['quotas']);
        $this->assertEquals('Alguém', LiveStats::mask('Cliente'));
    }

    public function testOfferOrderDuplicateAndUploadedVideo(): void
    {
        $a = $this->offer('A');
        $b = $this->offer('B');
        $room = $this->room();
        LiveRoom::saveOrder($this->pdo, (int)$room['id'], [$b['id'], $a['id']]);
        $this->assertEquals(['B', 'A'], array_column(LiveRoom::offers($this->pdo, $this->room()), 'title'));
        LiveRoom::duplicateOffer($this->pdo, 1, 7, (int)$a['id']);
        $titles = array_column(LiveRoom::offers($this->pdo, $this->room()), 'title');
        $this->assertEquals('A (cópia)', $titles[2], 'Cópia nova vai para o fim da fila');
        $this->assertEquals('mp4', LiveRoom::video('/uploads/w1_live_ab12cd34.mp4')['type']);
        $this->assertEquals('mp4', LiveRoom::video('https://cdn.exemplo.com/live.mp4?x=1')['type']);
        $this->assertEquals('iframe', LiveRoom::video('https://player.vimeo.com/event/123')['type']);
        $this->assertEquals('none', LiveRoom::video('/uploads/../config.php')['type']);
        LiveRoom::deleteOffer($this->pdo, $this->room(), (int)$b['id']);
        $this->assertEquals(2, count(LiveRoom::offers($this->pdo, $this->room())));
    }
}
