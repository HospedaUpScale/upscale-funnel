<?php

namespace Tests\Unit;

use App\Errors\ErrorCenter;
use App\Errors\Intake;
use App\Errors\Recorder;
use App\Security\RateLimiter;
use PDO;
use Tests\TestCase;

/**
 * Central de erros (frente 6): assinatura/agrupamento, mascaramento de dados pessoais,
 * limites do endpoint de eventos, escopo por cliente e limpeza de 30 dias.
 * Usa só as tabelas necessárias + a migração 0048 (não depende das migrações das outras frentes).
 */
class ErrorCenterTest extends TestCase
{
    private string $cacheDir;

    protected function setUp(): void
    {
        $this->cacheDir = sys_get_temp_dir() . '/upscale_err_test_' . uniqid();
        mkdir($this->cacheDir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheDir . '/*') ?: [] as $f) @unlink($f);
        @rmdir($this->cacheDir);
    }

    private function db(): PDO
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec("CREATE TABLE workspaces (id INTEGER PRIMARY KEY, name TEXT, type TEXT DEFAULT 'merchant');
            CREATE TABLE upsell_offers (id INTEGER PRIMARY KEY, workspace_id INTEGER, price NUMERIC DEFAULT 0, is_active INTEGER DEFAULT 1);
            CREATE TABLE orders (id INTEGER PRIMARY KEY, workspace_id INTEGER, status TEXT, total_amount NUMERIC, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            INSERT INTO workspaces (id, name) VALUES (1, 'Garagem'), (2, 'Incrível');
            INSERT INTO upsell_offers (id, workspace_id, price) VALUES (10, 1, 47), (20, 2, 30);");
        $pdo->exec((string)file_get_contents(dirname(__DIR__, 2) . '/migrations/0048_error_center.sqlite.sql'));
        return $pdo;
    }

    private function batch(array $events, string $session = 'sessao-teste-1', int $offer = 10): string
    {
        return json_encode(['v' => 1, 's' => $session, 'o' => $offer, 'u' => ['s' => 'facebook'], 'e' => $events]);
    }

    public function testSignatureIgnoresVariablePartsButSeparatesKindAndStep(): void
    {
        $a = Recorder::signature('js_error', "Cannot read properties of undefined (reading 'x') at 123", 'oferta');
        $b = Recorder::signature('js_error', "Cannot read properties of undefined (reading 'x') at 98765", 'oferta');
        $this->assertEquals($a, $b, 'Números diferentes na mensagem não criam grupo novo.');
        $c = Recorder::signature('js_error', 'Falhou https://x.com/o/abc?token=AAAA1111&nome=Ana', 'oferta');
        $d = Recorder::signature('js_error', 'Falhou https://x.com/o/def?token=BBBB2222', 'oferta');
        $this->assertEquals($c, $d, 'URL com parâmetros diferentes agrupa pelo domínio.');
        $this->assertTrue($a !== Recorder::signature('js_error', "Cannot read properties of undefined (reading 'x')", 'checkout'), 'Passo diferente = grupo diferente.');
        $this->assertTrue($a !== Recorder::signature('promise', "Cannot read properties of undefined (reading 'x')", 'oferta'), 'Tipo diferente = grupo diferente.');
    }

    public function testSameErrorGroupsAndCountsDistinctPeople(): void
    {
        $pdo = $this->db();
        $g1 = Recorder::recordError($pdo, 1, ['kind' => 'pix_timeout', 'message' => 'Tocou em comprar e o Pix não apareceu em 12 s', 'session_id' => 'pessoaA1']);
        $g2 = Recorder::recordError($pdo, 1, ['kind' => 'pix_timeout', 'message' => 'Tocou em comprar e o Pix não apareceu em 15 s', 'session_id' => 'pessoaA1']);
        $g3 = Recorder::recordError($pdo, 1, ['kind' => 'pix_timeout', 'message' => 'Tocou em comprar e o Pix não apareceu em 12 s', 'session_id' => 'pessoaB2']);
        $g4 = Recorder::recordError($pdo, 2, ['kind' => 'pix_timeout', 'message' => 'Tocou em comprar e o Pix não apareceu em 12 s', 'session_id' => 'pessoaC3']);
        $this->assertEquals($g1, $g2);
        $this->assertEquals($g1, $g3);
        $this->assertTrue($g4 !== $g1, 'Outro cliente = outro grupo.');
        $g = $pdo->query("SELECT * FROM error_groups WHERE id = $g1")->fetch();
        $this->assertEquals(3, (int)$g['occurrences']);
        $this->assertEquals(2, (int)$g['affected_people']);
        $this->assertEquals('critical', $g['severity']);
        $this->assertEquals('O comprador clica em Gerar Pix e o Pix não aparece', $g['title']);
        $this->assertEquals('checkout', $g['step']);
    }

    public function testResolvedGroupReopensButIgnoredStaysIgnored(): void
    {
        $pdo = $this->db();
        $c = new ErrorCenter($pdo);
        $g = Recorder::recordError($pdo, 1, ['kind' => 'video_error', 'message' => 'O vídeo não carregou', 'session_id' => 'p1aaaaaa']);
        $c->setStatus($g, 'resolvido');
        Recorder::recordError($pdo, 1, ['kind' => 'video_error', 'message' => 'O vídeo não carregou', 'session_id' => 'p2aaaaaa']);
        $this->assertEquals('novo', $pdo->query("SELECT status FROM error_groups WHERE id = $g")->fetchColumn(), 'Voltou a acontecer: reabre.');
        $c->setStatus($g, 'ignorado');
        Recorder::recordError($pdo, 1, ['kind' => 'video_error', 'message' => 'O vídeo não carregou', 'session_id' => 'p3aaaaaa']);
        $this->assertEquals('ignorado', $pdo->query("SELECT status FROM error_groups WHERE id = $g")->fetchColumn());
    }

    public function testPhoneCpfEmailAreMaskedBeforeSaving(): void
    {
        $txt = Recorder::mask('Cliente 123.456.789-09 tel (11) 98765-4321 ou 11987654321, ana.souza@gmail.com, cpf 12345678909, +55 21 3456-7890');
        foreach (['123.456.789-09', '98765-4321', '11987654321', 'ana.souza', '12345678909', '3456-7890'] as $raw) {
            $this->assertFalse(str_contains($txt, $raw), "Dado pessoal '$raw' não pode sobrar: $txt");
        }
        $this->assertStringContains('gmail.com', $txt);

        $pdo = $this->db();
        Recorder::recordError($pdo, 1, ['kind' => 'pix_error', 'session_id' => 'sessmask1',
            'message' => 'Falha para 529.982.247-25 em https://site.com/o/oferta?token=abcdef123456&telefone=11999998888&utm_source=fb',
            'detail' => ['phone' => '11999998888', 'nested' => ['cpf' => '52998224725', 'obs' => 'ligar 11 99999-8888'], 'token' => 'segredo']]);
        $row = $pdo->query('SELECT detail FROM error_events')->fetchColumn();
        $grp = $pdo->query('SELECT message FROM error_groups')->fetchColumn();
        foreach ([$row, $grp] as $saved) {
            foreach (['529.982.247-25', '52998224725', '11999998888', '99999-8888', 'abcdef123456', 'segredo'] as $raw) {
                $this->assertFalse(str_contains((string)$saved, $raw), "Gravado sem máscara: $raw em $saved");
            }
        }
        $this->assertStringContains('utm_source=fb', (string)$row, 'UTM continua (não é dado pessoal).');
    }

    public function testIntakeRecordsErrorAndJourneyOnlyForKnownOffer(): void
    {
        $pdo = $this->db();
        $rl = new RateLimiter($this->cacheDir);
        $ua = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_2 like Mac OS X) AppleWebKit/605.1.15 Instagram 300.0';
        $r = Intake::handle($pdo, $this->batch([
            ['k' => 'journey', 'n' => 'view', 'a' => 30000],
            ['k' => 'journey', 'n' => 'cta_click', 'a' => 13000],
            ['k' => 'error', 'n' => 'pix_timeout', 'm' => 'Tocou em comprar e o Pix não apareceu em 12 s', 'a' => 1000],
            ['k' => 'error', 'n' => 'webhook_refused', 'm' => 'falso'],   // tipo do servidor: navegador não pode criar
            ['k' => 'journey', 'n' => 'hack'],
        ]), '1.2.3.4', $ua, $rl);
        $this->assertEquals(3, $r['accepted']);
        $ev = $pdo->query("SELECT * FROM error_events WHERE kind = 'error'")->fetch();
        $this->assertEquals(1, (int)$ev['workspace_id'], 'Cliente vem da oferta, não do navegador.');
        $this->assertEquals('celular', $ev['device']);
        $this->assertEquals('Instagram', $ev['browser']);
        $this->assertEquals('iOS 17', $ev['os']);
        $this->assertEquals('facebook', $ev['utm_source']);

        $this->assertEquals('offer', Intake::handle($pdo, $this->batch([['k' => 'error', 'n' => 'js_error', 'm' => 'x']], 'sessao-teste-2', 999), '1.2.3.4', $ua, $rl)['reason']);
        $this->assertEquals('format', Intake::handle($pdo, 'não é json', '1.2.3.4', $ua, $rl)['reason']);
        $this->assertEquals('size', Intake::handle($pdo, str_repeat('a', Intake::MAX_BYTES + 1), '1.2.3.4', $ua, $rl)['reason']);
        $this->assertEquals('session', Intake::handle($pdo, $this->batch([], 'x'), '1.2.3.4', $ua, $rl)['reason']);

        // Linha do tempo da pessoa: jornada + erro, em ordem.
        $center = new ErrorCenter($pdo);
        $g = $center->find((int)$ev['group_id'], [1]);
        $tl = $center->timeline($g, 'sessao-teste-1');
        $this->assertEquals(['view', 'cta_click', 'pix_timeout'], array_map(fn($e) => $e['event'], $tl['events']));
        $this->assertTrue($tl['events'][2]['is_this_error']);
    }

    public function testIntakeLimitsPerSessionAndPerIp(): void
    {
        $pdo = $this->db();
        $rl = new RateLimiter($this->cacheDir);
        $ok = 0;
        for ($i = 0; $i < Intake::SESSION_LIMIT + 5; $i++) {
            $r = Intake::handle($pdo, $this->batch([['k' => 'error', 'n' => 'js_error', 'm' => 'erro ' . $i]], 'sessao-limite'), '9.9.9.' . ($i % 200), 'UA', $rl);
            if ($r['reason'] === 'ok') $ok++;
            else $this->assertEquals('limit_session', $r['reason']);
        }
        $this->assertEquals(Intake::SESSION_LIMIT, $ok, 'Sessão passa do limite e para de gravar.');

        $blockedIp = false;
        for ($i = 0; $i < Intake::IP_LIMIT + 3; $i++) {
            $r = Intake::handle($pdo, $this->batch([['k' => 'journey', 'n' => 'view']], 'sessao-ip-' . $i), '5.5.5.5', 'UA', $rl);
            if ($r['reason'] === 'limit_ip') $blockedIp = true;
        }
        $this->assertTrue($blockedIp, 'Mesmo IP com muitas sessões é limitado.');
        $n = (int)$pdo->query("SELECT COUNT(*) FROM error_events WHERE session_id LIKE 'sessao-ip-%'")->fetchColumn();
        $this->assertEquals(Intake::IP_LIMIT, $n);
    }

    public function testScopeHidesOtherClientsAndValueAtRiskUsesAverageTicket(): void
    {
        $pdo = $this->db();
        $pdo->exec("INSERT INTO orders (workspace_id, status, total_amount) VALUES (1, 'paid', 40), (1, 'paid', 60), (1, 'pending', 1000)");
        $g1 = Recorder::recordError($pdo, 1, ['kind' => 'pix_error', 'message' => 'x', 'session_id' => 'aaaaaaaa1']);
        Recorder::recordError($pdo, 1, ['kind' => 'pix_error', 'message' => 'x', 'session_id' => 'aaaaaaaa2']);
        $g2 = Recorder::recordError($pdo, 2, ['kind' => 'js_error', 'message' => 'y', 'session_id' => 'bbbbbbbb1']);
        Recorder::server($pdo, null, 'webhook_refused', 'Token inválido');
        $c = new ErrorCenter($pdo);

        $mine = $c->list([1]);
        $this->assertEquals([$g1], array_map(fn($g) => $g['id'], $mine['groups']));
        $this->assertTrue($c->find($g2, [1]) === null, 'Cliente não abre erro de outro cliente.');
        $this->assertEquals(3, count($c->list(null)['groups']), 'Super admin vê todos, inclusive sem cliente.');

        $d = $c->detail($c->find($g1, null));
        $this->assertEquals(50.0, $d['average_ticket']);
        $this->assertEquals(100.0, $d['value_at_risk'], '2 pessoas x ticket médio R$ 50.');
        $this->assertEquals(2, $mine['summary']['people']);
    }

    public function testCleanupDeletesOldEventsAndKeepsGroups(): void
    {
        $pdo = $this->db();
        $old = gmdate('Y-m-d H:i:s', time() - 31 * 86400);
        $g = Recorder::recordError($pdo, 1, ['kind' => 'js_error', 'message' => 'velho', 'session_id' => 'old11111', 'at' => $old]);
        Recorder::recordError($pdo, 1, ['kind' => 'js_error', 'message' => 'velho', 'session_id' => 'new11111']);
        Recorder::recordJourney($pdo, 1, ['event' => 'view', 'session_id' => 'old11111', 'at' => $old]);
        $this->assertEquals(2, Recorder::cleanup($pdo, 30));
        $this->assertEquals(1, (int)$pdo->query('SELECT COUNT(*) FROM error_events')->fetchColumn());
        $grp = $pdo->query("SELECT occurrences, affected_people FROM error_groups WHERE id = $g")->fetch();
        $this->assertEquals(2, (int)$grp['occurrences'], 'Grupo mantém a contagem.');
        $this->assertEquals(2, (int)$grp['affected_people']);
    }
}
