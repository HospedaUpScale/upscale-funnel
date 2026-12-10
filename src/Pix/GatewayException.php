<?php
declare(strict_types=1);

namespace App\Pix;

/** Falha ao falar com um gateway de Pix real (recusa, fora do ar, resposta inválida). */
class GatewayException extends \RuntimeException
{
}
