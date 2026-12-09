<?php

namespace App\Pix\QrCode;

/**
 * Gerador de QR Code conforme a ISO/IEC 18004 (modo byte, versões 1 a 40, Reed-Solomon,
 * padrões de alinhamento, informação de versão e escolha da máscara pela penalidade).
 * Sem dependências: monta a matriz e desenha um SVG.
 *
 *   QrEncoder::svg($payloadPix, 240)   → <svg …> pronto para pôr na página
 *   QrEncoder::matrix($texto)          → bool[][] (true = módulo escuro)
 *
 * Substitui, para quem quiser, o antigo SvgQrEncoder, que não calcula Reed-Solomon
 * nem os padrões de alinhamento e por isso gera códigos que os bancos não leem.
 */
class QrEncoder
{
    public const ECL_L = 0;
    public const ECL_M = 1;
    public const ECL_Q = 2;
    public const ECL_H = 3;

    private const FORMAT_BITS = [self::ECL_L => 1, self::ECL_M => 0, self::ECL_Q => 3, self::ECL_H => 2];

    private const ECC_PER_BLOCK = [
        [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    ];

    private const NUM_BLOCKS = [
        [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
        [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81],
    ];

    private int $size;
    private int $version;
    private int $ecl;
    /** @var bool[][] [y][x] */
    private array $modules = [];
    /** @var bool[][] [y][x] */
    private array $isFunction = [];

    /** SVG do QR (quadrado, com margem de 4 módulos). */
    public static function svg(string $text, int $px = 240, int $ecl = self::ECL_M, string $dark = '#05153F', string $label = 'QR Code do Pix'): string
    {
        $m = self::matrix($text, $ecl);
        $n = count($m);
        $quiet = 4;
        $total = $n + 2 * $quiet;
        $path = '';
        for ($y = 0; $y < $n; $y++) {
            $x = 0;
            while ($x < $n) {
                if (!$m[$y][$x]) { $x++; continue; }
                $start = $x;
                while ($x < $n && $m[$y][$x]) $x++;
                $path .= 'M' . ($start + $quiet) . ' ' . ($y + $quiet) . 'h' . ($x - $start) . 'v1h-' . ($x - $start) . 'z';
            }
        }
        $label = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
        $dark = preg_match('/^#[0-9A-Fa-f]{3,8}$/', $dark) ? $dark : '#000000';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $total . ' ' . $total . '" width="' . $px . '" height="' . $px . '" role="img" aria-label="' . $label . '" shape-rendering="crispEdges">'
            . '<rect width="' . $total . '" height="' . $total . '" fill="#FFFFFF"/>'
            . '<path fill="' . $dark . '" d="' . $path . '"/></svg>';
    }

    /** @return bool[][] matriz [linha][coluna], true = escuro */
    public static function matrix(string $text, int $ecl = self::ECL_M): array
    {
        if (!isset(self::FORMAT_BITS[$ecl])) throw new \InvalidArgumentException('Nível de correção inválido.');
        $data = array_values(unpack('C*', $text) ?: []);
        $len = count($data);
        for ($v = 1; $v <= 40; $v++) {
            $capBits = self::numDataCodewords($v, $ecl) * 8;
            $used = 4 + ($v < 10 ? 8 : 16) + 8 * $len;
            if ($used <= $capBits) {
                $qr = new self($v, $ecl);
                $qr->build($data);
                return $qr->modules;
            }
        }
        throw new \LengthException('Texto grande demais para um QR Code.');
    }

    private function __construct(int $version, int $ecl)
    {
        $this->version = $version;
        $this->ecl = $ecl;
        $this->size = $version * 4 + 17;
        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);
    }

    private function build(array $bytes): void
    {
        $bits = [];
        $push = function (int $val, int $n) use (&$bits): void {
            for ($i = $n - 1; $i >= 0; $i--) $bits[] = ($val >> $i) & 1;
        };
        $push(4, 4); // modo byte
        $push(count($bytes), $this->version < 10 ? 8 : 16);
        foreach ($bytes as $b) $push($b, 8);
        $cap = self::numDataCodewords($this->version, $this->ecl) * 8;
        $push(0, min(4, $cap - count($bits)));
        $push(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $cap; $pad ^= 0xEC ^ 0x11) $push($pad, 8);
        $codewords = [];
        foreach (array_chunk($bits, 8) as $chunk) {
            $v = 0;
            foreach ($chunk as $b) $v = ($v << 1) | $b;
            $codewords[] = $v;
        }

        $this->drawFunctionPatterns();
        $this->drawCodewords($this->addEccAndInterleave($codewords));

        $best = 0;
        $minPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormatBits($mask);
            $p = $this->penalty();
            if ($p < $minPenalty) { $minPenalty = $p; $best = $mask; }
            $this->applyMask($mask); // desfaz (XOR)
        }
        $this->applyMask($best);
        $this->drawFormatBits($best);
    }

    // ── Padrões fixos ──

    private function drawFunctionPatterns(): void
    {
        $s = $this->size;
        for ($i = 0; $i < $s; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        $this->drawFinder(3, 3);
        $this->drawFinder($s - 4, 3);
        $this->drawFinder(3, $s - 4);
        $pos = $this->alignmentPositions();
        $n = count($pos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) continue;
                $this->drawAlignment($pos[$i], $pos[$j]);
            }
        }
        $this->drawFormatBits(0);
        $this->drawVersion();
    }

    private function alignmentPositions(): array
    {
        if ($this->version === 1) return [];
        $num = intdiv($this->version, 7) + 2;
        $step = $this->version === 32 ? 26 : (int)(ceil(($this->version * 4 + 4) / ($num * 2 - 2)) * 2);
        $out = [6];
        for ($p = $this->size - 7; count($out) < $num; $p -= $step) array_splice($out, 1, 0, [$p]);
        return $out;
    }

    private function drawFinder(int $x, int $y): void
    {
        for ($dy = -4; $dy <= 4; $dy++) {
            for ($dx = -4; $dx <= 4; $dx++) {
                $d = max(abs($dx), abs($dy));
                $xx = $x + $dx;
                $yy = $y + $dy;
                if ($xx >= 0 && $xx < $this->size && $yy >= 0 && $yy < $this->size) $this->set($xx, $yy, $d !== 2 && $d !== 4);
            }
        }
    }

    private function drawAlignment(int $x, int $y): void
    {
        for ($dy = -2; $dy <= 2; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) $this->set($x + $dx, $y + $dy, max(abs($dx), abs($dy)) !== 1);
        }
    }

    private function drawFormatBits(int $mask): void
    {
        $data = (self::FORMAT_BITS[$this->ecl] << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $s = $this->size;
        for ($i = 0; $i <= 5; $i++) $this->set(8, $i, self::bit($bits, $i));
        $this->set(8, 7, self::bit($bits, 6));
        $this->set(8, 8, self::bit($bits, 7));
        $this->set(7, 8, self::bit($bits, 8));
        for ($i = 9; $i < 15; $i++) $this->set(14 - $i, 8, self::bit($bits, $i));
        for ($i = 0; $i < 8; $i++) $this->set($s - 1 - $i, 8, self::bit($bits, $i));
        for ($i = 8; $i < 15; $i++) $this->set(8, $s - 15 + $i, self::bit($bits, $i));
        $this->set(8, $s - 8, true); // módulo escuro fixo
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) return;
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        $bits = ($this->version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $b = self::bit($bits, $i);
            $a = $this->size - 11 + $i % 3;
            $c = intdiv($i, 3);
            $this->set($a, $c, $b);
            $this->set($c, $a, $b);
        }
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    // ── Dados ──

    private static function numRawDataModules(int $v): int
    {
        $r = (16 * $v + 128) * $v + 64;
        if ($v >= 2) {
            $n = intdiv($v, 7) + 2;
            $r -= (25 * $n - 10) * $n - 55;
            if ($v >= 7) $r -= 36;
        }
        return $r;
    }

    private static function numDataCodewords(int $v, int $ecl): int
    {
        return intdiv(self::numRawDataModules($v), 8) - self::ECC_PER_BLOCK[$ecl][$v] * self::NUM_BLOCKS[$ecl][$v];
    }

    private function addEccAndInterleave(array $data): array
    {
        $numBlocks = self::NUM_BLOCKS[$this->ecl][$this->version];
        $eccLen = self::ECC_PER_BLOCK[$this->ecl][$this->version];
        $raw = intdiv(self::numRawDataModules($this->version), 8);
        $numShort = $numBlocks - $raw % $numBlocks;
        $shortLen = intdiv($raw, $numBlocks);
        $divisor = self::rsDivisor($eccLen);
        $blocks = [];
        for ($i = 0, $k = 0; $i < $numBlocks; $i++) {
            $len = $shortLen - $eccLen + ($i < $numShort ? 0 : 1);
            $dat = array_slice($data, $k, $len);
            $k += $len;
            $ecc = self::rsRemainder($dat, $divisor);
            if ($i < $numShort) $dat[] = 0;
            $blocks[] = array_merge($dat, $ecc);
        }
        $out = [];
        $blockLen = count($blocks[0]);
        for ($i = 0; $i < $blockLen; $i++) {
            foreach ($blocks as $j => $b) {
                if ($i !== $shortLen - $eccLen || $j >= $numShort) $out[] = $b[$i];
            }
        }
        return $out;
    }

    private static function rsDivisor(int $degree): array
    {
        $r = array_fill(0, $degree, 0);
        $r[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $r[$j] = self::gfMul($r[$j], $root);
                if ($j + 1 < $degree) $r[$j] ^= $r[$j + 1];
            }
            $root = self::gfMul($root, 0x02);
        }
        return $r;
    }

    private static function rsRemainder(array $data, array $divisor): array
    {
        $r = array_fill(0, count($divisor), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($r);
            $r[] = 0;
            foreach ($divisor as $i => $d) $r[$i] ^= self::gfMul($d, $factor);
        }
        return $r;
    }

    public static function gfMul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    private function drawCodewords(array $data): void
    {
        $total = count($data) * 8;
        $i = 0;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($vert = 0; $vert < $this->size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vert : $vert;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = self::bit($data[$i >> 3], 7 - ($i & 7));
                        $i++;
                    }
                }
            }
        }
    }

    // ── Máscara ──

    public static function maskBit(int $mask, int $x, int $y): bool
    {
        return match ($mask) {
            0 => ($x + $y) % 2 === 0,
            1 => $y % 2 === 0,
            2 => $x % 3 === 0,
            3 => ($x + $y) % 3 === 0,
            4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
            5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
            6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
            default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
        };
    }

    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if (!$this->isFunction[$y][$x] && self::maskBit($mask, $x, $y)) $this->modules[$y][$x] = !$this->modules[$y][$x];
            }
        }
    }

    private function penalty(): int
    {
        $s = $this->size;
        $m = $this->modules;
        $p = 0;
        $dark = 0;
        $pat = [true, false, true, true, true, false, true];
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $s; $a++) {
                $run = 0;
                $prev = null;
                $line = [];
                for ($b = 0; $b < $s; $b++) {
                    $c = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
                    $line[] = $c;
                    if ($c === $prev) {
                        $run++;
                    } else {
                        if ($run >= 5) $p += $run - 2;
                        $run = 1;
                        $prev = $c;
                    }
                }
                if ($run >= 5) $p += $run - 2;
                // padrão parecido com o localizador, com 4 claros de um dos lados
                for ($b = 0; $b + 7 <= $s; $b++) {
                    if (array_slice($line, $b, 7) !== $pat) continue;
                    $before = $b >= 4 && !in_array(true, array_slice($line, $b - 4, 4), true);
                    $after = $b + 11 <= $s && !in_array(true, array_slice($line, $b + 7, 4), true);
                    if ($before || $after) $p += 40;
                }
            }
        }
        for ($y = 0; $y < $s; $y++) {
            for ($x = 0; $x < $s; $x++) {
                if ($m[$y][$x]) $dark++;
                if ($x + 1 < $s && $y + 1 < $s) {
                    $c = $m[$y][$x];
                    if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) $p += 3;
                }
            }
        }
        $total = $s * $s;
        $k = (int)ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        return $p + max(0, $k) * 10;
    }

    private static function bit(int $v, int $i): bool
    {
        return (($v >> $i) & 1) !== 0;
    }
}
