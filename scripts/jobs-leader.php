<?php
// upScale — Só um container roda as rotinas de fundo (deploy/jobs.sh).
// Cada volta do laço pede a posse "jobs-leader" no banco (shared_state); quem tem a posse renova, e se o
// container dono parar, outro assume depois de 3 minutos sem renovação.
// Saída 0 = este container roda as rotinas agora; 1 = outro container está rodando.
// Sem a tabela (banco antigo) ou com SHARED_STATE=file, roda sempre (comportamento de antes).

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use App\Support\SharedState;

if (!SharedState::available()) exit(0);
$owner = (int)sprintf('%u', crc32((string)(getenv('HOSTNAME') ?: gethostname()))) & 0x7fffffff;
try {
    exit(SharedState::lease('jobs-leader', $owner, 180) ? 0 : 1);
} catch (\Throwable $e) {
    exit(0);
}
