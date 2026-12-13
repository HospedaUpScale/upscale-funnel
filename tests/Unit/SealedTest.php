<?php

namespace Tests\Unit;

use App\Support\Sealed;
use Tests\TestCase;

class SealedTest extends TestCase
{
    public function testRoundTripAndPurposesDoNotOpenEachOther(): void
    {
        $s = Sealed::seal('chave-do-bring-1234567890', 'bring-postback');
        $this->assertEquals('chave-do-bring-1234567890', Sealed::open($s, 'bring-postback'));
        $this->assertEquals(null, Sealed::open($s, 'onboarding-token'), 'Outro uso não abre.');
        $this->assertTrue(Sealed::seal('x', 'bring-postback') !== Sealed::seal('x', 'bring-postback'), 'IV novo a cada cifra.');
        $this->assertEquals(null, Sealed::open('nao-e-base64!', 'bring-postback'));
        $this->assertEquals(null, Sealed::open(base64_encode('curto'), 'bring-postback'));
        $adulterado = base64_decode($s);
        $adulterado[30] = chr(ord($adulterado[30]) ^ 1);
        $this->assertEquals(null, Sealed::open(base64_encode($adulterado), 'bring-postback'), 'GCM recusa valor alterado.');
    }

    /** Tokens já guardados pelo kit de implantação (formato de antes da extração) continuam abrindo. */
    public function testOpensTokensSealedByTheOldOnboardingCode(): void
    {
        $k = '';
        foreach (['APP_KEY', 'POSTBACK_SECRET', 'SUPER_ADMIN_TOKEN', 'DB_PASSWORD'] as $n) {
            $k = (string)\App\Support\Env::get($n, '');
            if ($k !== '') break;
        }
        if ($k === '') $k = 'upscale-local';
        $oldKey = hash('sha256', 'onboarding-token|' . $k, true);
        $iv = random_bytes(12);
        $ct = openssl_encrypt('token-antigo-abc', 'aes-256-gcm', $oldKey, OPENSSL_RAW_DATA, $iv, $tag);
        $this->assertEquals('token-antigo-abc', Sealed::open(base64_encode($iv . $tag . $ct), 'onboarding-token'));
    }

    /** Uma chave de 200 caracteres cifrada cabe na coluna da migração 0061 (VARCHAR 512). */
    public function testLongestSecretFitsTheColumn(): void
    {
        $this->assertTrue(strlen(Sealed::seal(str_repeat('a', 200), 'bring-postback')) <= 512);
        $mysql = (string)file_get_contents(__DIR__ . '/../../migrations/0061_workspace_bring_postback.mysql.sql');
        $this->assertStringContains('bring_postback_secret_sealed VARCHAR(512)', $mysql);
    }
}
