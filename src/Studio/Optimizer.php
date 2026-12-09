<?php

namespace App\Studio;

use App\Support\OfferTheme;

/**
 * Botão "Otimizar" do Estúdio: regras fixas (sem IA) a partir do que a checagem mediu.
 * Só sugere mudanças em chaves que já existem no OfferTheme. Nada é gravado aqui:
 * a tela mostra antes/depois, aplica no rascunho e quem publica é a pessoa.
 */
final class Optimizer
{
    /** Limites da regra de altura do vídeo (só vale se o OfferTheme tiver a chave lx_video_height). */
    public const VIDEO_HEIGHT_KEY = 'lx_video_height';
    public const VIDEO_HEIGHT_MIN = 40;
    public const TITLE_MAX = 14;
    public const CTA_MAX = 28;

    /**
     * @param array  $theme      tema do rascunho (chaves do OfferTheme)
     * @param string $offerTitle nome da oferta (usado quando o título do card está vazio)
     * @param array  $results    resultados da checagem: [{device, status, metrics: {...}}]
     */
    public static function suggest(array $theme, string $offerTitle, array $results): array
    {
        $theme = OfferTheme::merge($theme);
        $m = self::aggregate($results);
        $out = [];
        $problem = $m['hidden_px'] > 0;
        $worst = $m['worst_device'] ? Devices::label($m['worst_device']) : '';

        // 1. Diminuir a altura do vídeo (dentro do limite) — só quando o tema tiver essa chave.
        $defaults = OfferTheme::defaults();
        if ($problem && array_key_exists(self::VIDEO_HEIGHT_KEY, $defaults)) {
            $cur = (int)($theme[self::VIDEO_HEIGHT_KEY] ?? $defaults[self::VIDEO_HEIGHT_KEY]);
            $to = max(self::VIDEO_HEIGHT_MIN, $cur - (int)ceil($m['hidden_px'] / 8));
            if ($to < $cur) {
                $out[] = self::rule('video_height', 'Diminuir a altura do vídeo', 'O botão fica ' . $m['hidden_px'] . ' px abaixo da tela no ' . $worst . '.',
                    [self::change(self::VIDEO_HEIGHT_KEY, 'Altura do vídeo', $cur, $to)], $m['hidden_px']);
            }
        }

        // 2. Subir o vídeo: mostra a parte de cima (rosto) quando o card cobre o vídeo.
        $pos = (int)($theme['lx_video_pos'] ?? 50);
        if (($m['video_covers'] || $m['overlap'] >= 0.3) && $pos > 15) {
            $to = max(0, $pos - 30);
            $out[] = self::rule('video_up', 'Subir o vídeo', 'O card fica por cima de ' . (int)round($m['overlap'] * 100) . '% do vídeo: mostrar a parte de cima deixa o rosto à vista.',
                [self::change('lx_video_pos', 'Posição do vídeo', $pos, $to)], 0);
        }

        // 3. Reduzir o título do card.
        $title = trim((string)($theme['lx_booster_title'] ?? ''));
        $shown = $title !== '' ? $title : trim($offerTitle);
        if ($shown !== '' && ($m['title_overflow'] || $m['title_lines'] > 1 || ($problem && mb_strlen($shown) > self::TITLE_MAX))) {
            $short = self::shortTitle($shown);
            if ($short !== '' && $short !== $shown) {
                $why = $m['title_overflow'] ? 'O título sai da caixa do card.' : ($m['title_lines'] > 1 ? 'O título quebra em ' . $m['title_lines'] . ' linhas.' : 'Título mais curto ocupa menos espaço.');
                $out[] = self::rule('title', 'Reduzir o título do card', $why,
                    [self::change('lx_booster_title', 'Título do card', $shown, $short)], $m['title_lines'] > 1 ? 40 : 0);
            }
        }

        // 4. Esconder a frase secundária (linha da chance) quando o botão não cabe.
        $chance = (string)($theme['lx_booster_chance'] ?? '');
        if ($problem && trim($chance) !== '') {
            $out[] = self::rule('hide_chance', 'Esconder a frase secundária', 'Libera cerca de 36 px para o botão subir.',
                [self::change('lx_booster_chance', 'Frase da chance', $chance, '')], 36);
        }

        // 5. Encurtar o texto do botão quando ele não cabe.
        $cta = trim((string)($theme['cta_label'] ?? ''));
        if ($cta !== '' && ($m['cta_overflow'] || mb_strlen(self::withoutPrice($cta)) > self::CTA_MAX)) {
            $to = stripos($cta, '{preco}') !== false ? 'Ativar por {preco}' : 'Ativar agora';
            if ($to !== $cta) {
                $out[] = self::rule('cta', 'Encurtar o texto do botão', $m['cta_overflow'] ? 'O texto do botão não cabe na largura.' : 'Texto longo demais para um botão.',
                    [self::change('cta_label', 'Texto do botão', $cta, $to)], 0);
            }
        }

        return [
            'suggestions' => $out,
            'summary' => $m,
            'notes' => array_key_exists(self::VIDEO_HEIGHT_KEY, $defaults) ? [] : ['A altura do vídeo ainda não é ajustável na página (falta a chave lx_video_height no tema).'],
        ];
    }

    /** "Booster Ouro Premium 200X" → "Booster 200X"; mantém o primeiro e o último termo. */
    public static function shortTitle(string $title): string
    {
        $words = array_values(array_filter(preg_split('/\s+/u', trim($title)) ?: [], fn($w) => $w !== ''));
        if (!$words) return '';
        $max = self::TITLE_MAX;
        if (count($words) > 2) $words = [$words[0], $words[count($words) - 1]];
        $joined = implode(' ', $words);
        if (mb_strlen($joined) <= $max) return $joined;
        // Ainda longo: fica o termo com número (ex.: 200X) ou o primeiro.
        $pick = $words[0];
        foreach ($words as $w) if (preg_match('/\d/u', $w)) { $pick = $w; break; }
        return $pick; // uma palavra só: não corta no meio
    }

    /** Resume as medidas de todos os aparelhos (o pior caso de cada uma). */
    public static function aggregate(array $results): array
    {
        $m = ['hidden_px' => 0, 'worst_device' => null, 'title_overflow' => false, 'title_lines' => 0,
            'cta_overflow' => false, 'video_covers' => false, 'overlap' => 0.0, 'small_fonts' => 0];
        foreach ($results as $r) {
            if (!is_array($r)) continue;
            $x = is_array($r['metrics'] ?? null) ? $r['metrics'] : [];
            $hidden = max(0, (int)round((float)($x['cta_hidden_px'] ?? 0)));
            if ($hidden > $m['hidden_px']) { $m['hidden_px'] = min(5000, $hidden); $m['worst_device'] = Devices::exists((string)($r['device'] ?? '')) ? $r['device'] : null; }
            $m['title_overflow'] = $m['title_overflow'] || !empty($x['title_overflow']);
            $m['title_lines'] = max($m['title_lines'], min(9, (int)($x['title_lines'] ?? 0)));
            $m['cta_overflow'] = $m['cta_overflow'] || !empty($x['cta_overflow']);
            $m['video_covers'] = $m['video_covers'] || !empty($x['video_covers_card']);
            $m['overlap'] = max($m['overlap'], max(0.0, min(1.0, (float)($x['card_video_overlap'] ?? 0))));
            $m['small_fonts'] = max($m['small_fonts'], min(99, (int)($x['small_fonts'] ?? 0)));
        }
        $m['overlap'] = round($m['overlap'], 2);
        return $m;
    }

    private static function withoutPrice(string $s): string
    {
        return trim(str_ireplace('{preco}', 'R$ 00', $s));
    }

    private static function rule(string $id, string $label, string $why, array $changes, int $gain): array
    {
        return ['id' => $id, 'label' => $label, 'why' => $why, 'changes' => $changes, 'gain_px' => $gain];
    }

    private static function change(string $key, string $label, mixed $before, mixed $after): array
    {
        return ['key' => $key, 'label' => $label, 'before' => $before, 'after' => $after];
    }
}
