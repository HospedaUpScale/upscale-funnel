<?php

namespace App\Studio;

/**
 * Aparelhos do Estúdio de páginas (frente 7): tamanho da tela e barras do navegador simuladas.
 *
 * w × h = tela do aparelho em pontos CSS. status/top/bottom = barras que ficam por cima ou por baixo
 * da página (relógio, endereço, barra de ferramentas/navegação). A página da oferta é medida na área
 * que sobra: viewport = h − status − top − bottom (é o que o comprador vê ao abrir, sem rolar).
 * Os valores das barras são aproximados (Safari no iPhone, Chrome no Android).
 */
final class Devices
{
    public const ALL = [
        'iphone-se'      => ['label' => 'iPhone SE',      'w' => 375, 'h' => 667, 'os' => 'ios',     'status' => 20, 'top' => 0,  'bottom' => 96],
        'iphone-11'      => ['label' => 'iPhone 11',      'w' => 414, 'h' => 896, 'os' => 'ios',     'status' => 48, 'top' => 0,  'bottom' => 130],
        'iphone-15'      => ['label' => 'iPhone 15',      'w' => 393, 'h' => 852, 'os' => 'ios',     'status' => 59, 'top' => 0,  'bottom' => 130],
        'iphone-pro-max' => ['label' => 'iPhone Pro Max', 'w' => 430, 'h' => 932, 'os' => 'ios',     'status' => 59, 'top' => 0,  'bottom' => 130],
        'galaxy-a'       => ['label' => 'Galaxy A',       'w' => 360, 'h' => 780, 'os' => 'android', 'status' => 24, 'top' => 56, 'bottom' => 48],
        'moto-g'         => ['label' => 'Moto G',         'w' => 360, 'h' => 740, 'os' => 'android', 'status' => 24, 'top' => 56, 'bottom' => 48],
    ];

    public const DEFAULT = 'iphone-15';

    public static function exists(string $id): bool
    {
        return isset(self::ALL[$id]);
    }

    /** Lista para a tela: id, nome, tela e área útil da página. */
    public static function list(): array
    {
        $out = [];
        foreach (self::ALL as $id => $d) {
            $out[] = $d + ['id' => $id, 'viewport_h' => self::viewportHeight($id)];
        }
        return $out;
    }

    public static function viewportHeight(string $id): int
    {
        $d = self::ALL[$id] ?? self::ALL[self::DEFAULT];
        return $d['h'] - $d['status'] - $d['top'] - $d['bottom'];
    }

    public static function label(string $id): string
    {
        return self::ALL[$id]['label'] ?? $id;
    }
}
