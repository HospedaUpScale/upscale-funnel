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

    public function testTokensSurviveSettingAppKeyAndTurningOffTheSuperToken(): void
    {
        // Preparação para desligar o SUPER_ADMIN_TOKEN (decisão do CTO): token guardado com a chave antiga
        // continua legível, passa para a APP_KEY e segue legível depois que o token fixo sai do ambiente.
        $names = ['APP_KEY', 'POSTBACK_SECRET', 'SUPER_ADMIN_TOKEN', 'DB_PASSWORD'];
        $saved = [];
        foreach ($names as $n) { $saved[$n] = getenv($n); putenv($n . '='); }
        $root = realpath(__DIR__ . '/../..');
        $db = sys_get_temp_dir() . '/upscale_onbkey_' . getmypid() . '.sqlite';
        @unlink($db);
        $env = array_merge(getenv(), ['DB_DRIVER' => 'sqlite', 'DB_SQLITE_PATH' => $db]);
        $proc = proc_open([PHP_BINARY, $root . '/scripts/migrate.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
        $p = new PDO('sqlite:' . $db);
        $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $p->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        try {
            putenv('SUPER_ADMIN_TOKEN=token-fixo-de-teste');
            $r = ClientOnboarding::create($p, ['name' => 'Chave Antiga', 'site' => 'chaveantiga.com.br']);
            $ws = $r['workspace_id'];
            $sealedOld = (string)$p->query("SELECT api_token_sealed FROM workspaces WHERE id = $ws")->fetchColumn();

            putenv('APP_KEY=app-key-de-teste-com-32-caracteres!!');
            $this->assertEquals(['total' => 1, 'current' => 0, 'resealed' => 1, 'unreadable' => 0], ClientOnboarding::resealAll($p));
            $this->assertTrue($sealedOld !== (string)$p->query("SELECT api_token_sealed FROM workspaces WHERE id = $ws")->fetchColumn(), 'Recifrado com a APP_KEY.');
            $this->assertEquals(['total' => 1, 'current' => 1, 'resealed' => 0, 'unreadable' => 0], ClientOnboarding::resealAll($p));

            putenv('SUPER_ADMIN_TOKEN=');
            $this->assertEquals($r['api_token'], ClientOnboarding::token($p, $ws), 'Sem o token fixo, o kit ainda mostra o token.');

            // Leitura pela tela também migra sozinha (sem esperar o próximo start).
            putenv('APP_KEY=');
            putenv('POSTBACK_SECRET=postback-de-teste');
            $t = ClientOnboarding::rotateToken($p, $ws);
            putenv('APP_KEY=app-key-de-teste-com-32-caracteres!!');
            $this->assertEquals($t, ClientOnboarding::token($p, $ws));
            putenv('POSTBACK_SECRET=');
            $this->assertEquals($t, ClientOnboarding::token($p, $ws), 'Já passou para a APP_KEY na leitura anterior.');
        } finally {
            foreach ($saved as $n => $v) putenv($v === false ? $n : $n . '=' . $v);
            @unlink($db);
        }
    }
}
