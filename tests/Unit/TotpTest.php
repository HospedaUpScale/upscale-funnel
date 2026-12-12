<?php

namespace Tests\Unit;

use App\Auth\Totp;
use Tests\TestCase;

class TotpTest extends TestCase
{
    // Vetores do RFC 6238 (SHA-1, segredo ASCII "12345678901234567890"), últimos 6 dígitos.
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testMatchesRfc6238Vectors(): void
    {
        $this->assertEquals('12345678901234567890', Totp::base32Decode(self::RFC_SECRET));
        $this->assertEquals(self::RFC_SECRET, Totp::base32Encode('12345678901234567890'));
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037'] as $t => $code) {
            $this->assertEquals($code, Totp::code(self::RFC_SECRET, Totp::step($t)), "RFC 6238 em t={$t}");
        }
    }

    public function testAcceptsOneStepOfClockDriftAndRefusesReuse(): void
    {
        $t = 1111111111;
        $now = Totp::step($t);
        $this->assertEquals($now, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $now), null, $t));
        $this->assertEquals($now - 1, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $now - 1), null, $t));
        $this->assertEquals(null, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $now - 3), null, $t), 'Código velho não vale.');
        $this->assertEquals(null, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $now), $now, $t), 'Mesmo código não vale duas vezes.');
        $this->assertEquals(null, Totp::verify(self::RFC_SECRET, '12345', null, $t));
    }

    public function testEmptySecretNeverValidates(): void
    {
        // Com chave vazia qualquer um calcularia o código: segredo inválido nunca passa.
        $this->assertEquals(null, Totp::verify('', Totp::code('', Totp::step()), null));
        $this->assertEquals(32, strlen(Totp::newSecret()));
        $this->assertStringContains('otpauth://totp/', Totp::uri(Totp::newSecret(), 'a@b.c'));
    }
}
