-- Estado compartilhado entre containers (plano, fase 7): limite de acessos (RateLimiter) e marcas de
-- tempo da FastSoft (última consulta de cada Pix, pausa depois de HTTP 429). Antes ficavam em arquivos
-- no disco de cada container, então dois containers não enxergavam os mesmos limites.
-- k: chave (já com hash quando vem de IP/token). n: contagem. a: primeiro registro (unix). b: último (unix).
CREATE TABLE IF NOT EXISTS shared_state (
    k VARCHAR(100) NOT NULL PRIMARY KEY,
    n INT NOT NULL DEFAULT 0,
    a BIGINT NOT NULL DEFAULT 0,
    b BIGINT NOT NULL DEFAULT 0,
    INDEX idx_shared_state_b (b)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
