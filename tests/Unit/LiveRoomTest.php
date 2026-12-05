<?php

namespace Tests\Unit;

use App\Live\LiveRoom;
use Tests\TestCase;

class LiveRoomTest extends TestCase
{
    private function offer(array $theme, float $price = 20, int $quotas = 100): array
    {
        return ['title' => 'Horário premiado', 'price' => $price, 'quota_count' => $quotas,
            'published_config' => json_encode(['title' => 'Horário premiado', 'price' => $price, 'quota_count' => $quotas, 'theme' => $theme])];
    }

    public function testFixedOfferUsesPublishedPriceAndQuotas(): void
    {
        $r = LiveRoom::priceFor($this->offer(['live_mode' => 'fixed']), 999);
        $this->assertEquals(['price' => 20.0, 'quotas' => 100], $r);
    }

    public function testQuantityOfferChargesUnitPriceTimesQuantityWithinLimits(): void
    {
        $o = $this->offer(['live_mode' => 'qty', 'live_unit_price' => 0.5, 'live_min' => 10, 'live_max' => 500, 'live_packages' => [10, 50, 5000]]);
        $this->assertEquals(['price' => 55.0, 'quotas' => 110], LiveRoom::priceFor($o, 110));
        $this->assertEquals([10, 50], LiveRoom::config($o)['packages'], 'Pacote fora do limite é descartado');
        foreach ([5, 501, 0] as $q) {
            $erro = false;
            try { LiveRoom::priceFor($o, $q); } catch (\InvalidArgumentException $e) { $erro = true; }
            $this->assertTrue($erro, "Quantidade $q deveria ser recusada");
        }
    }

    public function testVideoSourcesAreRecognized(): void
    {
        $this->assertEquals('youtube', LiveRoom::video('https://www.youtube.com/live/abc123XYZ?si=1')['type']);
        $this->assertEquals('abc123XYZ', LiveRoom::video('https://youtu.be/abc123XYZ')['id']);
        $this->assertEquals('vturb', LiveRoom::video('<script src="https://scripts.converteai.net/acc/players/pl1/v4/player.js"></script>')['type']);
        $this->assertEquals('iframe', LiveRoom::video('https://player.vimeo.com/event/123')['type']);
        $this->assertEquals('none', LiveRoom::video('javascript:alert(1)')['type']);
    }
}
