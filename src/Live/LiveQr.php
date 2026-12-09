<?php

namespace App\Live;

/**
 * QR Code do link da sala (modo byte, correção M), gerado aqui mesmo, sem serviço externo.
 * Implementação do padrão ISO/IEC 18004 baseada no gerador de referência de Project Nayuki (MIT).
 */
final class LiveQr
{
    private const ECC = [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28];
    private const BLOCKS = [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49];

    private int $size = 0;
    /** @var array<int, array<int, bool>> */
    private array $mod = [];
    /** @var array<int, array<int, bool>> */
    private array $fn = [];

    /** SVG pronto (escuro = currentColor, fundo transparente). */
    public static function svg(string $text, int $border = 2): string
    {
        $m = self::matrix($text);
        $n = count($m);
        $d = '';
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($m[$y][$x]) $d .= 'M' . ($x + $border) . ',' . ($y + $border) . 'h1v1h-1z';
            }
        }
        $s = $n + $border * 2;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $s . ' ' . $s . '" shape-rendering="crispEdges" role="img" aria-label="QR Code do link da sala"><path fill="currentColor" d="' . $d . '"/></svg>';
    }

    /** @return array<int, array<int, bool>> matriz [y][x] */
    public static function matrix(string $text): array
    {
        $data = array_values(unpack('C*', $text) ?: []);
        for ($ver = 1; $ver <= 40; $ver++) {
            $cap = self::dataCodewords($ver) * 8;
            $used = 4 + ($ver <= 9 ? 8 : 16) + count($data) * 8;
            if ($used <= $cap) break;
        }
        if ($ver > 40) throw new \InvalidArgumentException('Texto longo demais para o QR Code.');
        $q = new self();
        return $q->build($ver, $data);
    }

    private static function rawModules(int $ver): int
    {
        $r = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $na = intdiv($ver, 7) + 2;
            $r -= (25 * $na - 10) * $na - 55;
            if ($ver >= 7) $r -= 36;
        }
        return $r;
    }

    private static function dataCodewords(int $ver): int
    {
        return intdiv(self::rawModules($ver), 8) - self::ECC[$ver] * self::BLOCKS[$ver];
    }

    private function build(int $ver, array $data): array
    {
        // Bits: modo byte, tamanho, dados, terminador e enchimento
        $bits = [];
        $put = function (int $val, int $len) use (&$bits) { for ($i = $len - 1; $i >= 0; $i--) $bits[] = ($val >> $i) & 1; };
        $put(4, 4);
        $put(count($data), $ver <= 9 ? 8 : 16);
        foreach ($data as $b) $put($b, 8);
        $cap = self::dataCodewords($ver) * 8;
        $put(0, min(4, $cap - count($bits)));
        $put(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $cap; $pad ^= 0xEC ^ 0x11) $put($pad, 8);
        $words = [];
        foreach (array_chunk($bits, 8) as $c) { $v = 0; foreach ($c as $bit) $v = ($v << 1) | $bit; $words[] = $v; }

        $this->size = $ver * 4 + 17;
        $this->mod = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->fn = $this->mod;
        $this->functionPatterns($ver);
        $this->codewords($this->eccInterleave($ver, $words));

        // Escolhe a máscara de menor penalidade
        $best = 0; $bestScore = PHP_INT_MAX; $base = $this->mod;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->mod = $base;
            $this->applyMask($mask);
            $this->formatBits($mask);
            $score = $this->penalty();
            if ($score < $bestScore) { $best = $mask; $bestScore = $score; }
        }
        $this->mod = $base;
        $this->applyMask($best);
        $this->formatBits($best);
        return $this->mod;
    }

    private function set(int $x, int $y, bool $dark): void
    {
        $this->mod[$y][$x] = $dark;
        $this->fn[$y][$x] = true;
    }

    private function functionPatterns(int $ver): void
    {
        $n = $this->size;
        for ($i = 0; $i < $n; $i++) { $this->set(6, $i, $i % 2 === 0); $this->set($i, 6, $i % 2 === 0); }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
                $x = $cx + $dx; $y = $cy + $dy;
                if ($x < 0 || $y < 0 || $x >= $n || $y >= $n) continue;
                $dist = max(abs($dx), abs($dy));
                $this->set($x, $y, $dist !== 2 && $dist !== 4);
            }
        }
        $pos = $this->alignmentPositions($ver);
        $na = count($pos);
        for ($i = 0; $i < $na; $i++) for ($j = 0; $j < $na; $j++) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) continue;
            for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++) $this->set($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
        }
        $this->formatBits(0);
        if ($ver >= 7) {
            $rem = $ver;
            for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            $bits = ($ver << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $n - 11 + $i % 3; $b = intdiv($i, 3);
                $this->set($a, $b, $bit); $this->set($b, $a, $bit);
            }
        }
    }

    private function alignmentPositions(int $ver): array
    {
        if ($ver === 1) return [];
        $na = intdiv($ver, 7) + 2;
        $step = $ver === 32 ? 26 : (int)ceil(($ver * 4 + 4) / ($na * 2 - 2)) * 2;
        $r = [6];
        for ($p = $this->size - 7; count($r) < $na; $p -= $step) array_splice($r, 1, 0, [$p]);
        return $r;
    }

    private function formatBits(int $mask): void
    {
        $data = (0 << 3) | $mask; // correção M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $g = fn($i) => (($bits >> $i) & 1) === 1;
        $n = $this->size;
        for ($i = 0; $i <= 5; $i++) $this->set(8, $i, $g($i));
        $this->set(8, 7, $g(6)); $this->set(8, 8, $g(7)); $this->set(7, 8, $g(8));
        for ($i = 9; $i < 15; $i++) $this->set(14 - $i, 8, $g($i));
        for ($i = 0; $i < 8; $i++) $this->set($n - 1 - $i, 8, $g($i));
        for ($i = 8; $i < 15; $i++) $this->set(8, $n - 15 + $i, $g($i));
        $this->set(8, $n - 8, true);
    }

    private static function gfMul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) { $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF; $z ^= (($y >> $i) & 1) * $x; }
        return $z;
    }

    private function eccInterleave(int $ver, array $data): array
    {
        $nb = self::BLOCKS[$ver]; $ecl = self::ECC[$ver];
        $raw = intdiv(self::rawModules($ver), 8);
        $short = $nb - $raw % $nb; $shortLen = intdiv($raw, $nb);
        // Divisor de Reed-Solomon
        $div = array_fill(0, $ecl, 0); $div[$ecl - 1] = 1; $root = 1;
        for ($i = 0; $i < $ecl; $i++) {
            for ($j = 0; $j < $ecl; $j++) { $div[$j] = self::gfMul($div[$j], $root); if ($j + 1 < $ecl) $div[$j] ^= $div[$j + 1]; }
            $root = self::gfMul($root, 0x02);
        }
        $blocks = []; $k = 0;
        for ($i = 0; $i < $nb; $i++) {
            $len = $shortLen - $ecl + ($i < $short ? 0 : 1);
            $dat = array_slice($data, $k, $len); $k += $len;
            $rem = array_fill(0, $ecl, 0);
            foreach ($dat as $b) {
                $f = $b ^ array_shift($rem); $rem[] = 0;
                for ($j = 0; $j < $ecl; $j++) $rem[$j] ^= self::gfMul($div[$j], $f);
            }
            if ($i < $short) $dat[] = 0;
            $blocks[] = array_merge($dat, $rem);
        }
        $out = [];
        $bl = count($blocks[0]);
        for ($i = 0; $i < $bl; $i++) for ($j = 0; $j < $nb; $j++) {
            if ($i !== $shortLen - $ecl || $j >= $short) $out[] = $blocks[$j][$i];
        }
        return $out;
    }

    private function codewords(array $data): void
    {
        $n = $this->size; $i = 0; $total = count($data) * 8;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) $right = 5;
            for ($v = 0; $v < $n; $v++) for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $up = (($right + 1) & 2) === 0;
                $y = $up ? $n - 1 - $v : $v;
                if (!$this->fn[$y][$x] && $i < $total) {
                    $this->mod[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                    $i++;
                }
            }
        }
    }

    private function applyMask(int $m): void
    {
        $n = $this->size;
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
            if ($this->fn[$y][$x]) continue;
            $inv = match ($m) {
                0 => ($x + $y) % 2 === 0,
                1 => $y % 2 === 0,
                2 => $x % 3 === 0,
                3 => ($x + $y) % 3 === 0,
                4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
                6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
                default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
            };
            if ($inv) $this->mod[$y][$x] = !$this->mod[$y][$x];
        }
    }

    /** Penalidade simplificada (sequências, blocos 2x2 e equilíbrio claro/escuro). */
    private function penalty(): int
    {
        $n = $this->size; $p = 0; $dark = 0;
        for ($a = 0; $a < $n; $a++) {
            $runR = 1; $runC = 1;
            for ($b = 0; $b < $n; $b++) {
                if ($this->mod[$a][$b]) $dark++;
                if ($b > 0) {
                    if ($this->mod[$a][$b] === $this->mod[$a][$b - 1]) { $runR++; if ($runR === 5) $p += 3; elseif ($runR > 5) $p++; } else $runR = 1;
                    if ($this->mod[$b][$a] === $this->mod[$b - 1][$a]) { $runC++; if ($runC === 5) $p += 3; elseif ($runC > 5) $p++; } else $runC = 1;
                }
                if ($a > 0 && $b > 0) {
                    $c = $this->mod[$a][$b];
                    if ($c === $this->mod[$a - 1][$b] && $c === $this->mod[$a][$b - 1] && $c === $this->mod[$a - 1][$b - 1]) $p += 3;
                }
            }
        }
        $total = $n * $n;
        $p += max(0, intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1) * 10;
        return $p;
    }
}
