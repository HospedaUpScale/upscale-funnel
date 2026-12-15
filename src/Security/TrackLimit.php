<?php
declare(strict_types=1);

namespace App\Security;

/**
 * Limite das rotas públicas de visita (api/track.php, api/view.php): por IP e por minuto.
 * Acima do limite a rota responde igual (a página da oferta nunca quebra), mas não grava o evento:
 * evita que um robô infle as visitas do painel ou encha a tabela de eventos.
 * Padrão 120 por minuto por IP (TRACK_PER_MINUTE), folgado para vários compradores atrás do mesmo IP
 * de operadora. TRACK_PER_MINUTE=0 desliga o limite.
 */
final class TrackLimit
{
    public static function allow(string $route, ?RateLimiter $limiter = null): bool
    {
        $max = getenv('TRACK_PER_MINUTE');
        $max = $max === false || $max === '' ? 120 : (int)$max;
        if ($max <= 0) return true;
        try {
            $limiter = $limiter ?? new RateLimiter();
            $key = 'track:' . $route . ':' . ClientIp::get();
            if ($limiter->isTooManyAttempts($key, $max, 60)) return false;
            $limiter->hit($key);
        } catch (\Throwable $e) {
            // Sem como contar: deixa passar (métrica nunca atrapalha a página).
        }
        return true;
    }
}
