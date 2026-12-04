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
        foreach (['recado', 'comparativo', 'palco', 'segunda-chance', 'roleta', 'raspadinha'] as $layout) {
            $this->assertEquals($layout, OfferTheme::fromInput(['theme' => ['layout' => $layout]], [], 'Booster', 90)['layout']);
        }
        $this->assertEquals('classico', OfferTheme::fromInput(['theme' => ['layout' => '../../hack']], [], 'Booster', 90)['layout']);
    }

    public function testLayoutTextsAreStrippedAndLimited(): void
    {
        $t = OfferTheme::fromInput(['theme' => [
            'layout' => 'comparativo',
            'compare_right_value' => "<img src=x onerror=alert(1)>FORD F250\n+ R$ 20 MIL",
            'banner_title' => str_repeat('A', 500),
        ]], [], 'Booster', 90);
        $this->assertFalse(str_contains($t['compare_right_value'], '<'));
        $this->assertTrue(str_contains($t['compare_right_value'], "FORD F250\n+ R$ 20 MIL"));
        $this->assertEquals(120, mb_strlen($t['banner_title']));
    }

    public function testEveryPresetUsesOnlyKnownThemeKeys(): void
    {
        $presets = json_decode(file_get_contents(dirname(__DIR__, 2) . '/assets/experience-presets.json'), true);
        $this->assertEquals(6, count($presets));
        $known = array_keys(OfferTheme::defaults());
        foreach ($presets as $slug => $p) {
            $this->assertEquals($slug, $p['theme']['layout']);
            foreach (array_keys($p['theme']) as $key) {
                $this->assertTrue(in_array($key, $known, true), "Chave desconhecida no modelo $slug: $key");
            }
        }
    }
}
