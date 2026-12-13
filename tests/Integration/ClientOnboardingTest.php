<?php

namespace Tests\Integration;

use App\Billing\Billing;
use App\Onboarding\ClientOnboarding;
use App\Partners\Partners;
use PDO;
use Tests\TestCase;

/** Implantar cliente: tudo criado numa chamada e kit com mensagem para a rifa. */
class ClientOnboardingTest extends TestCase
{
    public function testCreateBuildsEverythingAndKit(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_onb_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        $p = new PDO('sqlite:' . $db);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $partner = Partners::create($p, ['name' => 'Sorteamos', 'pct' => 15, 'base' => 'agency_revenue']);
        $pid = (int)($partner['id'] ?? $partner['partner_id']);

        $r = ClientOnboarding::create($p, ['name' => 'Betinho do Grau', 'platform' => 'sorteamos', 'site' => 'https://www.BetinhoDoGrau.com.br/',
            'commission_pct' => '25', 'collection_method' => 'split', 'billing_cycle' => 'daily', 'partner_id' => $pid]);
        $ws = $r['workspace_id'];
        $this->assertEquals('oferta.betinhodograu.com.br', $r['offer_domain']);
        $this->assertEquals(hash('sha256', $r['api_token']), $p->query("SELECT api_token_hash FROM workspaces WHERE id = $ws")->fetchColumn());
        $acc = Billing::account($p, $ws);
        $this->assertEquals(25.0, (float)$acc['commission_pct']);
        $this->assertEquals('split', $acc['collection_method']);
        $this->assertEquals(1, (int)$p->query("SELECT COUNT(*) FROM partner_clients WHERE workspace_id = $ws AND partner_id = $pid")->fetchColumn());
        $this->assertEquals('camp_default', $p->query("SELECT external_campaign_id FROM campaigns WHERE workspace_id = $ws")->fetchColumn());

        $k = ClientOnboarding::kit($p, $ws, false);
        $this->assertEquals($r['api_token'], $k['api_token'], 'kit mostra o token de novo');
        $this->assertTrue(str_contains($k['message'], 'Nome: oferta'));
        $this->assertTrue(str_contains($k['message'], 'Valor: upscalefunnel.site'));
        $this->assertTrue(!str_contains($k['message'], $r['api_token']), 'token não vai na mensagem para a plataforma');
        $this->assertEquals($r['api_token'], $k['integration'][0]['value']);
        $this->assertEquals((string)$k['campaign_id'], $k['integration'][1]['value']);
        $this->assertEquals('Sorteamos', $k['partner']['name']);
        $this->assertEquals(6, $k['total']);

        // Domínio repetido não cria outro cliente
        try {
            ClientOnboarding::create($p, ['name' => 'Outro', 'site' => 'betinhodograu.com.br']);
            $this->assertTrue(false, 'deveria recusar domínio repetido');
        } catch (\DomainException $e) {
            $this->assertTrue(true);
        }
        $t2 = ClientOnboarding::rotateToken($p, $ws);
        $this->assertEquals($t2, ClientOnboarding::token($p, $ws));
        @unlink($db);
    }
}
