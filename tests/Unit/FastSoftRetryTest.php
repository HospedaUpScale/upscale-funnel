<?php

namespace Tests\Unit;

use App\Pix\FastSoftGateway;
use App\Pix\GatewayException;
use Tests\TestCase;

/** Consulta à FastSoft repete em falha passageira; criação de cobrança não repete. */
class FastSoftRetryTest extends TestCase
{
    public function testGetRetriesOnHttpZeroThenSucceeds(): void
    {
        $calls = 0;
        FastSoftGateway::$transport = function ($m, $u, $h, $j) use (&$calls) {
            $calls++;
            return $calls < 3 ? [0, ''] : [200, json_encode(['data' => ['id' => 'abc123', 'status' => 'paid']])];
        };
        $g = new FastSoftGateway(['secret_key' => 'sk_test']);
        $tx = $g->fetch('abc123');
        FastSoftGateway::$transport = null;
        $this->assertEquals(3, $calls);
        $this->assertEquals('paid', $tx['status']);
    }

    public function testGetGivesUpAfterThreeTries(): void
    {
        $calls = 0;
        FastSoftGateway::$transport = function () use (&$calls) { $calls++; throw new GatewayException('FastSoft fora do ar: timeout', 0); };
        $g = new FastSoftGateway(['secret_key' => 'sk_test']);
        try {
            $g->fetch('abc123');
            $this->assertTrue(false, 'deveria lançar');
        } catch (GatewayException $e) {
            $this->assertTrue(true);
        }
        FastSoftGateway::$transport = null;
        $this->assertEquals(3, $calls);
    }
}
