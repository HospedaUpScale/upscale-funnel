<?php

namespace Tests\Unit;

use App\Studio\DeviceChecks;
use App\Studio\Devices;
use App\Studio\Draft;
use App\Studio\Optimizer;
use Tests\TestCase;

/** Frente 7 — regras do Estúdio de páginas (sem banco). */
class StudioRulesTest extends TestCase
{
    public function testDevicesHaveTheSixPhones(): void
    {
        $this->assertEquals(['iphone-se', 'iphone-11', 'iphone-15', 'iphone-pro-max', 'galaxy-a', 'moto-g'], array_keys(Devices::ALL));
        $this->assertEquals([375, 667], [Devices::ALL['iphone-se']['w'], Devices::ALL['iphone-se']['h']]);
        $this->assertEquals([360, 740], [Devices::ALL['moto-g']['w'], Devices::ALL['moto-g']['h']]);
        $this->assertTrue(Devices::viewportHeight('iphone-15') < 852);
    }

    public function testShortTitleKeepsFirstAndLastWord(): void
    {
        $this->assertEquals('Booster 200X', Optimizer::shortTitle('Booster Ouro Premium 200X'));
        $this->assertEquals('Booster 110X', Optimizer::shortTitle('Booster 110X'));
        $this->assertEquals('200X', Optimizer::shortTitle('Superbooster Extraordinario 200X'));
        $this->assertEquals('Megapromocional', Optimizer::shortTitle('Megapromocional'));
    }

    public function testNoSuggestionsWhenEverythingFits(): void
    {
        $r = Optimizer::suggest(['lx_booster_title' => 'Booster 110X', 'cta_label' => 'Ativar por {preco}'], 'Booster 110X',
            [['device' => 'iphone-15', 'metrics' => ['cta_hidden_px' => 0, 'title_lines' => 1]]]);
        $this->assertEquals([], $r['suggestions']);
    }

    public function testLongCtaIsShortenedKeepingPrice(): void
    {
        $r = Optimizer::suggest(['cta_label' => 'Quero ativar agora mesmo meu booster especial por {preco}'], 'X', []);
        $cta = array_values(array_filter($r['suggestions'], fn($s) => $s['id'] === 'cta'))[0];
        $this->assertEquals('Ativar por {preco}', $cta['changes'][0]['after']);
    }

    public function testCleanRejectsUnknownDevicesAndRaisesStatus(): void
    {
        $ok = false;
        try { DeviceChecks::clean([['device' => 'x', 'status' => 'ok']]); } catch (\InvalidArgumentException $e) { $ok = true; }
        $this->assertTrue($ok, 'Aparelho desconhecido é recusado.');
        $c = DeviceChecks::clean([['device' => 'moto-g', 'status' => 'ok', 'reasons' => [['level' => 'att', 'text' => '<b>Moto G</b>: letra pequena']]]]);
        $this->assertEquals('att', $c[0]['status']);
        $this->assertEquals('Moto G: letra pequena', $c[0]['reasons'][0]['text']);
        $this->assertEquals('bad', DeviceChecks::worst(['ok', 'bad', 'att']));
    }

    public function testDraftPickIgnoresKeysOutsideTheStudio(): void
    {
        $p = Draft::pick(['lx_booster_title' => 'A', 'video_src' => 'x', 'price' => 1, 'wheel_segments' => []]);
        $this->assertEquals(['lx_booster_title' => 'A'], $p);
    }
}
