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
        foreach (['bilhete', 'turbo', 'story', 'ultima-chance', 'slot', 'holografica'] as $layout) {
            $this->assertEquals($layout, OfferTheme::fromInput(['theme' => ['layout' => $layout]], [], 'Booster', 90)['layout']);
        }
        $this->assertEquals('classico', OfferTheme::fromInput(['theme' => ['layout' => '../../hack']], [], 'Booster', 90)['layout']);
    }

    public function testLayoutTextsAreStrippedAndLimited(): void
    {
        $t = OfferTheme::fromInput(['theme' => [
            'layout' => 'bilhete',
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
