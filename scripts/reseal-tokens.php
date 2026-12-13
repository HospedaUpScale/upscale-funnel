<?php
// upScale — Recifra com a chave atual (APP_KEY) os tokens de API dos clientes guardados com uma chave antiga.
// Roda a cada start do container (deploy/start.sh). Uso manual: php scripts/reseal-tokens.php
// Ordem para desligar o SUPER_ADMIN_TOKEN: definir APP_KEY → reiniciar → conferir "ilegíveis=0" no log → tirar o token.

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

$pdo = \App\Database\Connection::make();
$r = \App\Onboarding\ClientOnboarding::resealAll($pdo);
echo gmdate('c') . sprintf(' tokens guardados=%d na chave atual=%d recifrados=%d ilegíveis=%d', $r['total'], $r['current'], $r['resealed'], $r['unreadable']) . "\n";
