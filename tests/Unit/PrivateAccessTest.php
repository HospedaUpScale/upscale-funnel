<?php

namespace Tests\Unit;

use App\Support\PrivateAccess;
use Tests\TestCase;

class PrivateAccessTest extends TestCase
{
    public function testParentSiteOfClientSubdomain(): void
    {
        $this->assertEquals('https://rifadocliente.com.br/', PrivateAccess::parentSite('oferta.rifadocliente.com.br'));
        $this->assertEquals('https://upscalebrasil.com/', PrivateAccess::parentSite('garagem.upscalebrasil.com'));
        $this->assertTrue(PrivateAccess::parentSite('rifadocliente.com.br') === null, 'Sem nível acima além do sufixo público');
        $this->assertTrue(PrivateAccess::parentSite('cliente.com') === null);
    }

    public function testPreviewSignatureIsPathBoundAndExpires(): void
    {
        $cfg = ['super_admin_token' => 'abc', 'postback_secret' => 'def'];
        $sig = PrivateAccess::previewSignature($cfg, '/o/booster');
        $this->assertTrue(PrivateAccess::validPreview($cfg, '/o/booster', $sig));
        $this->assertTrue(PrivateAccess::validPreview($cfg, '/o/booster/', $sig), 'Barra final não muda o caminho');
        $this->assertTrue(!PrivateAccess::validPreview($cfg, '/o/outra', $sig), 'Assinatura de outra página não vale');
        $velha = PrivateAccess::previewSignature($cfg, '/o/booster', gmdate('Y-m-d', time() - 3 * 86400));
        $this->assertTrue(!PrivateAccess::validPreview($cfg, '/o/booster', $velha), 'Link de 3 dias atrás expirou');
        $this->assertTrue(!PrivateAccess::validPreview(['super_admin_token' => 'x'], '/o/booster', $sig), 'Outro segredo não vale');
    }

    public function testPreviewUrlOnlySignsOfferAndLivePages(): void
    {
        $cfg = ['super_admin_token' => 'abc'];
        $this->assertStringContains('/o/booster?preview=', PrivateAccess::previewUrl($cfg, 'https://oferta.x.com.br/o/booster'));
        $this->assertStringContains('/l/sala?preview=', PrivateAccess::previewUrl($cfg, 'https://oferta.x.com.br/l/sala'));
        $this->assertEquals('https://x.com/f/landing', PrivateAccess::previewUrl($cfg, 'https://x.com/f/landing'));
    }

    public function testSystemHostIsNeverRestricted(): void
    {
        $cfg = ['base_domain' => 'upscalebrasil.com'];
        $this->assertTrue(PrivateAccess::isSystemHost('upscalefunnel.site', $cfg));
        $this->assertTrue(PrivateAccess::isSystemHost('upscalebrasil.com', $cfg));
        $this->assertTrue(!PrivateAccess::isSystemHost('garagem.upscalebrasil.com', $cfg), 'Subdomínio de cliente continua restrito');
    }
}
