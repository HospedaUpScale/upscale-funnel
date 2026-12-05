<?php

namespace Tests\Unit;

use App\Support\OfferTheme;
use Tests\TestCase;

class OfferLayoutTest extends TestCase
{
    public function testDefaultLayoutIsClassicoAndOldOffersStayUnchanged(): void
    {
        $theme = OfferTheme::merge([]);
        $this->assertEquals('classico', $theme['layout']);
        $this->assertEquals('classico', OfferTheme::merge(['mechanic' => 'wheel'])['layout']);
    }

    public function testAcceptsKnownLayoutsAndRejectsUnknown(): void
    {
        foreach (['vsl', 'stories', 'roleta', 'raspadinha', 'downsell'] as $layout) {
            $this->assertEquals($layout, OfferTheme::fromInput(['theme' => ['layout' => $layout]], [], 'Booster', 90)['layout']);
        }
        // Nomes da primeira versão dos modelos viram os atuais.
        $this->assertEquals('vsl', OfferTheme::fromInput(['theme' => ['layout' => 'turbo']], [], 'Booster', 90)['layout']);
        $this->assertEquals('roleta', OfferTheme::fromInput(['theme' => ['layout' => 'slot']], [], 'Booster', 90)['layout']);
        $this->assertEquals('classico', OfferTheme::fromInput(['theme' => ['layout' => '../../hack']], [], 'Booster', 90)['layout']);
    }

    public function testLayoutTextsAreStrippedAndLimited(): void
    {
        $t = OfferTheme::fromInput(['theme' => [
            'layout' => 'vsl',
            'ticket_label' => "<img src=x onerror=alert(1)>Bilhete extra",
            'chance_boost_label' => str_repeat('A', 500),
        ]], [], 'Booster', 90);
        $this->assertFalse(str_contains($t['ticket_label'], '<'));
        $this->assertEquals('Bilhete extra', $t['ticket_label']);
        $this->assertEquals(120, mb_strlen($t['chance_boost_label']));
    }

    public function testEveryPresetUsesOnlyKnownThemeKeys(): void
    {
        $presets = json_decode(file_get_contents(dirname(__DIR__, 2) . '/assets/experience-presets.json'), true);
        $this->assertEquals(5, count($presets));
        $known = array_keys(OfferTheme::defaults());
        foreach ($presets as $slug => $p) {
            $this->assertEquals($slug, $p['theme']['layout']);
            foreach (array_keys($p['theme']) as $key) {
                $this->assertTrue(in_array($key, $known, true), "Chave desconhecida no modelo $slug: $key");
            }
        }
    }

    public function testBackgroundButtonAndUnlockAreWhitelisted(): void
    {
        $t = OfferTheme::fromInput(['theme' => ['layout' => 'roleta', 'lx_fundo' => 'roxo', 'lx_botao' => 'pulso', 'lx_unlock_seconds' => 15]], [], 'Booster', 90);
        $this->assertEquals(['roxo', 'pulso', 15], [$t['lx_fundo'], $t['lx_botao'], $t['lx_unlock_seconds']]);
        $t = OfferTheme::fromInput(['theme' => ['lx_fundo' => 'url(x)', 'lx_botao' => '<b>', 'lx_unlock_seconds' => 9999, 'lx_marquee' => '<script>x</script>A|B']], [], 'Booster', 90);
        $this->assertEquals(['', 'brilho', 180], [$t['lx_fundo'], $t['lx_botao'], $t['lx_unlock_seconds']]);
        $this->assertFalse(str_contains($t['lx_marquee'], '<'));
        $this->assertEquals(0, OfferTheme::fromInput(['theme' => ['lx_unlock_seconds' => -5]], [], 'Booster', 90)['lx_unlock_seconds']);
    }
}
