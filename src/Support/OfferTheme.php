<?php

namespace App\Support;

class OfferTheme
{
    /** Modelos visuais aceitos em theme.layout. */
    public const LAYOUTS = ['vsl', 'stories', 'roleta', 'raspadinha', 'downsell'];

    /** Modelo novo que combina com a mecânica (ofertas antigas, sem modelo, ou "clássico"). */
    public static function layoutForMechanic(?string $mechanic, string $role = 'upsell'): string
    {
        if ($role === 'downsell') return 'downsell';
        return ['wheel' => 'roleta', 'scratch' => 'raspadinha', 'direct' => 'vsl'][(string)$mechanic] ?? 'vsl';
    }

    /** Nomes da primeira versão dos modelos, convertidos para os atuais. */
    public const LEGACY_LAYOUTS = ['bilhete' => 'vsl', 'turbo' => 'vsl', 'story' => 'stories',
        'ultima-chance' => 'downsell', 'slot' => 'roleta', 'holografica' => 'raspadinha'];

    /** Fundos prontos e estilos de botão dos modelos ('' = fundo sugerido pelo modelo). */
    public const LAYOUT_BACKGROUNDS = ['', 'grafite', 'azul-noite', 'vinho', 'roxo', 'claro'];
    public const LAYOUT_BUTTONS = ['brilho', 'borda-viva', 'pulso', '3d'];

    /** Textos curtos dos modelos: sem HTML e com limite de tamanho. */
    public const LAYOUT_TEXT_KEYS = ['kicker_label', 'eyebrow_template', 'intro_chip', 'urgency_label', 'wheel_note',
        'ticket_label', 'chance_now_label', 'chance_boost_label', 'chance_mult_label', 'gauge_label',
        'lx_bubble_text', 'lx_bubble_offer', 'lx_lock_title', 'lx_meter_label', 'lx_price_note',
        'lx_booster_title', 'lx_booster_tag', 'lx_booster_numbers_text', 'lx_booster_chance', 'lx_booster_pix_text',
        'lx_booster_save_text', 'lx_booster_unit_text'];

    /** Cores editáveis no Hub. */
    public const COLOR_KEYS = [
        'page_bg', 'card_bg', 'card_bg_alt', 'primary_color', 'accent_color',
        'title_from', 'title_to', 'text_color', 'text_secondary',
        'cta_bg', 'cta_text', 'badge_bg', 'badge_text', 'border_color',
        'foil_start', 'foil_end'
    ];

    public const OPTIONAL_COLOR_KEYS = ['cta_bg', 'badge_bg', 'badge_text', 'border_color'];

    public static function defaults(): array
    {
        return [
            // Tema Base & Cores (Padrão: Azul Noturno da Referência Visual)
            'base_theme'            => 'dark_navy',
            'page_bg'               => '#06152D',
            'card_bg'               => '#0C2247',
            'card_bg_alt'           => '#06152D',
            'primary_color'         => '#1764FF',
            'accent_color'          => '#9FE870',
            'title_from'            => '#FFFFFF',
            'title_to'              => '#1764FF',
            'text_color'            => '#FFFFFF',
            'text_secondary'        => '#B7C5DE',
            'cta_bg'                => '#1764FF',
            'cta_text'              => '#FFFFFF',
            'badge_bg'              => 'rgba(23, 100, 255, 0.15)',
            'badge_text'            => '#1764FF',
            'border_color'          => 'rgba(23, 100, 255, 0.45)',
            'foil_start'            => '#0C2247',
            'foil_end'              => '#1764FF',
            'foil_texture'          => 'metallic_brushed',

            // Tipografia
            'font_title'            => 'Sora',
            'font_body'             => 'Inter',
            'title_size_desktop'    => 32,
            'title_size_mobile'     => 26,
            'body_size'             => 16,
            'title_weight'          => '800',
            'text_align'            => 'center',
            'letter_spacing'        => '-0.02em',
            'line_height'           => '1.2',

            // Fundo e Imagens
            'bg_type'               => 'gradient', // solid | gradient | image
            'bg_image_desktop'      => '',
            'bg_image_mobile'       => '',
            'bg_overlay_opacity'    => 0.4,
            'bg_blur'               => 0,

            // Logo Opcional da Campanha (Desativada por padrão)
            'campaign_logo_enabled' => false,
            'campaign_logo_url'     => '',
            'campaign_logo_size'    => 48,
            'campaign_logo_align'   => 'center',

            // Botões e Bordas
            'button_radius'         => 12,
            'button_border_width'   => 1,
            'button_shadow'         => 'suave', // nenhuma | suave | destacada
            'button_padding'        => 14,
            'card_radius'           => 16,

            // Mecânica de Revelação ('scratch' = raspadinha | 'wheel' = roleta premiada)
            'mechanic'              => 'scratch',
            'sound_enabled'         => true,
            'sound_volume'          => 0.2,

            // Roleta Premiada (usada quando mechanic = 'wheel')
            'wheel_heading' => 'Gire e descubra',
            'wheel_highlight' => 'seu Booster',
            'wheel_subtitle' => 'Gire a roleta para liberar sua condição especial.',
            'wheel_spin_label'      => 'GIRAR A ROLETA',
            'wheel_result_label'    => 'VOCÊ GANHOU!',
            // Rótulos das fatias. A fatia vencedora é marcada por "is_win": true e
            // sempre cai sob o ponteiro (o giro é teatral, igual à raspadinha).
            'wheel_segments'        => [
                ['label' => 'BÔNUS', 'is_win' => false],
                ['label' => 'BOOSTER', 'is_win' => true],
                ['label' => 'QUASE!', 'is_win' => false],
                ['label' => 'GIRE+', 'is_win' => false],
                ['label' => 'SORTE', 'is_win' => false],
                ['label' => 'PRÊMIO', 'is_win' => false],
            ],

            // Saudação personalizada com o nome do comprador (quando disponível)
            'greeting_enabled'      => true,
            'greeting_template'     => 'Parabéns, {nome}!',

            // Área de Raspagem
            'scratch_width'         => 460,
            'scratch_height'        => 260,
            'brush_size'            => 28,
            'scratch_threshold'     => 35,
            'scratch_glow'          => true,
            'scratch_inst_top'      => 'RASPE AQUI',
            'scratch_inst_sub'      => 'Deslize o dedo para revelar.',
            'accessible_reveal_text'=> 'Revelar sem raspar',

            // Textos da Oferta e Indicadores
            'eyebrow'               => 'KIT BOBZÃO BITRUCK + FORD F250',
            'headline_start'        => 'Raspe e descubra seu',
            'headline_highlight'    => 'Booster',
            'subtitle_text'         => 'Uma condição especial para esta campanha.',
            'decline_label'         => 'Não quero esta oferta. Ver outra opção',
            'cta_label'             => 'ATIVAR MEU BOOSTER AGORA',
            'offer_headline_start' => 'Seu Booster está',
            'offer_headline_highlight' => 'pronto para ativar.',
            'cta_subtext'           => 'Liberação imediata via Pix em 1 clique',
            'modal_win_title'       => 'PARABÉNS! VOCÊ DESBLOQUEOU',
            'show_steps'            => true,
            'step1_text'            => 'Revele',
            'step2_text'            => 'Confira',
            'step3_text'            => 'Ative',
            'show_conditions_footer'=> true,
            'conditions_footer_text'=> 'Consultar condições da oferta.',

            // Regras Financeiras e Gatilhos
            'anchor_price'          => 240.00,
            'timer_minutes'         => 10,
            'pitch_delay'           => 0,
            'video_src'             => '',
            'vturb_embed'           => '',
            'vturb_script_url'      => '',
            'vturb_aspect_ratio'    => 56.25,

            // Modelo visual da página da oferta (assets/experience-layouts.css)
            'layout'                => '', // vsl | stories | roleta | raspadinha | downsell ('' = pelo tipo de mecânica)
            'lx_fundo'              => '',        // grafite | azul-noite | vinho | roxo | claro ('' = sugerido pelo modelo)
            'lx_botao'              => 'brilho',  // brilho | borda-viva | pulso | 3d
            'lx_unlock_seconds'     => 12,        // roleta/raspadinha com vídeo: segundos até liberar a mecânica (0 = já liberada)
            'lx_skip_mechanic'      => false,     // roleta/raspadinha: pular a mecânica e abrir direto na tela do vídeo
            'lx_booster_at'         => 4,         // tela do vídeo: segundos até o cartão do Booster aparecer
            'lx_cta_at'             => 4,         // tela do vídeo: segundos até o botão aparecer
            'lx_booster_title'      => '',        // título do cartão ('' = nome da oferta, ex.: Booster 110X)
            'lx_booster_tag'        => 'Liberado pra você',
            'lx_gradient_color'     => '#1764FF', // degradê de baixo pra cima sobre o vídeo
            'lx_card_color'         => '#121A33', // cor do cartão do Booster
            'lx_video_pos'          => 50,        // tela do vídeo: parte do vídeo que aparece quando ele é cortado (0 = topo, 100 = rodapé)
            'lx_gradient_height'    => 32,        // tela do vídeo: altura do degradê de baixo pra cima (% da área do vídeo)
            'lx_booster_numbers_text' => '',      // '' = "números na sua compra"
            'lx_booster_chance'     => 'Você tem {numeros}x mais chance de ganhar',
            'lx_booster_pix_text'   => 'Pagamento único via Pix',
            'lx_booster_save_text'  => 'Economize',
            'lx_booster_unit_text'  => 'Cada número sai',
            'lx_timer_seconds'      => 59,        // cronômetro do topo em segundos (0 = usa timer_minutes)
            'lx_timer_sound'        => true,      // tique-taque do cronômetro
            'lx_bubble_text'        => '',        // balão ao lado da bolinha do vídeo (antes de girar/raspar)
            'lx_bubble_offer'       => '',        // balão depois do prêmio
            'lx_lock_title'         => 'Assista ao recado',
            'lx_meter_label'        => 'Seus números agora',
            'lx_price_note'         => 'só nesta tela',
            'lx_marquee'            => 'Pix aprovado na hora|Números somados à sua compra|Sem preencher nada de novo|Oferta única desta tela',
            'kicker_label'          => 'Recado pra você',
            'eyebrow_template'      => '',
            'intro_chip'            => 'Compra confirmada',
            'urgency_label'         => 'Válido por',
            'wheel_note'            => 'Promoção da campanha. Não vale prêmio em dinheiro.',
            'ticket_label'          => 'Bilhete extra',
            'chance_now_label'      => 'Hoje você tem',
            'chance_boost_label'    => 'Com esta oferta',
            'chance_mult_label'     => 'mais chances de ganhar',
            'gauge_label'           => 'números com esta oferta',

            // Animações
            'reveal_animation'      => 'confetti_glow', // confetti_glow | zoom | fade
            'animation_duration'    => 0.8,
            'reduced_motion'        => false,
        ];
    }

    /** Predefinições de temas prontos. */
    public static function preset(string $name): array
    {
        $d = self::defaults();
        if ($name === 'light') {
            return array_merge($d, [
                'base_theme'    => 'light',
                'page_bg'       => '#F7F8FA',
                'card_bg'       => '#FFFFFF',
                'card_bg_alt'   => '#F2F4F7',
                'primary_color' => '#175CFF',
                'accent_color'  => '#12B76A',
                'title_from'    => '#182230',
                'title_to'      => '#175CFF',
                'text_color'    => '#182230',
                'text_secondary'=> '#667085',
                'cta_bg'        => '#175CFF',
                'cta_text'      => '#FFFFFF',
                'border_color'  => '#E6E9EF',
                'foil_start'    => '#D0D5DD',
                'foil_end'      => '#98A2B3',
                'foil_texture'  => 'silver_steel',
            ]);
        }

        // Padrão: dark_navy da referência visual
        return $d;
    }

    /** Tema salvo + padrões, com cores saneadas. */
    public static function merge(?array $stored): array
    {
        $theme = array_merge(self::defaults(), $stored ?? []);
        return self::sanitizeColors($theme);
    }

    /** Monta o tema a partir do payload recebido. */
    public static function fromInput(array $input, array $stored, string $title, float $price): array
    {
        $base = self::merge($stored);
        $out = $base;

        $pick = function (string $key) use ($input) {
            if (isset($input['theme']) && is_array($input['theme']) && array_key_exists($key, $input['theme'])) {
                return [true, $input['theme'][$key]];
            }
            if (array_key_exists($key, $input)) {
                return [true, $input[$key]];
            }
            return [false, null];
        };

        foreach (array_keys(self::defaults()) as $key) {
            [$has, $val] = $pick($key);
            if (!$has) {
                continue;
            }

            if (is_array($base[$key])) {
                // Campos estruturados (ex.: wheel_segments): aceita só arrays válidos.
                $out[$key] = is_array($val) ? array_values($val) : $base[$key];
            } elseif (is_bool($base[$key])) {
                $out[$key] = filter_var($val, FILTER_VALIDATE_BOOLEAN);
            } elseif (is_int($base[$key])) {
                $out[$key] = (int)$val;
            } elseif (is_float($base[$key])) {
                $out[$key] = (float)$val;
            } else {
                $out[$key] = is_string($val) ? trim($val) : (string)$val;
            }
        }

        if ($title !== '' && empty($out['headline_highlight'])) {
            $out['headline_highlight'] = $title;
        }

        $out['sound_volume'] = max(0.0, min(1.0, (float)$out['sound_volume']));
        $out['layout'] = self::LEGACY_LAYOUTS[$out['layout']] ?? $out['layout'];
        if (!in_array($out['layout'], self::LAYOUTS, true)) {
            $out['layout'] = self::layoutForMechanic($out['mechanic'] ?? null, (string)($input['offer_role'] ?? 'upsell'));
        }
        if (!in_array($out['lx_fundo'], self::LAYOUT_BACKGROUNDS, true)) {
            $out['lx_fundo'] = '';
        }
        if (!in_array($out['lx_botao'], self::LAYOUT_BUTTONS, true)) {
            $out['lx_botao'] = 'brilho';
        }
        $out['lx_unlock_seconds'] = max(0, min(180, (int)$out['lx_unlock_seconds']));
        $out['lx_skip_mechanic'] = filter_var($out['lx_skip_mechanic'], FILTER_VALIDATE_BOOLEAN);
        $out['lx_booster_at'] = round(max(0, min(600, (float)$out['lx_booster_at'])), 1);
        $out['lx_cta_at'] = round(max(0, min(600, (float)$out['lx_cta_at'])), 1);
        $out['lx_timer_seconds'] = max(0, min(3600, (int)$out['lx_timer_seconds']));
        $out['lx_timer_sound'] = filter_var($out['lx_timer_sound'], FILTER_VALIDATE_BOOLEAN);
        $out['lx_video_pos'] = max(0, min(100, (int)$out['lx_video_pos']));
        $out['lx_gradient_height'] = max(10, min(80, (int)$out['lx_gradient_height']));
        $out['lx_card_color'] = self::color((string)($out['lx_card_color'] ?? ''), '#121A33', false);
        $out['lx_gradient_color'] = self::color((string)$out['lx_gradient_color'], '#1764FF', false);
        $out['lx_marquee'] = mb_substr(strip_tags((string)$out['lx_marquee']), 0, 240);
        foreach (self::LAYOUT_TEXT_KEYS as $key) {
            $out[$key] = mb_substr(strip_tags((string)$out[$key]), 0, 120);
        }
        return self::sanitizeColors($out);
    }

    public static function sanitizeColors(array $theme): array
    {
        $defaults = self::defaults();
        foreach (self::COLOR_KEYS as $key) {
            $theme[$key] = self::color(
                $theme[$key] ?? '',
                $defaults[$key] ?? '#1764FF',
                in_array($key, self::OPTIONAL_COLOR_KEYS, true)
            );
        }

        return $theme;
    }

    public static function color(mixed $value, string $default, bool $optional): string
    {
        $v = is_string($value) ? trim($value) : '';
        if ($v === '') {
            return $optional ? '' : $default;
        }
        if (str_starts_with($v, 'rgba') || str_starts_with($v, 'rgb')) {
            return $v;
        }
        if (preg_match('/^#([0-9a-f]{3})$/i', $v, $m)) {
            $v = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        if (preg_match('/^#[0-9a-f]{6}$/i', $v)) {
            return strtoupper($v);
        }

        return $optional ? '' : $default;
    }
}
