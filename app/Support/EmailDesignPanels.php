<?php

namespace App\Support;

/** Panels of the gift card, voucher, loyalty, support ticket and contract emails. Used by EmailDesigns only. */
trait EmailDesignPanels
{
    /* ------------------------------------------------------------------ shared pieces */

    /** "Label: value" on one line. */
    private function said(array $l, bool $boldValue = false, string $ink = '000000'): string
    {
        $strong = fn ($v) => '<strong style="color:#' . $ink . ';">' . $v . '</strong>';

        return $l['label'] === '' ? $l['value'] : ($boldValue ? $this->named($l) . ' ' . $strong($l['value']) : $strong($this->named($l)) . ' ' . $this->whole($l['value']));
    }

    /** Numbers and codes stay on one line; a long email address may break after the @. */
    private function whole(string $value): string
    {
        return ! str_contains($value, '<') && preg_match('/^(\S{4,24}|[A-Z][a-z]{2} \d{1,2}, \d{4})$/u', $value) && ! str_contains($value, '@') ? '<span style="white-space:nowrap;">' . $value . '</span>' : str_replace('@', '@<wbr>', $value);
    }

    /** A status label. $look: ink, back, border, picture */
    private function pill(string $html, array $look, int $size = 17, string $align = ''): string
    {
        [$ink, $back, $border, $picture, $radius] = array_pad($look, 5, null);

        return '<table role="presentation" cellspacing="0" cellpadding="0"' . ($align ? " align=\"{$align}\"" : '') . ' style="border-collapse:separate;' . ($align === 'center' ? 'margin:0 auto;' : '') . '"><tr><td bgcolor="#' . $back . '" style="background-color:#' . $back . ';border:2px solid #' . $border . ';border-radius:' . ($radius ?? 8) . 'px;padding:3px 13px;">'
            . $this->text(($picture ? $this->small($picture, 20) : '') . $html, $size, true, $ink, $size + 6, 'white-space:nowrap;') . '</td></tr></table>';
    }

    /** A picture inside a line of text. */
    private function small(string $name, int $height): string
    {
        [$w, $h] = $this->picture($name);
        $k = min(1, $height / $h);

        return '<img src="' . e(($this->src)($name . '.png')) . '" width="' . round($w * $k) . '" height="' . round($h * $k) . '" alt="" style="border:0;vertical-align:-3px;margin-right:9px;">';
    }

    /** Label above value, next to each other with a line between them. */
    private function cols(array $lines, array $o = []): string
    {
        $n = count($lines);
        $size = $o['size'] ?? 21;
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $ink = $o['inks'][$i] ?? $o['ink'] ?? '000000';
            $label = is_array($o['labels'] ?? null) ? ($o['labels'][$i] ?? '000000') : ($o['labels'] ?? '000000');
            $width = $o['widths'][$i] ?? floor(100 / $n);
            $l['value'] = preg_replace('/(\d:\d\d) ([AP]M)(?: ([A-Z]{2,4}))?/', '$1&nbsp;$2&nbsp;$3', $l['value']);
            $l['value'] = str_replace('-$', '&minus;$', $l['value']);
            $strong = is_array($o['strong'] ?? null) ? ($o['strong'][$i] ?? false) : ($o['strong'] ?? true);
            if (isset($o['unit'])) {
                $l['value'] = preg_replace('/ ([A-Z]{3})$/', ' <span style="font-size:17px;color:#' . $o['unit'] . ';">$1</span>', $l['value']);
            }
            $value = ($pill = $this->pillOf($l, $o)) ? '<div style="padding-top:4px;">' . $pill . '</div>'
                : (is_array($size) || $size < 19 ? $this->text($l['value'], $sz = is_array($size) ? ($size[$i] ?? 17) : $size, $strong, $ink, $sz + 7) : $this->big($l['value'], (int) (($o['room'] ?? 530) * $width / 100) - 30, $ink, $size));
            if ($small = $o['mini'][$l['variables'][0] ?? ''] ?? null) {
                $value = str_replace('>' . $l['value'] . '<', '>' . $this->small($small, 24) . $l['value'] . '<', $value);
            }
            if (! empty($o['mark']) && in_array('signature_deadline', $l['variables'], true)) {
                $value = '<div style="display:inline-block;background:#' . $o['mark'] . ';border-radius:5px;padding:0 5px;">' . $value . '</div>';
            }
            if (($o['under'] ?? null) && $i === $n - 1) {
                $value = '<div style="border-bottom:3px solid #' . $o['under'] . ';padding-bottom:3px;">' . $value . '</div>';
            }
            $inner = ($l['label'] !== '' ? $this->text($l['label'] . (! empty($o['colon']) ? ':' : ''), 17, $o['label_bold'] ?? true, $label, 22) : '') . $value;
            if ($name = $o['pictures'][$i] ?? null) {
                $inner = '<table role="presentation" cellspacing="0" cellpadding="0"' . (! empty($o['center']) ? ' align="center"' : '') . '><tr><td style="padding-right:12px;">' . $this->img($name) . '</td><td>' . $inner . '</td></tr></table>';
            }
            if (isset($o['boxes'][$i])) {
                $inner = $this->table($this->cell($inner, 'padding:7px 8px 8px 10px;border-radius:7px;', $o['boxes'][$i]));
            }
            $html .= '<td class="st lft' . ($i ? ' gap' : '') . ' even" width="' . $width . '%" valign="' . ($o['valign'] ?? 'middle') . '" style="padding:0 6px 0 ' . ($i && empty($o['center']) ? '18px' : ($i ? '6px' : '0')) . ';' . ($i ? 'border-left:1px solid #' . ($o['line'] ?? 'b9c0c9') . ';' : '') . (! empty($o['center']) ? 'text-align:center;' : '') . '">' . $inner . '</td>';
        }

        return $this->table($html);
    }

    private function pillOf(array $l, array $o): string
    {
        foreach ($o['pills'] ?? [] as $variable => $look) {
            if (in_array($variable, $l['variables'], true)) {
                return $this->pill($l['value'], $look);
            }
        }

        return '';
    }

    /** Two lists of "Label: value" lines with a line between them. $right: values that belong to the right list. */
    private function lists(array $lines, array $o): string
    {
        [$a, $b] = [[], []];
        foreach ($lines as $l) {
            array_intersect($l['variables'], $o['right'] ?? []) ? $b[] = $l : $a[] = $l;
        }
        $list = function (array $lines) use ($o) {
            return implode('', array_map(fn ($l) => ($pill = $this->pillOf($l, $o)) ? '<div style="padding-top:5px;">' . $pill . '</div>' : (! empty($o['stacked'])
                ? $this->text($this->named($l), 17, true, '000000', 22, 'padding-top:4px;') . $this->text($l['value'], 17, isset(array_intersect_key($o['teal'] ?? [], array_flip($l['variables']))['status']), ($o['teal'] ?? [])[$l['variables'][0] ?? ''] ?? '111111')
                : $this->text(($tint = array_values(array_intersect_key($o['teal'] ?? [], array_flip($l['variables'])))) ? $this->said(['value' => '<strong style="color:#' . $tint[0] . ';">' . $l['value'] . '</strong>'] + $l) : $this->said($l, ! empty($o['bold_value']), $o['ink'] ?? '000000'), 17, false, in_array('created_role', $l['variables'], true) ? '777b84' : ($o['ink'] ?? '111111'), $o['height'] ?? 25, 'word-break:break-word;')), $lines));
        };
        if (! $a || ! $b) {
            return $list($a ?: $b);
        }

        return $this->table('<td class="st even" width="' . ($o['split'] ?? 52) . '%" valign="top" style="padding-right:12px;">' . $list($a) . '</td><td class="st lft even" valign="top" style="border-left:1px solid #' . ($o['line'] ?? 'b9c0c9') . ';padding-left:16px;">' . $list($b) . '</td>');
    }

    /** Picture, line, texts. */
    private function pictured(string $name, string $html, ?string $line, int $width = 0): string
    {
        $width = $width ?: ($this->picture($name)[0] ?? 40) + 26;

        return $this->table('<td width="' . $width . '" align="center" valign="middle">' . $this->img($name, '', 'margin:0 auto;') . '</td><td valign="middle" style="padding-left:18px;' . ($line ? "border-left:1px solid #{$line};" : 'padding-left:6px;') . '">' . $html . '</td>');
    }

    /** The first line is a title when it has no value of its own. */
    private function titled(array $lines, array $o): array
    {
        if (count($lines) > 1 && $lines[0]['label'] === '') {
            return [array_shift($lines)['value'], $lines];
        }
        if ($lines[0]['label'] !== '' && empty($o['keep_labels'])) {
            $title = $lines[0]['label'];
            $lines[0]['label'] = '';

            return [$title, $lines];
        }

        return ['', $lines];
    }

    /** A value with several rows, each "a | b | c". */
    private function cellsOf(array $l): array
    {
        return array_map(fn ($r) => array_map('trim', explode('|', $r)), array_values(array_filter(preg_split('/<br>\s*/', $l['value']) ?: [], fn ($r) => trim($r) !== '')));
    }

    /* ------------------------------------------------------------------ general boxes */

    /** Plain sentences and "Label: value" lines. */
    private function drawLines(array $lines, array $o): string
    {
        return $this->row($this->text(implode('<br>', array_map(fn ($l) => empty($o['plain']) ? $this->said($l) : ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'], $lines)), 17, false, '111111', 23, ! empty($o['italic']) ? 'font-style:italic;' : ''), "6px {$this->t['text']}px 7px");
    }

    private function drawFacts(array $lines, array $o): string
    {
        $title = $lines[0]['label'] === '' && empty($o['untitled']) ? array_shift($lines)['value'] : '';
        if (! $lines) {
            return '';
        }
        $html = ($title !== '' ? $this->text($title, 19, true, $o['title'] ?? $this->t['teal'], 26, 'padding-bottom:4px;') : '') . $this->lists($lines, $o);

        return isset($o['back'])
            ? $this->panel($this->table($this->cell($html, 'padding:10px 14px 11px 18px;border-radius:' . ($o['radius'] ?? '10px') . ';', $o['back'])), $o['top'] ?? 8, 6)
            : $this->row($html, "8px {$this->t['text']}px 8px");
    }

    /** One line: name on the left, value on the right. */
    private function drawTotal(array $lines, array $o): string
    {
        $l = $lines[0];

        return $this->panel($this->table((isset($o['picture']) ? '<td width="' . max(58, $this->picture($o['picture'])[0] + 14) . '" align="center" style="padding:7px 0 7px 6px;">' . $this->img($o['picture'], '', 'margin:0 auto;') . '</td>' : '')
            . '<td style="padding:9px 0 9px ' . (isset($o['line']) ? 0 : (isset($o['picture']) ? 8 : 16)) . 'px;">' . (isset($o['line']) ? '<div style="border-left:1px solid #' . $o['line'] . ';padding:4px 0 4px 16px;margin-left:8px;">' : '') . $this->text($l['label'], 19, true, $o['label'] ?? '000000', 27) . (isset($o['line']) ? '</div>' : '') . '</td><td align="right" style="padding:9px 18px 9px 6px;">' . $this->text($l['value'], $o['size'] ?? 21, true, $o['ink'] ?? '000000', 28) . '</td>', 'border-radius:' . ($o['radius'] ?? '10px') . ';', $o['back']), 6, $o['bottom'] ?? 7);
    }

    private function drawStats(array $lines, array $o): string
    {
        $corner = '';
        if (isset($o['corner'])) {
            $corner = $this->data[$o['corner']] ?? '';
            $corner = $corner === '' ? '' : $this->text(e($corner), 17, false, '111111', 18, 'text-align:right;');
        }

        return $this->panel($this->table($this->cell($corner . $this->cols($lines, $o), 'padding:' . ($corner ? '7px' : '15px') . ' 14px 15px 18px;border-radius:' . ($o['radius'] ?? '10px') . ';', $o['back'])), $o['top'] ?? 7, $o['bottom'] ?? 8);
    }

    /** Title and text, with an optional picture, coloured edge or button. */
    private function drawNote(array $lines, array $o): string
    {
        [$title, $rest] = $this->titled($lines, $o);
        $outside = ! empty($o['outside']);
        $texts = implode('<br>', array_map(fn ($l) => isset($o['quiet']) ? '<span style="color:#' . $o['quiet'] . ';">' . ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'] . '</span>' : $this->said($l), $rest));
        $html = ($title !== '' && ! $outside ? $this->text($title, $o['title_size'] ?? 19, true, $o['ink'] ?? $this->t['teal'], 27) : '')
            . $this->text($texts, $o['size'] ?? 17, false, '111111', 23, ! empty($o['italic']) ? 'font-style:italic;' : '');
        if (isset($o['picture'])) {
            $html = $this->pictured($o['picture'], $html, $o['line'] ?? null, $o['width'] ?? 0);
        }
        if (isset($o['bar'])) {
            $html = '<div style="border-left:7px solid #' . $o['bar'] . ';padding:2px 0 3px 14px;">' . $html . '</div>';
        }
        if (isset($o['arrow'])) {
            $html = $this->table('<td>' . $html . '</td><td width="42" align="right">' . $this->img($o['arrow']) . '</td>');
        }
        $cells = $this->cell($html, 'padding:' . ($o['pad'] ?? '10px 14px 12px 16px') . ';', '', 'class="st"');
        if (! empty($o['with_button'])) {
            $cells .= '<td class="st" align="right" style="width:1%;padding:10px 12px;">' . $this->button($o['with_button']) . '</td>';
        }
        $edges = (isset($o['edge']) ? 'border-left:' . ($o['edge_width'] ?? 8) . "px solid #{$o['edge']};" : '') . (isset($o['top_edge']) ? "border-top:6px solid #{$o['top_edge']};" : '') . (isset($o['border']) ? "border:1px solid #{$o['border']};" : '');
        $box = $this->table($cells, 'border-radius:10px;' . $edges, $o['back'] ?? '');

        return ($outside && $title !== '' ? $this->row($this->text($title, 21, true, $o['ink'] ?? $this->t['teal'], 28), "10px {$this->t['text']}px 2px") : '') . $this->panel($box, $outside ? 4 : 7, 8);
    }

    /** One line with a small picture. */
    private function drawDated(array $lines, array $o): string
    {
        $l = $lines[0];
        $text = empty($o['bold']) ? $this->said($l, ! empty($o['bold_value'])) : '<strong>' . ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'] . '</strong>';
        $html = $this->table('<td width="' . (($this->picture($o['picture'])[0] ?? 30) + 16) . '">' . $this->img($o['picture']) . '</td><td>' . $this->text($text, 17, false, '000000', 23) . '</td>');

        return isset($o['back'])
            ? $this->panel($this->table($this->cell($html, 'padding:8px 14px 8px 22px;border-radius:10px;' . (isset($o['border']) ? "border:1px solid #{$o['border']};" : ''), $o['back'])), $o['top'] ?? 6, 7)
            : $this->row($html, "5px {$this->t['text']}px 5px");
    }

    /**
     * A box whose rows are described in the design: each row names the values it shows.
     * A line the admin adds is shown at the end; a value that is missing leaves no gap.
     */
    private function drawSheet(array $lines, array $o): string
    {
        $t = $this->t;
        $by = [];
        foreach ($lines as $i => $l) {
            $by[$l['variables'][0] ?? "text{$i}"] = $l;
        }
        $take = function (array $names) use (&$by) {
            $found = [];
            foreach ($names as $name) {
                if (isset($by[$name])) {
                    $found[] = $by[$name];
                    unset($by[$name]);
                }
            }

            return $found;
        };
        $show = function (array $l, array $s) use ($o) {
            if ($pill = $this->pillOf($l, $o)) {
                return $pill;
            }
            $size = $s['size'] ?? 17;
            if (isset($s['money'])) {
                return $this->text($l['label'], 17, true, '000000', 23) . $this->money($l['value'], $s['money'], $s['ink'] ?? '000000', false, 21);
            }
            $ink = $s['ink'] ?? $o['ink'] ?? '000000';
            $label = $l['label'] === '' || ! empty($s['bare']) ? '' : $l['label'];
            if ($label !== '' && ! empty($s['stacked'])) {
                return $this->text($label, 17, $s['label_bold'] ?? true, $s['label'] ?? $ink, 22) . $this->text($l['value'], $size, $s['bold'] ?? true, $ink, $size + 6);
            }
            $value = $label === '' ? $l['value'] : (empty($s['plain']) ? $this->said($l, ! empty($s['bold_value']), $ink) : $this->named($l) . ' ' . $l['value']);
            $value = str_replace(' | ', ' &nbsp;|&nbsp; ', $value);
            if (isset($s['small'])) {
                $value = $this->small($s['small'], 32) . $value;
            }
            if (isset($s['short'])) {
                return $this->text($value, $size, true, $ink, $size + 6) . $this->dash($s['short'], 108);
            }
            if (isset($s['spaced'])) {
                return $this->text($value, $size, true, $ink, $size + 6, 'letter-spacing:3px;');
            }
            if (isset($s['underline'])) {
                return $this->text('<span style="display:inline-block;border-bottom:4px solid #' . $s['underline'] . ';padding-bottom:5px;">' . $value . '</span>', $size, true, $ink, $size + 8, 'padding-bottom:8px;');
            }

            return $this->text($value, $size, $s['bold'] ?? false, $ink, $size + 6);
        };
        $html = $hr = $above = '';
        if (isset($o['title_above'], $by['text0'])) {
            $above = $this->row('<div style="border-bottom:2px solid #' . $o['title_above'] . ';padding-bottom:5px;">' . $this->text($take(['text0'])[0]['value'], 21, true, $o['title_above'], 28) . '</div>', "10px {$t['inset']}px 0");
        }
        $aside = isset($o['split']) ? $take([$o['split']]) : [];
        foreach ($o['rows'] as $row) {
            [$kind, $names, $s] = array_pad($row, 3, []);
            if ($kind === 'hr') {
                $hr = $html === '' ? '' : '<div style="border-top:' . ($s['height'] ?? 1) . 'px solid #' . $names . ';height:0;font-size:0;line-height:0;margin:9px 0;">&nbsp;</div>';

                continue;
            }
            $found = $take((array) $names);
            $right = isset($s['right']) ? $take([$s['right']]) : [];
            if (! $found && ! $right) {
                continue;
            }
            $part = match ($kind) {
                'cols' => $this->cols($found, $s + ['pills' => $o['pills'] ?? []]),
                'lists' => $this->lists($found, ['right' => $s['side'] ?? []] + $s + ['pills' => $o['pills'] ?? []]),
                'picture' => $this->pictured($s['picture'], implode('', array_map(fn ($l, $i) => $show($l, $s['styles'][$i] ?? []), $found, array_keys($found))), $s['line'] ?? null, $s['width'] ?? 0),
                default => implode('', array_map(fn ($l) => $show($l, $s), $found)),
            };
            if (isset($s['box'])) {
                $part = $this->table($this->cell($part, 'padding:9px 12px;border-radius:7px;', $s['box']));
            }
            if (isset($s['joined'], $found[0]) && $right) {
                $part = '<table role="presentation" cellspacing="0" cellpadding="0"' . (! empty($o['center']) ? ' align="center"' : '') . '><tr><td>' . $part . '</td><td style="padding:0 12px;">' . $this->text('|', 17, false, $s['ink'] ?? '000000') . '</td><td>' . $show($right[0], $s) . '</td></tr></table>';
            } elseif ($right) {
                $part = $this->table('<td class="st" valign="middle">' . $part . '</td><td class="st gap" align="right" valign="middle" style="width:1%;padding-left:10px;">' . $show($right[0], $s) . '</td>');
            }
            $html .= $hr . '<div style="padding:' . ($s['pad'] ?? '1px 0') . ';' . (! empty($o['center']) ? 'text-align:center;' : '') . '">' . $part . '</div>';
            $hr = '';
        }
        if ($aside) {
            $html = $this->table('<td class="st" valign="middle" style="padding-right:12px;">' . $html . '</td><td class="st gap lft even" valign="middle" style="width:1%;border-left:1px solid #' . ($o['ink'] ?? '9aa0ab') . ';padding-left:16px;">' . $this->text($aside[0]['label'], 17, true, $o['ink'] ?? '000000', 24, 'white-space:nowrap;padding-bottom:4px;') . ($this->pillOf($aside[0], $o) ?: $this->text($aside[0]['value'], 17, true, $o['ink'] ?? '000000')) . '</td>');
        }
        foreach ($by as $l) {
            $html .= '<div style="padding-top:5px;">' . $show($l, []) . '</div>';
        }
        $style = (isset($o['border']) ? "border:1px solid #{$o['border']};" : '') . (isset($o['edge']) ? 'border-left:' . ($o['edge_width'] ?? 14) . "px solid #{$o['edge']};" : '') . (isset($o['top_edge']) ? "border-top:6px solid #{$o['top_edge']};" : '')
            . (isset($o['thin_top']) ? "border-top:1px solid #{$o['thin_top']};" : '') . (isset($o['lines']) ? "border-top:1px solid #{$o['lines']};border-bottom:1px solid #{$o['lines']};" : '');

        if (isset($o['frame'])) {
            $style = "border-left:9px solid #{$o['frame']};border-top:4px solid #{$o['frame']};border-right:1px solid #c3c8d2;border-bottom:1px solid #c3c8d2;";
        }

        return $above . (isset($o['back']) || $style !== ''
            ? $this->panel($this->table($this->cell($html, 'padding:' . ($o['pad'] ?? '13px 16px 14px 18px') . ';'), 'border-radius:' . ($o['radius'] ?? '10px') . ';' . $style . (isset($o['shine']) ? "background-image:linear-gradient(135deg,#{$o['back']} 0%,#{$o['shine'][0]} 74%,#{$o['shine'][1]} 74%,#{$o['shine'][1]} 75%,#{$o['shine'][0]} 75%,#{$o['shine'][0]} 80%,#{$o['shine'][1]} 80%,#{$o['shine'][1]} 86%,#{$o['shine'][0]} 86%,#{$o['back']} 100%);" : ''), $o['back'] ?? ''), $above !== '' ? 0 : ($o['top'] ?? 8), $o['bottom'] ?? 8)
            : $this->row($html, "8px {$t['text']}px 8px"));
    }

    /** Rows of a table; the rows come from one value: "a | b | c" on each line. */
    private function drawGrid(array $lines, array $o): string
    {
        $title = $lines[0]['label'] === '' && ! str_contains($lines[0]['raw'], '|') && ! $lines[0]['variables'] ? array_shift($lines)['value'] : '';
        $head = $lines && str_contains($lines[0]['raw'], '|') && ! $lines[0]['variables'] ? $this->columns(array_shift($lines)) : [];
        $rows = array_merge(...array_map(fn ($l) => $this->cellsOf($l), $lines ?: [['value' => '']]));
        if (! $rows) {
            return '';
        }
        $row = function (array $cells, bool $isHead, int $n) use ($o) {
            $html = '';
            foreach ($cells as $i => $c) {
                $mark = ($o['column'][0] ?? null) === $i ? $o['column'] : null; // a column in its own colour
                $styles = $isHead ? [$mark ? 'ffffff' : ($o['head_inks'][$i] ?? '000000'), $o['head_bold'] ?? true] : ($o['styles'][$i] ?? ['000000', false]);
                $text = $this->text($c, 17, $styles[1], $styles[0], 23);
                if (! $isHead && ! $i && isset($o['picture'])) {
                    $text = '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td class="hs" style="padding-right:12px;">' . $this->img($o['picture']) . '</td><td>' . $text . '</td></tr></table>';
                }
                $html .= '<td valign="middle"' . ($isHead && isset($o['head_back']) ? ' bgcolor="#' . $o['head_back'] . '"' : '') . ' width="' . ($o['widths'][$i] ?? 33) . '%" align="' . ($o['align'][$i] ?? 'left') . '" style="padding:6px 6px 6px ' . ($i ? '12px' : '14px') . ';'
                    . ($i && isset($o['line']) ? "border-left:1px solid #{$o['line']};" : '') . ($n ? "border-top:1px solid #{$o['rule']};" : '') . ($isHead && isset($o['head_back']) ? "background-color:#{$o['head_back']};" : '') . ($mark ? 'background-color:#' . $mark[$isHead ? 1 : 2] . ';' . ($isHead ? 'border-radius:7px 7px 0 0;' : '') : '') . '">' . $text . '</td>';
            }

            return '<tr>' . $html . '</tr>';
        };
        $html = $head ? $row($head, true, 0) : '';
        foreach ($rows as $n => $cells) {
            $html .= $row(array_pad($cells, count($head) ?: count($cells), ''), false, $n);
        }

        if ($title !== '' && isset($o['title_picture'])) {
            $above = '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="padding:0 12px 6px 10px;">' . $this->img($o['title_picture']) . '</td><td style="padding-bottom:6px;">' . $this->text($title, 21, true, $o['title'], 27) . '</td></tr></table>';
        }

        return $this->panel($this->table($this->cell((($above ?? null) ?: ($title !== '' ? $this->text($title, $o['size'] ?? 19, true, $o['title'] ?? '000000', 27, 'padding:0 14px 5px;') : ''))
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>', 'padding:10px 4px;border-radius:10px;' . (isset($o['border']) ? "border:1px solid #{$o['border']};" : ''), $o['back'])), 8, 8);
    }

    /** "Name: value" rows with a line under each one. */
    private function ruled(array $rows, string $line, int $width, bool $first = false): string
    {
        $html = '';
        foreach ($rows as $i => [$name, $value]) {
            $border = $i < count($rows) - 1 || $first ? "border-bottom:1px solid #{$line};" : '';
            $html .= $name === ''
                ? '<tr><td colspan="2" style="padding:5px 0;' . $border . '">' . $this->text($value) . '</td></tr>'
                : '<tr><td valign="top" width="' . $width . '" style="padding:5px 10px 5px 0;' . $border . '">' . $this->text($name . ':', 17, true, '000000', 22) . '</td><td valign="top" style="padding:5px 0;' . $border . '">' . $this->text($value, 17, false, '111111', 22) . '</td></tr>';
        }

        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>';
    }

    private function drawRuled(array $lines, array $o): string
    {
        $title = $lines[0]['label'] === '' && ! $lines[0]['variables'] ? array_shift($lines)['value'] : '';
        $rows = [];
        foreach ($lines as $l) {
            if ($l['label'] !== '') {
                $rows[] = [$l['label'], $l['value']];

                continue;
            }
            foreach ($this->cellsOf($l) as [$text]) {
                $rows[] = preg_match('/^([^:]{2,50}): (.+)$/s', $text, $m) ? [$m[1], $m[2]] : ['', $text];
            }
        }

        return $rows ? $this->row(($title !== '' ? $this->text($title, 19, true, $this->t['teal'], 27) : '') . $this->ruled($rows, $o['line'], $o['width'] ?? 165, true), "8px {$this->t['text']}px 8px") : '';
    }

    /* ------------------------------------------------------------------ gift cards */

    /** The picture of the card with the real amount on it, and its details next to it. */
    private function drawGiftcard(array $lines, array $o): string
    {
        $card = $o['card'];
        [$w] = $this->picture("{$card}-top");
        [$side, $height] = $this->picture("{$card}-side");
        $fill = $o['fill'];
        $picture = '<table role="presentation" width="' . $w . '" cellspacing="0" cellpadding="0" bgcolor="#' . $fill[1] . '" style="width:' . $w . 'px;background-color:#' . $fill[1] . ';border-radius:12px;"><tr><td colspan="2" style="font-size:0;line-height:0;">' . $this->img("{$card}-top", 'Mecarvi Embroidery gift card')
            . '</td></tr><tr><td height="' . $height . '" valign="middle" bgcolor="#' . $fill[1] . '" style="height:' . $height . 'px;padding-left:21px;background-color:#' . $fill[1] . ';' . $this->gradient($fill, '90deg,') . '">' . $this->text(e((string) ($this->data['card_amount'] ?? '')) ?: '&nbsp;', 34, true, 'ffffff', 38, 'white-space:nowrap;')
            . '</td><td width="' . $side . '" style="font-size:0;line-height:0;">' . $this->img("{$card}-side") . '</td></tr><tr><td colspan="2" style="font-size:0;line-height:0;">' . $this->img("{$card}-foot") . '</td></tr></table>';
        $html = '';
        foreach ($lines as $l) {
            $icon = in_array('expiry_date', $l['variables'], true) ? $o['calendar'] : (isset($o['gift']) && in_array('recipient_name', $l['variables'], true) ? 'gc-gift' : null);
            if ($icon) {
                $html .= '<table role="presentation" cellspacing="0" cellpadding="0" style="margin-top:12px;"><tr><td style="padding-right:10px;">' . $this->img($icon) . '</td><td>' . ($l['label'] !== '' ? $this->text($l['label'], 17, true, '000000', 21) . $this->text($l['value'], 17, isset($o['date']), $o['date'] ?? '111111', 22) : $this->text($l['value'], 17, true, '000000', 22)) . '</td></tr></table>';
            } else {
                $html .= $l['label'] !== '' ? $this->text($l['label'], 19, true, '000000', 25) . $this->text($l['value'], 19, false, '000000', 25) : $this->big($l['value'], 250);
            }
        }

        return $this->panel($this->table('<td class="st" width="' . ($w + 22) . '" style="padding:14px 4px 14px 18px;">' . $picture . '</td>' . $this->cell($html, 'padding:10px 8px 12px 16px;', '', 'class="st"'), 'border-radius:12px;', $o['back']), 8, 8);
    }

    /** The code of a gift card, with the button inside the box. */
    private function drawRedeem(array $lines, array $o): string
    {
        $html = '';
        foreach ($lines as $l) {
            if (in_array('gift_card_code', $l['variables'], true)) {
                $code = trim(html_entity_decode(strip_tags($l['value'])));
                $size = mb_strlen($code) > 16 ? 21 : 29;
                $html .= ($l['label'] !== '' ? '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:0 auto;"><tr><td bgcolor="#' . $o['pill'][1] . '" style="background-color:#' . $o['pill'][1] . ';border-radius:7px;padding:4px 22px;">' . $this->text($l['label'], 19, true, $o['pill'][0], 24) . '</td></tr></table>' : '')
                    . '<div style="clear:both;' . self::FONT . "font-size:{$size}px;line-height:46px;font-weight:bold;letter-spacing:3px;color:#000000;text-align:center;word-break:break-all;\">" . e($code) . '</div>';
            } else {
                $html .= $this->text($this->said($l), 17, false, '111111', 23, 'text-align:center;');
            }
        }
        $button = empty($o['with_button']) ? '' : '<table role="presentation" align="right" cellspacing="0" cellpadding="0" style="margin-top:14px;"><tr><td>' . $this->button($o['with_button']) . '</td></tr></table>';

        return $this->panel($this->table($this->cell($html . $button, 'padding:12px 12px;'), "border:2px solid #{$o['border']};border-radius:10px;", 'ffffff'), 10, 10);
    }

    /* ------------------------------------------------------------------ vouchers */

    private function drawTicket(array $lines, array $o): string
    {
        $art = $o['art'];
        [$edge, $height] = $this->picture("{$art}-a");
        [$left, $wedge] = $this->picture("{$art}-wedge");
        [$middle] = $this->picture("{$art}-c");
        [$end] = $this->picture("{$art}-e");
        $first = array_shift($lines);
        [$value, $currency] = preg_match('/^(.*\d)\s+([A-Z]{3})$/s', $first['value'], $m) ? [$m[1], $m[2]] : [$first['value'], ''];
        $tall = $art === 'vt';
        $long = mb_strlen($value) + ($tall ? 0 : 4);
        $size = $tall ? ($long > 9 ? 27 : 34) : ($long > 11 ? 21 : 25);
        $amount = $this->text($first['label'], 17, true, 'ffffff', 23) . '<div class="amt" style="' . self::FONT . "font-size:{$size}px;line-height:" . ($size + 4) . 'px;font-weight:bold;color:#ffffff;">' . $value . ($currency !== '' ? ($tall ? '<br>' : ' ') . $currency : '') . '</div>';
        $html = '';
        foreach ($lines as $l) {
            if (array_intersect(['expiry_date', 'expired_date'], $l['variables'])) {
                $html .= '<div style="border-top:1px solid #c6c6c6;margin:' . ($art === 'vs' ? '4px 0' : '8px 0') . ';font-size:0;line-height:0;">&nbsp;</div><table role="presentation" cellspacing="0" cellpadding="0"><tr><td class="hs" style="padding-right:12px;">' . ($art === 'vs' ? $this->small($o['calendar'], 32) : $this->img($o['calendar'])) . '</td><td>'
                    . $this->text($l['label'], 17, true, $o['date_label'] ?? '000000', 21) . $this->text($l['value'], $art === 'vs' ? 17 : 19, ! empty($o['date']), $o['date'] ?? '000000', 23) . '</td></tr></table>';
            } else {
                $html .= ($l['label'] !== '' ? $this->text($l['label'], 17, true, $o['label'] ?? '0d5443', 23) : '') . $this->big($l['value'], 285, '000000', 21);
            }
        }
        $strip = fn ($part, $w, $back) => '<td width="' . $w . '" valign="bottom" bgcolor="#' . $back . '" style="width:' . $w . 'px;background-color:#' . $back . ';font-size:0;line-height:0;">' . $this->img("{$art}-{$part}") . '</td>';

        return $this->panel($this->table($strip('a', $edge, $o['teal'])
            . '<td class="tkl" width="' . $left . '" valign="bottom" bgcolor="#' . $o['teal'] . '" style="width:' . $left . 'px;background-color:#' . $o['teal'] . ';"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;"><tr><td height="' . ($height - $wedge - ($tall ? 0 : 4)) . '" valign="' . ($tall ? 'middle' : 'bottom') . '" style="height:' . ($height - $wedge - ($tall ? 0 : 4)) . 'px;padding:0 4px ' . ($tall ? 0 : 4) . 'px 8px;">' . $amount
            . '</td></tr><tr><td height="' . $wedge . '" style="font-size:0;line-height:0;">' . $this->img("{$art}-wedge", '', 'width:100%;') . '</td></tr></table></td>'
            . $strip('c', $middle, $o['back']) . $this->cell($html, 'padding:6px 0 6px 6px;', $o['back']) . $strip('e', $end, $o['back'])), 10, 10);
    }

    /* ------------------------------------------------------------------ loyalty points */

    private const SATIN = 'background-image:linear-gradient(118deg,#2a3344 0%,#10151f 14%,#1b2230 27%,#10151f 40%,#222a39 58%,#10151f 74%,#10151f 100%);';

    private function serif(string $value, string $ink, int $size): string
    {
        return '<span style="font-family:\'Times New Roman\',Times,serif;font-size:' . $size . 'px;line-height:' . ($size + 6) . 'px;font-weight:bold;color:#' . $ink . ';white-space:nowrap;">' . str_replace('-', '&minus;', $value) . '</span>';
    }

    /** "5,439 points": number and unit apart. */
    private function unit(array $l): array
    {
        return preg_match('/^(.*\d)\s+(\D+)$/su', $l['value'], $m) ? [$m[1], $m[2]] : [$l['value'], ''];
    }

    private function dateStrip(?array $l, string $border): string
    {
        return $l ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="width:100%;border-collapse:separate;background-color:#ffffff;border:1px solid #' . $border . ';border-top:0;border-radius:0 0 12px 12px;"><tr><td width="58" style="padding:7px 0 7px 20px;">' . $this->img('pt-dark') . '</td><td>' . $this->text('<strong>' . ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'] . '</strong>', 17, false, '000000', 23) . '</td></tr></table>' : '';
    }

    private function drawPoints(array $lines, array $o): string
    {
        $date = null;
        foreach ($lines as $i => $l) {
            if (array_intersect(['date', 'earned_date'], $l['variables'])) {
                $date = $l;
                unset($lines[$i]);
            }
        }
        $lines = array_values($lines);
        $last = count($lines) > 1 ? array_pop($lines) : null;
        $three = count($lines) > 1;
        $radius = $date ? '12px 0 0 0' : '12px 0 0 12px';
        $slash = $three ? 'pt3-slash' : 'pts-slash';
        [$slashWidth, $height] = $this->picture($slash);
        $dark = 'bgcolor="#10151f" height="' . $height . '"';
        $middle = function (array $l, string $ink, int $size) {
            [$number, $unit] = $this->unit($l);

            return $this->text($l['label'], 17, true, 'ffffff', 21, 'text-align:center;') . '<div style="text-align:center;padding:4px 0 0;">' . $this->serif($number, $ink, mb_strlen($number) > 6 ? $size - 12 : $size) . '</div>' . ($unit !== '' ? $this->text($unit, 17, true, 'ffffff', 21, 'text-align:center;') : '');
        };
        if ($three) {
            $left = '<td class="st" ' . $dark . ' width="124" style="width:124px;padding:0 2px 0 6px;background-color:#10151f;background-image:linear-gradient(118deg,#2a3344 0%,#10151f 60%,#10151f 100%);border-radius:' . $radius . ';">' . $middle($lines[0], 'ffffff', 40) . '</td><td class="hs" bgcolor="#10151f" width="72" align="center" style="width:72px;background-color:#10151f;">' . $this->img('pts-medal-line') . '</td>'
                . '<td class="st gap" bgcolor="#10151f" width="118" style="width:118px;background-color:#10151f;">' . $middle($lines[1], 'ffffff', 40) . '</td>';
        } else {
            [$number, $unit] = $this->unit($lines[0]);
            $ink = $o['ink'] ?? 'ffffff';
            $inner = ! empty($o['centered']) ? $middle($lines[0], $ink, 52)
                : $this->text($lines[0]['label'], 19, true, 'ffffff', 26) . '<div style="padding-top:4px;white-space:nowrap;">' . $this->serif($number, $ink, mb_strlen($number) > 6 ? 38 : 52) . ($unit !== '' ? ' <span style="' . self::FONT . 'font-size:17px;font-weight:bold;color:#ffffff;">' . $unit . '</span>' : '') . '</div>';
            $left = '<td class="st pad bnd" ' . $dark . ' style="height:' . $height . 'px;padding:0 0 0 20px;background-color:#10151f;' . self::SATIN . 'border-radius:' . $radius . ';">' . $inner . '</td><td class="hs" bgcolor="#10151f" width="78" align="right" style="width:78px;background-color:#10151f;">' . $this->img($o['medal'] ?? 'pts-medal') . '</td>';
        }
        $right = $last ? '<td class="hs" width="' . $slashWidth . '" style="width:' . $slashWidth . 'px;font-size:0;line-height:0;">' . $this->img($slash) . '</td><td class="st bnd" width="' . ($three ? 188 : 172) . '" bgcolor="#04604f" style="background-color:#04604f;background-image:linear-gradient(160deg,#04604f,#03533f);padding:0 6px 0 0;border-radius:0 12px ' . ($date ? '0 0' : '12px 0') . ';">' . $middle($last, 'ffffff', 44) . '</td>' : '';

        return $this->panel($this->table($left . $right) . $this->dateStrip($date, '7d8aa8'), 8, 8);
    }

    private function drawAccount(array $lines, array $o): string
    {
        $date = null;
        foreach ($lines as $i => $l) {
            if (in_array('date', $l['variables'], true)) {
                $date = $l;
                unset($lines[$i]);
            }
        }
        [$a, $b] = array_pad(array_values($lines), 2, null);
        [$number, $unit] = $this->unit($a);
        $navy = $o['navy'];
        $html = $this->cell($this->text($a['label'], 19, true, 'ffffff', 26) . '<div style="white-space:nowrap;">' . $this->text($number . ' <span style="font-size:17px;">' . $unit . '</span>', mb_strlen($number) > 7 ? 29 : 38, true, 'ffffff', 46) . '</div>', 'padding:10px 0 10px 24px;', '', 'class="st" width="232"');
        if ($b) {
            $html .= '<td class="hs" width="2"><div style="width:2px;height:74px;background:#e8ecf2;font-size:1px;">&nbsp;</div></td>' . $this->cell($this->text($b['label'], 17, true, 'ffffff', 24, 'padding-bottom:5px;') . '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#' . $o['pill'][1] . '" style="background-color:#' . $o['pill'][1] . ';border-radius:9px;padding:6px 26px;">' . $this->text($b['value'], 21, true, $o['pill'][0], 28) . '</td></tr></table>', 'padding:10px 0 10px 24px;', '', 'class="st"');
        }

        return $this->panel($this->table($html . '<td class="hs" width="104" align="right" valign="top" style="width:104px;font-size:0;line-height:0;">' . $this->img($o['corner']) . '</td>', 'border-radius:' . ($date ? '12px 12px 0 0' : '12px') . ';overflow:hidden;', $navy) . $this->dateStrip($date, 'aab4c4'), 8, 8);
    }

    private function drawTiers(array $lines, array $o): string
    {
        [$a, $b] = array_pad($lines, 2, null);
        $b ??= $a;
        $up = ! empty($o['up']);
        $badge = function (array $l, bool $dark = true) {
            $name = strtolower(trim(html_entity_decode(strip_tags($l['value']))));
            foreach (['platinum', 'gold', 'silver', 'bronze'] as $tier) {
                if (str_contains($name, $tier)) {
                    return $tier === 'gold' && ! $dark ? 'badge-gold2' : "badge-{$tier}";
                }
            }

            return 'badge-silver';
        };
        $part = fn (array $l, string $ink, string $valueInk, bool $serif) => '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="padding-right:12px;">' . $this->img($badge($l, $ink === 'ffffff')) . '</td><td>' . $this->text($l['label'], 17, true, $ink, 22)
            . ($serif ? '<div>' . $this->serif($l['value'], $valueInk, mb_strlen($l['value']) > 6 ? 21 : 34) . '</div>' : $this->text($l['value'], mb_strlen($l['value']) > 6 ? 21 : 32, true, $valueInk, 38)) . '</td></tr></table>';
        if ($up) {
            $gold = $badge($b) === 'badge-gold';

            return $this->panel($this->table('<td class="st bnd" height="112" bgcolor="#14181d" style="height:112px;padding-left:20px;background-color:#14181d;background-image:linear-gradient(118deg,#2b2f35 0%,#14181d 22%,#1f242a 45%,#14181d 70%,#14181d 100%);border-radius:12px 0 0 12px;">' . $part($a, 'ffffff', 'ffffff', false) . '</td><td class="hs" width="34" bgcolor="#14181d" style="background-color:#14181d;">' . $this->img('tier-arrow')
                . '</td><td class="hs" width="62" style="width:62px;font-size:0;line-height:0;">' . $this->img('tier-slash') . '</td><td class="st bnd" width="236" bgcolor="#04503f" style="background-color:#04503f;border-radius:0 12px 12px 0;">' . $part($b, 'ffffff', $gold ? 'f5cf6b' : 'ffffff', $gold) . '</td>'), 8, 8);
        }

        return $this->panel($this->table('<td class="st bnd" height="109" bgcolor="#dfe1e5" style="height:109px;padding-left:20px;background-color:#dfe1e5;border-radius:11px 0 0 11px;">' . $part($a, '2a2c38', '2a2c38', false) . '</td><td class="hs" width="45" style="width:45px;font-size:0;line-height:0;">' . $this->img('tier-down') . '</td><td class="st bnd" bgcolor="#024f43" style="background-color:#024f43;padding-left:16px;border-radius:0 11px 11px 0;">'
            . $part($b, 'ffffff', 'ffffff', false) . '</td>', 'border:2px solid #9fb0ae;border-radius:13px;'), 8, 8);
    }

    /** A title and rows with a fitting picture. */
    private function drawBenefits(array $lines, array $o): string
    {
        $title = count($lines) > 1 && $lines[0]['label'] === '' ? array_shift($lines)['value'] : '';
        $rows = array_merge(...array_map(fn ($l) => array_map(fn ($c) => implode(' | ', $c), $this->cellsOf(['value' => ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value']])), $lines));
        $html = '';
        foreach ($rows as $i => $text) {
            $icon = preg_match('/point|earn|bonus %/i', $text) && ! preg_match('/event|redeem|fewer/i', $text) ? 'ben-coins' : (preg_match('/event|date|birthday|month|day|expire|access/i', $text) ? 'ben-cal' : 'ben-tag');
            $border = $i ? 'border-top:1px solid #b5bac2;' : '';
            $html .= '<tr><td width="88" align="center" style="padding:6px 0;' . $border . '">' . $this->img($icon, '', 'margin:0 auto;') . '</td><td style="padding:6px 8px 6px 0;' . $border . '"><div style="border-left:1px solid #9aa1ac;padding:2px 0 2px 18px;">' . $this->text($text, 17, true, '000000', 23) . '</div></td></tr>';
        }
        $html = ($title !== '' ? $this->text($title, $o['size'] ?? 19, true, '000000', 27, 'padding:0 6px 4px;') : '') . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>';

        return $this->panel($this->table($this->cell($html, 'padding:9px 10px 8px;border-radius:10px;', $o['back'] ?? 'ffffff')), 6, 7);
    }

    private function drawEffective(array $lines, array $o): string
    {
        $l = $lines[0];

        return $this->panel($this->table('<td height="112" bgcolor="#2c2f3c" style="height:112px;padding-left:24px;background-color:#2c2f3c;border-radius:11px 0 0 11px;">' . $this->text($l['label'], 19, true, 'ffffff', 26) . $this->text($l['value'], mb_strlen($l['value']) > 13 ? 21 : 34, true, 'ffffff', 42)
            . '</td><td class="hs" width="74" style="width:74px;font-size:0;line-height:0;">' . $this->img('prog-slash') . '</td><td class="hs" width="186" align="center" bgcolor="#045243" style="background-color:#045243;border-radius:0 11px 11px 0;">' . $this->img('prog-art', '', 'height:96px;width:auto;margin:0 auto;') . '</td>', 'border:2px solid #9fb0ae;border-radius:13px;'), 8, 8);
    }

    /* ------------------------------------------------------------------ support tickets */

    /** What somebody wrote: name, role and text. */
    private function drawMessage(array $lines, array $o): string
    {
        $text = array_pop($lines);
        $avatar = isset($o['picture']) ? $this->img($o['picture']) : '<div style="width:42px;height:42px;border-radius:21px;background:#' . $this->t['panel'] . ';text-align:center;">' . $this->text(e(mb_strtoupper(mb_substr(trim((string) ($this->data['first_name'] ?? 'M')), 0, 1))), 21, true, 'ffffff', 42) . '</div>';
        $head = '';
        foreach ($lines as $i => $l) {
            $head .= $this->text($this->said($l), $i ? 17 : 19, ! $i, $i ? '3f444d' : '000000', $i ? 22 : 25);
        }

        return $this->panel($this->table($this->cell($this->table('<td width="' . (isset($o['picture']) ? 66 : 56) . '" valign="top">' . $avatar . '</td><td valign="middle">' . $head . (isset($o['picture']) ? '' : $this->text($this->said($text), 17, false, '111111', 23)) . '</td>')
            . (isset($o['picture']) ? $this->text($this->said($text), 17, false, '111111', 23, 'padding:8px 0 0 22px;') : ''), 'padding:13px 16px 14px 16px;border-radius:12px;', $o['back'])), 10, 8);
    }

    private function drawEscalated(array $lines, array $o): string
    {
        $t = $this->t;
        $left = $right = '';
        $rows = [];
        foreach ($lines as $l) {
            if (in_array('escalated_day', $l['variables'], true) || in_array('escalated_time', $l['variables'], true)) {
                $time = in_array('escalated_time', $l['variables'], true);
                $left .= ($l['label'] !== '' ? $this->text($l['label'], 17, true, 'ffffff', 24) : '') . $this->text($l['value'], $time ? 19 : 25, true, 'ffffff', $time ? 25 : 32);
            } elseif (in_array('ticket_status', $l['variables'], true)) {
                $left .= '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="padding-right:12px;">' . $this->img('st-up') . '</td><td>' . $this->text($l['value'], 21, true, 'ffffff', 28) . '</td></tr></table><div style="border-top:2px solid #ffffff;margin:18px 0;font-size:0;line-height:0;">&nbsp;</div>';
            } elseif (in_array('ticket_number', $l['variables'], true)) {
                $right .= $this->text($this->named($l) . ' ' . $l['value'], 17, true, $t['teal'], 24);
            } elseif (in_array('ticket_subject', $l['variables'], true)) {
                $right .= $this->text($l['value'], 21, true, '000000', 27, 'padding-bottom:4px;');
            } else {
                $rows[] = [$l['label'], $l['value']];
            }
        }

        return $this->panel($this->table($this->cell($left, 'padding:24px 16px 20px 20px;border-radius:9px 0 0 9px;vertical-align:top;', $t['panel'], 'class="st" width="190"')
            . $this->cell($right . $this->ruled($rows, '7fc6c0', 128), 'padding:12px 14px 14px 20px;', '', 'class="st"'), "border:2px solid #{$t['panel']};border-radius:11px;", 'ffffff'), 8, 8);
    }

    private function drawReopened(array $lines, array $o): string
    {
        $t = $this->t;
        $part = ['ticket_number' => '', 'ticket_subject' => '', 'ticket_status' => ''];
        $cols = [];
        foreach ($lines as $l) {
            $key = $l['variables'][0] ?? '';
            if (! isset($part[$key])) {
                $cols[] = $l;

                continue;
            }
            $part[$key] = match ($key) {
                'ticket_number' => $this->text($l['label'], 19, true, 'ffffff', 28) . $this->big($l['value'], 200, 'ffffff', 21),
                'ticket_subject' => $this->text($l['value'], 21, true, '000000', 27),
                default => '<div style="padding-top:7px;">' . $this->pill($l['value'], [$t['teal'], 'ffffff', $t['teal']]) . '</div>',
            };
        }

        return $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:separate;border:1px solid #c0cbe0;border-radius:11px;"><tr><td style="padding:0;">' . $this->table('<td class="st bnd" width="212" height="136" bgcolor="#' . $t['panel'] . '" style="width:212px;height:136px;padding:0 4px 0 20px;background-color:#' . $t['panel'] . ';border-radius:10px 0 0 0;">' . $part['ticket_number'] . '</td><td class="hs" width="46" style="width:46px;font-size:0;line-height:0;">' . $this->img('st-slant') . '</td>'
            . $this->cell($part['ticket_subject'] . $part['ticket_status'], 'padding:10px 12px 10px 14px;', '', 'class="st"')) . '</td></tr>'
            . ($cols ? '<tr><td bgcolor="#' . $o['back'] . '" style="background-color:#' . $o['back'] . ';padding:14px 14px 14px 20px;border-radius:0 0 10px 10px;">' . $this->cols($cols, ['size' => 17, 'strong' => false, 'colon' => true, 'line' => 'b9c4dc', 'valign' => 'top']) . '</td></tr>' : '') . '</table>', 8, 8);
    }

    /** The things we ask the customer for: "Name | explanation" on each line of the value. */
    private function drawAsks(array $lines, array $o): string
    {
        [$title, $intro, $rows] = ['', '', []];
        foreach ($lines as $l) {
            if (in_array('requested_items', $l['variables'], true)) {
                $rows = $this->cellsOf($l);
            } elseif ($title === '') {
                $title = $l['value'];
            } else {
                $intro .= $this->text($this->said($l), 17, false, '111111', 23);
            }
        }
        if (! empty($o['bullets'])) {
            $html = implode('', array_map(fn ($r) => $this->text('<span style="color:#' . $this->t['teal'] . ';">&#9679;</span>&nbsp; ' . ($r[0] ?: ($r[1] ?? '')), 17, false, '111111', 27, 'padding-left:10px;'), $rows));

            return $this->panel($this->table($this->cell($this->text($title, 21, true, $this->t['teal'], 28) . $intro . $html, 'padding:11px 16px 13px 20px;border-radius:10px;', $o['back'])), 8, 8);
        }
        $html = '';
        foreach ($rows as $i => $r) {
            $words = implode(' ', $r);
            $icon = preg_match('/screenshot|image|photo|picture/i', $words) ? 'st-image' : (preg_match('/format|size|details|number|description/i', $words) ? 'st-lines' : 'st-file');
            $html .= '<tr><td width="96" align="center" style="padding:10px 0;' . ($i ? 'border-top:1px solid #c5cad9;' : '') . '">' . $this->img($icon, '', 'margin:0 auto;') . '</td><td style="padding:10px 6px 10px 0;' . ($i ? 'border-top:1px solid #c5cad9;' : '') . '">'
                . (isset($r[1]) && $r[1] !== '' ? $this->text($r[0], 19, true, '000000', 25) . $this->text($r[1]) : $this->text($r[0])) . '</td></tr>';
        }

        return $this->row($this->table('<td width="8" bgcolor="#' . $this->t['pink'] . '" style="width:8px;background-color:#' . $this->t['pink'] . ';border-radius:3px;font-size:1px;">&nbsp;</td><td style="padding-left:14px;">' . $this->text($title, 21, true, $this->t['teal'], 28) . $intro . '</td>')
            . ($html !== '' ? '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>' : ''), "10px {$this->t['text']}px 6px");
    }

    /* ------------------------------------------------------------------ contracts */

    /** The contract as a sheet of paper on a grey table. */
    private function drawPaper(array $lines, array $o): string
    {
        $t = $this->t;
        $title = $lines[0]['label'] === '' && ! $lines[0]['variables'] ? array_shift($lines)['value'] : '';
        [$name, $about, $dates, $foot, $status] = ['', '', [], '', ''];
        foreach ($lines as $l) {
            $key = $l['variables'][0] ?? '';
            if ($key === 'contract_name') {
                $name = $this->text($l['value'], 21, true, '000000', 27);
            } elseif ($key === 'contract_number' || $key === 'contract_version') {
                $value = $key === 'contract_version' && isset($o['version']) ? '<span style="display:inline-block;background:#' . $o['version'][1] . ';border:1px solid #' . $o['version'][2] . ';border-radius:6px;padding:0 12px;font-weight:bold;color:#' . $o['version'][0] . ';">' . $l['value'] . '</span>' : $l['value'];
                $about .= ($about !== '' ? '&nbsp; | &nbsp;' : '') . ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $value;
            } elseif ($key === 'contract_status') {
                $status = $this->pill($l['value'], $o['pill']);
            } elseif ($key === 'prepared_for') {
                $foot = $this->text($this->said($l, true));
            } else {
                $dates[] = $l;
            }
        }
        $html = ($title !== '' ? $this->text($title, 19, true, $t['teal'], 26) : '') . $name . ($about !== '' ? $this->text($about, 17, false, '000000', 26, 'padding-top:3px;') : '');
        $groups = count($dates) === 5 ? [array_slice($dates, 0, 3), array_slice($dates, 3)] : array_chunk($dates, 2);
        foreach ($groups as $i => $group) {
            $widths = count($group) === 3 ? ['widths' => [36, 27, 37]] : [];
            $html .= '<div style="border-top:' . ($i ? 1 : 2) . 'px solid #' . ($i ? 'b4b7cc' : '6d6f8c') . ';margin-top:9px;padding-top:8px;">' . $this->cols($group, $widths + ['label_bold' => false, 'labels' => '3a3d46', 'size' => 19, 'line' => '6d6f8c', 'valign' => 'top', 'room' => 420, 'mark' => $o['mark'] ?? null]) . '</div>';
        }
        if ($foot !== '' || $status !== '') {
            $html .= '<div style="border-top:1px solid #b4b7cc;margin-top:10px;padding-top:10px;">' . $this->table('<td class="st">' . $foot . '</td><td class="st gap" align="right" style="width:1%;">' . $status . '</td>') . '</div>';
        }
        [$w, $h] = $this->picture($o['fold']);
        $paper = $this->table('<td width="20" bgcolor="#' . $o['edge'] . '" style="width:20px;background-color:#' . $o['edge'] . ';border-radius:9px 0 0 9px;font-size:1px;">&nbsp;</td><td valign="top" bgcolor="#fdfdfd" style="background-color:#fdfdfd;padding:0;border-radius:0 0 9px 0;">'
            . '<table role="presentation" align="right" width="' . $w . '" cellspacing="0" cellpadding="0" class="hs"><tr><td style="font-size:0;line-height:0;">' . $this->img($o['fold']) . '</td></tr></table><div style="padding:16px 18px 14px 22px;">' . $html . '</div></td>');

        return $this->panel($this->table($this->cell($paper, 'padding:18px 40px 10px;border-radius:10px;', $o['back'], 'class="ppr"')), 8, 8);
    }

    /** Days left (or waited) in large digits next to the date. */
    private function drawDeadline(array $lines, array $o): string
    {
        [$count, $date, $status] = [null, null, ''];
        foreach ($lines as $l) {
            in_array('days_count', $l['variables'], true) ? $count = $l : (in_array('contract_status', $l['variables'], true) ? $status = $this->pill($l['value'], $o['pill'], 19) : $date = $l);
        }
        $back = $this->t['deep'];
        $left = $count ? $this->text($count['value'], 92, true, 'ffffff', 92, 'text-align:center;') . $this->text(mb_strtoupper($count['label']), 17, true, 'ffffff', 24, 'text-align:center;letter-spacing:1px;') . '<div style="height:4px;background:#' . $this->t['pink'] . ';font-size:1px;line-height:4px;margin-top:8px;">&nbsp;</div>' : '';
        $right = $date ? '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="padding-right:14px;">' . $this->img('ct-cal-white') . '</td><td>' . $this->text($date['label'], 19, true, 'ffffff', 25) . '</td></tr></table>' . $this->text($date['value'], 38, true, 'ffffff', 52) : '';

        return $this->panel($this->table(($left !== '' ? $this->cell($left, 'padding:14px 20px 18px 26px;', '', 'class="st" width="180"') : '')
            . $this->cell('<div class="lft" style="' . ($left !== '' ? 'border-left:1px solid #ffffff;' : '') . 'padding:6px 0 6px 24px;">' . $right . ($status !== '' ? '<div style="padding-top:5px;">' . $status . '</div>' : '') . '</div>', 'padding:14px 6px 14px 0;', '', 'class="st"'), 'border-radius:11px;', $back), 8, 8);
    }

    private function drawExpires(array $lines, array $o): string
    {
        $date = array_shift($lines);
        [$month, $day, $year] = preg_match('/^(\w{3})\w* (\d+), (\d{4})$/', trim(strip_tags($date['value'])), $m) ? array_slice($m, 1) : ['', '', ''];
        $html = $this->text($date['label'], 19, true, '000000', 26) . $this->text($date['value'], 32, true, '000000', 42);
        foreach ($lines as $l) {
            $html .= in_array('days_left', $l['variables'], true)
                ? '<table role="presentation" cellspacing="0" cellpadding="0" style="margin:4px 0;"><tr><td style="padding-right:12px;">' . $this->img('ct-clock') . '</td><td>' . $this->text($this->said($l), 21, true, $o['ink'], 28) . '</td></tr></table>'
                : $this->text($this->said($l), 17, false, '111111', 23, 'font-style:italic;');
        }
        $tile = $day !== '' ? '<table role="presentation" width="138" cellspacing="0" cellpadding="0" bgcolor="#' . $this->t['deep'] . '" style="width:138px;background-color:#' . $this->t['deep'] . ';border-radius:12px;"><tr><td align="center" style="padding:10px 0;">' . $this->text(mb_strtoupper($month), 21, true, 'ffffff', 27, 'letter-spacing:5px;text-align:center;') . $this->text($day, 72, true, 'ffffff', 76, 'text-align:center;') . $this->text($year, 21, true, 'ffffff', 27, 'letter-spacing:3px;text-align:center;') . '</td></tr></table>' : '';

        return $this->panel($this->table(($tile !== '' ? '<td class="st" width="176" style="padding:14px 18px;">' . $tile . '</td>' : '') . $this->cell('<div class="lft" style="border-left:1px solid #a9a29c;padding-left:22px;">' . $html . '</div>', 'padding:14px 6px 14px 4px;', '', 'class="st"'), 'border-radius:11px;', $o['back']), 8, 8);
    }

    private function drawMods(array $lines, array $o): string
    {
        $title = $lines[0]['label'] === '' && ! $lines[0]['variables'] ? array_shift($lines)['value'] : '';
        $rows = [];
        foreach ($lines as $l) {
            array_push($rows, ...($l['label'] !== '' ? [[$l['label'], $l['value']]] : $this->cellsOf($l)));
        }
        $html = '';
        foreach ($rows as $i => $r) {
            $html .= '<tr><td style="padding:' . ($i ? 9 : 0) . 'px 0 0;">' . $this->table('<td width="9" style="padding:5px 0 5px 9px;"><div style="width:9px;height:42px;background:#' . $o['bar'] . ';border-radius:4px;font-size:1px;">&nbsp;</div></td><td style="padding:7px 12px 8px 16px;">' . (isset($r[1]) ? $this->text($r[0], 19, true, '000000', 25) . $this->text($r[1]) : $this->text($r[0])) . '</td>', 'border-radius:9px;', 'ffffff') . '</td></tr>';
        }

        return $rows ? $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . ($title !== '' ? '<tr>' . $this->cell($this->table('<td width="46">' . $this->img('ct-edit-white') . '</td><td>' . $this->text($title, 21, true, 'ffffff', 28) . '</td>'), 'padding:8px 18px;border-radius:9px 9px 0 0;', $this->t['panel']) . '</tr>' : '')
            . '<tr>' . $this->cell('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>', 'padding:12px 14px;border-radius:0 0 9px 9px;', $o['back']) . '</tr></table>', 8, 8) : '';
    }

    /** "State | explanation" with a clock. */
    private function drawState(array $lines, array $o): string
    {
        [$state, $note] = array_pad($this->columns($lines[0]), 2, '');

        return $this->row($this->table('<td class="st" style="width:1%;padding-right:14px;"><table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="padding-right:12px;">' . $this->img($o['picture']) . '</td><td>' . $this->text($state, 21, true, $o['ink'], 28, 'white-space:nowrap;') . '</td></tr></table></td>'
            . ($note !== '' ? '<td class="st gap lft even" style="border-left:1px solid #b9c0c9;padding-left:16px;">' . $this->text($note) . '</td>' : '')), "8px {$this->t['text']}px 6px");
    }

    private function drawSigners(array $lines, array $o): string
    {
        $title = $lines[0]['label'] === '' && ! $lines[0]['variables'] ? array_shift($lines)['value'] : '';
        $html = '';
        foreach ($lines as $l) {
            foreach ($this->cellsOf($l) as $r) {
                $html .= '<tr><td width="48" style="padding:7px 0;border-bottom:1px solid #cdd1d9;">' . $this->img('ct-signed', '', 'margin-left:6px;') . '</td><td style="padding:7px 6px 7px 0;border-bottom:1px solid #cdd1d9;">' . $this->text($r[0], 19, true, '000000', 24) . $this->text($r[1] ?? '', 17, false, '111111', 22)
                    . '</td><td align="right" style="padding:7px 0;border-bottom:1px solid #cdd1d9;">' . $this->text($r[2] ?? '', 17, true, '000000', 23) . '</td></tr>';
            }
        }

        return $html === '' ? '' : $this->row(($title !== '' ? $this->text($title, 21, true, $this->t['teal'], 28) : '') . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>', "8px {$this->t['text']}px 6px");
    }
}
