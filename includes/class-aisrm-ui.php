<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Small HTML helpers for admin views. Every helper escapes its own output; "cells" passed to
 * table() must already be escaped by the caller.
 */
final class AISRM_UI {

    /** Tags and attributes the plugin's admin markup uses (forms, inline SVG charts). */
    public static function allowed_html() {
        static $allowed = null;
        if ($allowed !== null) {
            return $allowed;
        }
        $allowed = wp_kses_allowed_html('post');
        $common  = ['class' => true, 'id' => true, 'style' => true, 'title' => true, 'role' => true, 'aria-label' => true, 'aria-hidden' => true, 'aria-live' => true];
        $field   = $common + ['name' => true, 'value' => true, 'type' => true, 'placeholder' => true, 'required' => true, 'disabled' => true, 'readonly' => true, 'checked' => true, 'selected' => true, 'min' => true, 'max' => true, 'step' => true, 'maxlength' => true, 'list' => true, 'autocomplete' => true, 'rows' => true, 'cols' => true, 'multiple' => true, 'form' => true, 'for' => true];
        $allowed['form']     = $common + ['action' => true, 'method' => true, 'target' => true];
        $allowed['input']    = $field;
        $allowed['select']   = $field;
        $allowed['option']   = $field;
        $allowed['optgroup'] = $field + ['label' => true];
        $allowed['textarea'] = $field;
        $allowed['button']   = $field;
        $allowed['label']    = $field;
        $allowed['datalist'] = $common;
        $svg = $common + ['width' => true, 'height' => true, 'viewbox' => true, 'preserveaspectratio' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'points' => true, 'x' => true, 'y' => true, 'x1' => true, 'x2' => true, 'y1' => true, 'y2' => true, 'font-size' => true, 'text-anchor' => true, 'd' => true];
        foreach (['svg', 'polyline', 'line', 'text', 'path', 'g', 'rect', 'circle'] as $t) {
            $allowed[$t] = $svg;
        }
        return $allowed;
    }

    /** Escape plugin-generated admin HTML for output. */
    public static function kses($html) {
        return wp_kses((string) $html, self::allowed_html());
    }

    public static function num($v, $dec = 0) {
        return $v === null || $v === '' ? '–' : esc_html(number_format_i18n((float) $v, $dec));
    }

    /** Delta chip. $lower_is_better for positions. */
    public static function delta($cur, $prev, $lower_is_better = false, $as_pct = true) {
        if ($prev === null || $cur === null || ($as_pct && (float) $prev == 0.0)) {
            return '<span class="aisrm-delta is-flat">–</span>';
        }
        $d    = $as_pct ? ($cur - $prev) / $prev * 100 : $cur - $prev;
        $good = $lower_is_better ? $d < 0 : $d > 0;
        $cls  = abs($d) < 0.05 ? 'is-flat' : ($good ? 'is-up' : 'is-down');
        $txt  = ($d > 0 ? '+' : '') . number_format_i18n($d, 1) . ($as_pct ? '%' : '');
        return '<span class="aisrm-delta ' . esc_attr($cls) . '">' . esc_html($txt) . '</span>';
    }

    public static function table(array $headers, array $rows, $empty = '') {
        $h = '<div class="aisrm-table-wrap"><table class="aisrm-table"><thead><tr>';
        foreach ($headers as $th) {
            $h .= '<th>' . esc_html($th) . '</th>';
        }
        $h .= '</tr></thead><tbody>';
        if (!$rows) {
            $h .= '<tr><td colspan="' . count($headers) . '">' . esc_html($empty ?: __('No data.', 'ai-seo-rank-manager')) . '</td></tr>';
        }
        $labels = array_values($headers);
        foreach ($rows as $r) {
            $h .= '<tr>';
            foreach (array_values($r) as $i => $cell) {
                $h .= '<td data-label="' . esc_attr($labels[$i] ?? '') . '">' . $cell . '</td>';
            }
            $h .= '</tr>';
        }
        return $h . '</tbody></table></div>';
    }

    public static function empty_state($title, $msg, $link = '', $link_label = '') {
        $h = '<div class="aisrm-empty"><div class="aisrm-empty-icon">✧</div><strong>' . esc_html($title) . '</strong><p>' . esc_html($msg) . '</p>';
        if ($link) {
            $h .= '<a class="button" href="' . esc_url($link) . '">' . esc_html($link_label) . '</a>';
        }
        return $h . '</div>';
    }

    /** Explicit "data not available" state – used instead of ever showing placeholder numbers. */
    public static function error_state($msg, $hint = '') {
        return '<div class="aisrm-error-box"><strong>' . esc_html__('Data not available', 'ai-seo-rank-manager') . '</strong><p>' . esc_html($msg) . '</p>' . ($hint ? '<small>' . esc_html($hint) . '</small>' : '') . '</div>';
    }

    public static function notice($msg, $type = 'info') {
        return '<div class="aisrm-inline-notice is-' . esc_attr($type) . '">' . esc_html($msg) . '</div>';
    }

    public static function badge($text, $type = 'blue') {
        return '<span class="aisrm-pill pill-' . esc_attr($type) . '">' . esc_html($text) . '</span>';
    }

    public static function level_badge($level) {
        $map = ['error' => 'red', 'warning' => 'amber', 'notice' => 'blue', 'ok' => 'green'];
        return self::badge(strtoupper($level), $map[$level] ?? 'blue');
    }

    /** Inline SVG sparkline. For positions pass $invert = true (lower is better = higher on chart). */
    public static function sparkline(array $values, $invert = false, $w = 120, $h = 28) {
        $vals = array_values(array_filter($values, static function ($v) { return $v !== null; }));
        if (count($vals) < 2) {
            return '<span class="aisrm-muted">' . esc_html__('not enough data', 'ai-seo-rank-manager') . '</span>';
        }
        $min = min($vals);
        $max = max($vals);
        $rng = ($max - $min) ?: 1;
        $pts = [];
        $n   = count($values);
        $i   = 0;
        foreach ($values as $v) {
            if ($v !== null) {
                $x     = $n > 1 ? $i / ($n - 1) * $w : 0;
                $norm  = ($v - $min) / $rng;
                $y     = $invert ? $norm * ($h - 4) + 2 : ($h - 2) - $norm * ($h - 4);
                $pts[] = round($x, 1) . ',' . round($y, 1);
            }
            $i++;
        }
        return '<svg class="aisrm-spark" width="' . (int) $w . '" height="' . (int) $h . '" viewBox="0 0 ' . (int) $w . ' ' . (int) $h . '" aria-hidden="true"><polyline fill="none" stroke="currentColor" stroke-width="1.6" points="' . esc_attr(implode(' ', $pts)) . '"/></svg>';
    }

    /** Simple line chart (one or two series) with labels. $series = ['Label' => [date => value]]. */
    public static function line_chart(array $series, $height = 160) {
        $w      = 720;
        $all    = [];
        $labels = [];
        foreach ($series as $s) {
            $all    = array_merge($all, array_values($s));
            $labels = array_unique(array_merge($labels, array_keys($s)));
        }
        sort($labels);
        if (count($labels) < 2 || !$all) {
            return self::empty_state(__('Not enough data for a chart', 'ai-seo-rank-manager'), __('At least two data points are needed.', 'ai-seo-rank-manager'));
        }
        $max    = max($all) ?: 1;
        $n      = count($labels);
        $idx    = array_flip($labels);
        $colors = ['#62d5e8', '#a78bfa'];
        $svg    = '<svg class="aisrm-chart" viewBox="0 0 ' . $w . ' ' . ($height + 20) . '" preserveAspectRatio="none" role="img">';
        for ($g = 0; $g <= 4; $g++) {
            $y    = round($height - $g / 4 * ($height - 10), 1);
            $svg .= '<line x1="0" x2="' . $w . '" y1="' . $y . '" y2="' . $y . '" stroke="#26364d" stroke-width="1"/>';
            $svg .= '<text x="2" y="' . ($y - 3) . '" fill="#7489a6" font-size="10">' . esc_html(number_format_i18n($max * $g / 4)) . '</text>';
        }
        $c = 0;
        foreach ($series as $name => $s) {
            $pts = [];
            foreach ($s as $label => $v) {
                $x     = $idx[$label] / max(1, $n - 1) * $w;
                $y     = $height - ($v / $max) * ($height - 10);
                $pts[] = round($x, 1) . ',' . round($y, 1);
            }
            $svg .= '<polyline fill="none" stroke="' . $colors[$c % 2] . '" stroke-width="2" points="' . esc_attr(implode(' ', $pts)) . '"><title>' . esc_html($name) . '</title></polyline>';
            $c++;
        }
        $svg .= '<text x="0" y="' . ($height + 16) . '" fill="#7489a6" font-size="10">' . esc_html($labels[0]) . '</text>';
        $svg .= '<text x="' . $w . '" y="' . ($height + 16) . '" fill="#7489a6" font-size="10" text-anchor="end">' . esc_html(end($labels)) . '</text></svg>';
        $legend = '<div class="aisrm-legend">';
        $c      = 0;
        foreach (array_keys($series) as $name) {
            $legend .= '<span><i style="background:' . $colors[$c % 2] . '"></i>' . esc_html($name) . '</span>';
            $c++;
        }
        return $svg . $legend . '</div>';
    }

    public static function link_post($id, $label = '') {
        $label = $label !== '' ? $label : get_the_title($id);
        return '<a href="' . esc_url(get_edit_post_link($id) ?: get_permalink($id)) . '">' . esc_html($label ?: '#' . $id) . '</a>';
    }

    public static function ext_link($url, $label = '') {
        return '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($label !== '' ? $label : $url) . '</a>';
    }

    public static function button($label, $action, array $args = [], $class = '', $confirm = '') {
        return '<button type="button" class="button aisrm-act ' . esc_attr($class) . '" data-action="' . esc_attr($action) . '" data-args="' . esc_attr(wp_json_encode($args)) . '"' . ($confirm ? ' data-confirm="' . esc_attr($confirm) . '"' : '') . '>' . esc_html($label) . '</button>';
    }

    public static function panel($name, array $args = [], $placeholder = '') {
        return '<div class="aisrm-panel" data-panel="' . esc_attr($name) . '" data-args="' . esc_attr(wp_json_encode($args)) . '"><div class="aisrm-loading-box"><span class="spinner is-active"></span>' . esc_html($placeholder ?: __('Loading…', 'ai-seo-rank-manager')) . '</div></div>';
    }

    public static function bytes($b) {
        return $b ? esc_html(size_format($b, 1)) : '–';
    }
}
