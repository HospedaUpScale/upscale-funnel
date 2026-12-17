<?php

namespace Tests\Integration;

use App\Campaigns\OfferFlow;
use App\Funnel\FlowVersions;
use App\Funnel\FunnelDefinition;
use App\Funnel\FunnelStats;
use PDO;
use Tests\TestCase;

/**
 * Frente 11 · rascunho, publicação, versões e números do funil num SQLite em memória
 * (com as migrações 0039, 0043 e 0053 de verdade), sem tocar no banco compartilhado.
 */
class FunnelVersionsTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $dir = dirname(__DIR__, 2) . '/migrations/';
        foreach (['0039_offer_flows', '0043_flow_community', '0053_funil_versoes_ab'] as $m) {
            $this->pdo->exec(file_get_contents($dir . $m . '.sqlite.sql'));
        }
        $this->pdo->exec("CREATE TABLE upsell_offers (id INTEGER PRIMARY KEY, workspace_id INTEGER, campaign_id INTEGER, title TEXT, offer_role TEXT DEFAULT 'upsell')");
        $this->pdo->exec("CREATE TABLE orders (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER, offer_id INTEGER, status TEXT, upsell_amount NUMERIC, total_amount NUMERIC, paid_at TEXT, created_at TEXT)");
        $this->pdo->exec("CREATE TABLE conversion_events (id INTEGER PRIMARY KEY AUTOINCREMENT, workspace_id INTEGER, order_id INTEGER, event_name TEXT, metadata TEXT, offer_id INTEGER, campaign_id INTEGER, funnel_id INTEGER, created_at TEXT)");
        $this->pdo->exec("CREATE TABLE order_access_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, token TEXT, workspace_id INTEGER, external_order_id TEXT, base_amount NUMERIC, is_paid INTEGER, raffle_campaign_ref TEXT, created_at TEXT)");
    }

    private function def(int $b = 9, int $share = 30): array
    {
        return FunnelDefinition::sanitize(['steps' => [['upsell' => 1, 'downsell' => 2, 'ab' => ['upsell' => ['offer_id' => $b, 'share' => $share]]], ['upsell' => 3]],
            'no_repeat' => true, 'rules' => ['min_ticket' => 40]]);
    }

    public function testDraftDoesNotChangeWhatBuyersSee(): void
    {
        FlowVersions::publish($this->pdo, 5, 10, FunnelDefinition::sanitize(['steps' => [['upsell' => 1]]]), ['name' => 'Ana']);
        FlowVersions::setActive($this->pdo, 5, 10, true);
        FlowVersions::saveDraft($this->pdo, 5, 10, $this->def());
        $live = OfferFlow::active($this->pdo, 5, 10);
        $this->assertEquals([['upsell' => 1, 'downsell' => null]], $live['steps'], 'O rascunho não vale até publicar');
        $this->assertEquals(2, count(FlowVersions::draft($this->pdo, 5, 10)['steps']));
        FlowVersions::discardDraft($this->pdo, 5, 10);
        $this->assertTrue(FlowVersions::draft($this->pdo, 5, 10) === null);
    }

    public function testPublishWritesStepsVariantsRulesAndVersion(): void
    {
        $no = FlowVersions::publish($this->pdo, 5, 10, $this->def(), ['user_id' => 3, 'name' => 'Ana']);
        $this->assertEquals(1, $no);
        $flow = OfferFlow::load($this->pdo, 5, 10);
        $this->assertEquals([['upsell' => 1, 'downsell' => 2], ['upsell' => 3, 'downsell' => null]], $flow['steps'], 'steps guarda só a oferta principal (painel antigo segue funcionando)');
        $this->assertEquals([['offer_id' => 1, 'weight' => 70], ['offer_id' => 9, 'weight' => 30]], $flow['variants'][0]['upsell']);
        $this->assertEquals(40.0, $flow['rules']['min_ticket']);
        $this->assertFalse($flow['is_active'], 'Publicar não liga o funil sozinho');
        $this->assertTrue(FunnelDefinition::same($this->def(), FunnelDefinition::fromFlow($flow)));
        // Ligado: o mesmo pedido cai sempre na mesma variante.
        FlowVersions::setActive($this->pdo, 5, 10, true);
        $a = OfferFlow::active($this->pdo, 5, 10, 'pedido:abc')['steps'][0]['upsell'];
        $this->assertEquals($a, OfferFlow::active($this->pdo, 5, 10, 'pedido:abc')['steps'][0]['upsell']);
        $this->assertTrue(in_array($a, [1, 9], true));
    }

    public function testHistoryAndRestore(): void
    {
        FlowVersions::publish($this->pdo, 5, 10, $this->def(9, 30), ['name' => 'Ana'], 'Primeira');
        FlowVersions::publish($this->pdo, 5, 10, FunnelDefinition::sanitize(['steps' => [['upsell' => 3]]]), ['name' => 'Bia'], 'Segunda');
        $h = FlowVersions::history($this->pdo, 5, 10);
        $this->assertEquals([2, 1], array_column($h, 'version'));
        $this->assertEquals('Bia', $h[0]['by']);
        $this->assertEquals(1, $h[1]['ab_tests']);
        $this->assertEquals(0, count(OfferFlow::load($this->pdo, 5, 10)['variants']), 'Versão 2 não tem teste: variantes antigas saem');

        $no = FlowVersions::restore($this->pdo, 5, 10, 1, ['name' => 'Ana']);
        $this->assertEquals(3, $no, 'Voltar versão cria uma versão nova (nada se perde)');
        $flow = OfferFlow::load($this->pdo, 5, 10);
        $this->assertTrue(FunnelDefinition::same($this->def(9, 30), FunnelDefinition::fromFlow($flow)));
        $this->assertEquals('Voltou para a versão 1', FlowVersions::history($this->pdo, 5, 10)[0]['note']);
        $this->assertTrue(FlowVersions::restore($this->pdo, 5, 10, 99) === null);
        // Outra campanha não enxerga as versões desta.
        $this->assertEquals([], FlowVersions::history($this->pdo, 5, 11));
    }

    public function testOldPanelSaveKeepsWorkingAndDropsStaleTest(): void
    {
        FlowVersions::publish($this->pdo, 5, 10, $this->def(), ['name' => 'Ana']);
        // Painel antigo grava steps direto, trocando o upsell do passo 1.
        $this->pdo->prepare('UPDATE offer_flows SET steps = ? WHERE workspace_id = 5 AND campaign_id = 10')->execute([json_encode([['upsell' => 4, 'downsell' => 2]])]);
        $flow = OfferFlow::load($this->pdo, 5, 10);
        $this->assertEquals([], $flow['variants']);
        $this->assertEquals(4, $flow['steps'][0]['upsell']);
    }

    public function testOfferStatsAndEntryCount(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $old = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
        $ev = $this->pdo->prepare("INSERT INTO conversion_events (workspace_id, event_name, offer_id, created_at) VALUES (5, ?, ?, ?)");
        foreach ([['view', 1, $now], ['view', 1, $now], ['view', 1, $old], ['view', 9, $now], ['pix_generated', 1, $now], ['view', 1, $now]] as $e) $ev->execute($e);
        $this->pdo->exec("INSERT INTO conversion_events (workspace_id, event_name, offer_id, created_at) VALUES (6, 'view', 1, '$now')"); // outro cliente
        $o = $this->pdo->prepare("INSERT INTO orders (workspace_id, offer_id, status, upsell_amount, total_amount, paid_at, created_at) VALUES (5, ?, ?, ?, ?, ?, ?)");
        $o->execute([1, 'paid', 47, 47, $now, $now]);
        $o->execute([1, 'pending', 47, 47, null, $now]);
        $o->execute([9, 'paid', 30, 30, $now, $now]);
        [$from, $to] = FunnelStats::range('7d');
        $s = FunnelStats::offerStats($this->pdo, 5, [1, 9, 3], $from, $to);
        $this->assertEquals(['views' => 3, 'pix' => 1, 'accepts' => 1, 'revenue' => 47.0], $s[1]);
        $this->assertEquals(['views' => 1, 'pix' => 0, 'accepts' => 1, 'revenue' => 30.0], $s[9]);
        $this->assertEquals(0, $s[3]['views']);

        $t = $this->pdo->prepare("INSERT INTO order_access_tokens (token, workspace_id, external_order_id, is_paid, raffle_campaign_ref, created_at) VALUES (?, 5, ?, ?, ?, ?)");
        $t->execute(['t1', 'P1', 1, 'EXT-10', $now]);
        $t->execute(['t2', 'P1', 1, 'EXT-10', $now]); // webhook repetido: conta uma vez
        $t->execute(['t3', 'P2', 1, '10', $now]);
        $t->execute(['t4', 'P3', 0, '10', $now]); // pedido de teste do funil (não pago): fora
        $t->execute(['t5', 'P4', 1, 'OUTRA', $now]);
        $this->assertEquals(2, FunnelStats::entryCount($this->pdo, 5, ['id' => 10, 'external_campaign_id' => 'EXT-10'], $from, $to));
        $this->assertTrue(FunnelStats::entryCount($this->pdo, 5, ['id' => 77, 'external_campaign_id' => ''], $from, $to) === null);
    }
}
