<?php

namespace App\Support;

/** Panels of the Mecarvi Vault, Mecarvi Cash, pickup, production, refund and delivery emails. Used by EmailDesigns only. */
trait EmailDesignOrders
{
    /** Phone rules of the panels that are in this message. */
    private array $css = [];


    /* ------------------------------------------------------------------ shared pieces */

    /** Takes the line that shows this value out of the list. */
    private function pick(array &$lines, string ...$names): ?array
    {
        foreach ($lines as $i => $l) {
            if (array_intersect($l['variables'], $names)) {
                unset($lines[$i]);

                return $l;
            }
        }

        return null;
    }

    /** The first line without a value of its own: a title. */
    private function heading(array &$lines): string
    {
        foreach ($lines as $i => $l) {
            if (! $l['variables'] && $l['label'] === '') {
                unset($lines[$i]);

                return $l['value'];
            }
        }

        return '';
    }

    /** Lines the admin added to a panel are shown under its own details. */
    private function others(array $lines, string $ink = '111111', string $style = 'padding-top:5px;'): string
    {
        return implode('', array_map(fn ($l) => $this->text($this->said($l, false, $ink), 17, false, $ink, 23, $style), $lines));
    }

    /** Label above its value. */
    private function stack(?array $l, int $size = 21, string $ink = '000000', string $label = self::INK, bool $labelBold = false, string $style = ''): string
    {
        if (! $l) {
            return '';
        }

        return ($l['label'] !== '' ? $this->text($l['label'], 17, $labelBold, $label, 22, $style) : '') . $this->text($l['value'], $size, true, $ink, $size + 6, $style . 'word-break:break-word;');
    }

    private function hr(string $color, string $margin = '9px 0', int $height = 1): string
    {
        return '<div style="border-top:' . $height . "px solid #{$color};height:0;font-size:0;line-height:0;margin:{$margin};\">&nbsp;</div>";
    }

    /** A picture shown at another width than its own. */
    private function sized(string $name, int $width, string $style = ''): string
    {
        [$w, $h] = $this->picture($name);

        return '<img src="' . e(($this->src)($name . '.png')) . '" width="' . $width . '" height="' . round($h * $width / $w) . '" alt="" style="display:block;border:0;' . $style . '">';
    }

    /** Picture and texts next to each other, only as wide as they are. */
    private function beside(string $picture, string $html, int $gap = 12, string $align = '', string $valign = 'middle'): string
    {
        return '<table role="presentation" cellspacing="0" cellpadding="0"' . ($align ? " align=\"{$align}\" style=\"margin:0 auto;\"" : '') . '><tr><td valign="' . $valign . '" style="padding-right:' . $gap . 'px;">' . $picture . '</td><td valign="' . $valign . '">' . $html . '</td></tr></table>';
    }

    /** A box with round corners around anything. */
    private function frame(string $html, string $border = '', int $radius = 11, int $top = 8, int $bottom = 8, string $back = ''): string
    {
        return $this->panel('<div style="border-radius:' . $radius . 'px;overflow:hidden;' . ($border !== '' ? "border:{$border};" : '') . ($back !== '' ? "background-color:#{$back};" : '') . '">' . $html . '</div>', $top, $bottom);
    }

    /**
     * Parts next to each other with a slanted stripe between them. The slant grows with the text, and on a
     * phone the parts are below each other, each in its own colour.
     *
     * @param  list<array{0: string, 1: string, 2: int|string, 3: string}>  $parts  text, colour, width, padding
     * @param  list<array{0: string, 1: float}>  $bands  colour, up to which part of the width (%)
     */
    private function slanted(array $parts, array $bands, int $height, string $stripe, float $angle = 116, string $class = '', string $border = ''): string
    {
        $rad = deg2rad($angle);
        $width = 576;
        $length = $width * sin($rad) + $height * abs(cos($rad));
        $at = fn (float $x) => round(max(0, min(100, 50 + ($x - 50) * $width * sin($rad) / $length)), 2);
        $stops = [];
        $from = null;
        foreach ($bands as $i => [$color, $to]) {
            $stops[] = "#{$color} " . ($from === null ? 0 : $from + .12) . '%';
            $stops[] = "#{$color} " . ($from = $i === count($bands) - 1 ? 100 : $at($to)) . '%';
        }
        $cells = '';
        foreach ($parts as $i => [$html, $back, $w, $pad]) {
            [, $right, , $left] = array_map('intval', explode(' ', $pad));
            $w = $w ? $w - $left - $right : ''; // the width is without the padding
            $this->css["sl-{$back}"] = ".sl-{$back}{background-color:#{$back}!important}";
            $this->css["sls-{$stripe}"] = ".sls-{$stripe}{border-top:5px solid #{$stripe}!important}";
            $cells .= '<td class="st pad bnd sl-' . $back . ($i ? " sls-{$stripe}" : '') . '" valign="middle" height="' . $height . '" bgcolor="#' . $back . '"' . ($w ? " width=\"{$w}\"" : '') . ' style="background-color:transparent;height:' . $height . 'px;' . ($w ? "width:{$w}px;" : '') . "padding:{$pad};\">{$html}</td>";
        }
        $this->css['flat'] = '.flat{background-image:none!important}';

        return $this->frame('<table role="presentation" class="flat" width="100%" cellspacing="0" cellpadding="0" bgcolor="#' . $parts[0][1] . '" style="width:100%;background-image:linear-gradient(' . $angle . 'deg,' . implode(',', $stops) . ');"><tr>' . $cells . '</tr></table>', $border);
    }

    /** Picture with a line next to it. */
    private function marked(string $picture, string $html, string $line, int $width, int $pad = 16): string
    {
        return $this->table('<td width="' . $width . '" align="center" valign="middle" style="width:' . $width . 'px;padding-right:12px;">' . $picture . '</td><td valign="middle" style="border-left:' . (strlen($line) > 6 ? '3px solid #' . substr($line, 1) : "1px solid #{$line}") . ";padding-left:{$pad}px;\">{$html}</td>");
    }

    /* ------------------------------------------------------------------ Mecarvi Vault */

    /** The Vault is open again: status, both balances, dates. */
    private function drawSafe(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'vault_status');
        $cash = $this->pick($lines, 'mecarvi_cash_balance');
        $credit = $this->pick($lines, 'store_credit_balance');
        $html = $status ? $this->table('<td width="70" align="center" style="padding:9px 0 9px 14px;">' . $this->img('va-unlock', '', 'margin:0 auto;') . '</td><td style="padding:9px 8px;">' . $this->text($status['label'], 21, true, 'ffffff', 28) . '</td><td align="right" style="width:1%;padding:9px 12px 9px 0;">' . $this->pill($status['value'], ['055040', 'e2f3f0', 'e2f3f0', null, 8], 19) . '</td>', '', '2e313b') : '';
        $tiles = '';
        foreach ([[$cash, 'va-wallet', '055040', 'e4f4f1'], [$credit, 'va-note', '1d1f27', 'f8ebf4']] as $i => [$l, $picture, $ink, $back]) {
            if ($l) {
                $tiles .= $this->cell($this->beside($this->img($picture), $this->text($l['label'], 17, true, '2e313b', 22), 14) . '<div style="padding-top:6px;">' . $this->money($l['value'], 32, $ink) . '</div>', 'padding:14px 10px 14px 20px;' . ($tiles !== '' ? 'border-left:1px solid #9aa3a6;' : ''), $back, 'class="st" valign="top" width="50%"');
            }
        }
        $html .= $tiles !== '' ? $this->table($tiles) : '';
        foreach ($lines as $l) {
            $picture = array_intersect(['vault_number'], $l['variables']) ? 'va-id' : (array_intersect(['enabled_date'], $l['variables']) ? 'va-cal' : null);
            $html .= $this->table('<td width="62" align="center" style="padding:10px 0 10px 12px;">' . ($picture ? $this->img($picture, '', 'margin:0 auto;') : '&nbsp;') . '</td><td style="padding:10px 12px;">' . $this->text($this->named($l) . ' ' . $this->whole($l['value']), 19, true, '1d1f27', 26) . '</td>', 'border-top:3px solid #ffffff;', 'f5f5f5');
        }

        return $this->frame($html, '1px solid #8a8d95');
    }

    /** The Vault is closed: rows with the name on the left and the value on the right. */
    private function drawLedger(array $lines, array $o): string
    {
        $pictures = ['vault_status' => 'va-lock-red', 'closed_date' => 'va-cal', 'vault_number' => 'va-id'];
        $reason = $this->pick($lines, 'reason');
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $name = $l['variables'][0] ?? '';
            $red = $name === 'vault_status';
            $html .= '<div style="' . ($i ? 'border-top:1px solid #cdd3da;' : '') . '">' . $this->table('<td width="60" align="center" style="padding:10px 0;">' . (isset($pictures[$name]) ? $this->img($pictures[$name], '', 'margin:0 auto;') : '&nbsp;') . '</td><td style="padding:10px 8px;">' . $this->text($l['label'] ?: $l['value'], 19, true, '000000', 25) . '</td><td align="right" style="padding:10px 14px 10px 6px;">'
                . ($l['label'] !== '' ? $this->text($this->whole($l['value']), 19, true, $red ? 'd80305' : '000000', 25) : '') . '</td>', $red ? 'border-radius:6px;' : '', $red ? 'fde3e5' : '') . '</div>';
        }
        if ($reason) {
            $html .= '<div style="padding:8px 4px 4px;">' . $this->table($this->cell('<div style="border-left:7px solid #dd0002;padding:1px 0 2px 14px;">' . $this->text($reason['label'], 19, true, 'd80305', 26) . $this->text($reason['value']) . '</div>', 'padding:8px 12px 9px 8px;border-radius:8px;', 'fee4e8')) . '</div>';
        }

        return $this->frame($html, '1px solid #d3d8df;padding:7px');
    }

    /** Amounts next to each other, or below each other. */
    private function drawTiles(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        if (! $lines) {
            return '';
        }
        $looks = ['mecarvi_cash_balance' => ['va-wallet', '055040', $o['backs'][0] ?? 'e2f7f2'], 'store_credit_balance' => [$o['note'] ?? 'va-note', '000000', $o['backs'][1] ?? 'fde2ed']];
        $head = $title === '' ? '' : (isset($o['bar'])
            ? $this->row('<div style="border-left:8px solid #' . $o['bar'] . ';padding-left:14px;">' . $this->text($title, 21, true, '000000', 28) . '</div>', "9px {$this->t['text']}px 4px")
            : $this->row($this->text($title, 21, true, '000000', 28), "8px {$this->t['text']}px 1px"));
        $html = '';
        $lines = array_values($lines);
        $n = count($lines);
        foreach ($lines as $i => $l) {
            [$picture, $ink, $back] = $looks[$l['variables'][0] ?? ''] ?? ['va-wallet', '000000', 'eceef2'];
            if (! empty($o['stacked'])) {
                $html .= $this->panel($this->table('<td width="92" align="center" style="padding:11px 0;">' . $this->sized($picture, 58, 'margin:0 auto;') . '</td><td class="st even" style="padding:11px 8px 11px 6px;">' . $this->text($l['label'], 19, true, '14181c', 24) . '</td><td class="st even lft" width="272" align="right" style="width:272px;border-left:1px solid #a7b1b3;padding:11px 14px;">' . $this->money($l['value'], 32, $ink) . '</td>', 'border-radius:9px;', $back), 4, 4);

                continue;
            }
            $inner = $this->text($l['label'], 17, true, '000000', 23) . $this->money($l['value'], $n > 1 ? 27 : 32, $ink, false, 17);
            $inner = isset($o['line'])
                ? $this->marked($this->sized($picture, 46, 'margin:0 auto;'), $inner, $o['line'][$i] ?? 'a7b1b3', 62, 12)
                : $this->beside($this->sized($picture, 52), $inner, 12);
            $html .= '<td class="st even' . ($i ? ' gap' : '') . '" width="' . floor(100 / $n) . '%" valign="top" style="padding:' . ($i ? '0 0 0 4px' : ($n > 1 ? '0 4px 0 0' : '0')) . ';">' . $this->table($this->cell($inner, 'padding:13px 8px 13px 12px;border-radius:8px;', $back)) . '</td>';
        }

        return $head . (empty($o['stacked']) ? $this->panel($this->table($html), 5, 9) : $html);
    }

    /** "Name: explanation" with a picture for each one. */
    private function drawExplain(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        $html = $title !== '' ? $this->text($title, 21, true, '000000', 28, 'padding-bottom:3px;') : '';
        foreach (array_values($lines) as $i => $l) {
            $html .= ($i ? $this->hr('cdd3da', '7px 0') : '') . $this->marked(isset($o['pictures'][$i]) ? $this->img($o['pictures'][$i], '', 'margin:0 auto;') : '&nbsp;', ($l['label'] !== '' ? $this->text($l['label'], 17, true, '000000', 22) : '') . $this->text($l['value'], 17, false, '111111', 22), 'cdd3da', 74);
        }

        return $this->row($html, "8px {$this->t['text']}px 6px");
    }

    /** The Vault is paused. */
    private function drawHalt(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'vault_status');
        $date = $this->pick($lines, 'disabled_date');
        $number = $this->pick($lines, 'vault_number');
        $pause = '<div style="width:44px;height:44px;border:3px solid #ffffff;border-radius:25px;text-align:center;">' . $this->text('<span style="letter-spacing:5px;margin-right:-5px;">&#10074;&#10074;</span>', 17, true, 'ffffff', 43) . '</div>';
        $left = $status ? $this->table('<td width="92" style="width:92px;">' . $pause . '</td><td>' . $this->text($status['label'], 19, true, 'ffffff', 26) . '<div style="padding-top:4px;">' . $this->pill($status['value'], ['b20300', 'fde7e5', 'fde7e5', null, 5], 19) . '</div></td>') : $pause;

        return ($status || $date ? $this->slanted([[$left, '2a2a2a', '', '12px 6px 12px 14px'], [$this->stack($date, 21, '1c1c1e', '33333a'), 'e4e4e4', 258, '12px 6px 12px 50px']], [['b30102', 12.5], ['2a2a2a', 53.5], ['e4e4e4', 100]], 74, 'b30102', 111) : '')
            . ($number || $lines ? $this->panel($this->table($this->cell(($number ? $this->text($this->named($number) . ' ' . $this->whole($number['value']), 19, true, '1c1c1e', 25, 'text-align:center;') : '') . $this->others($lines), 'padding:7px 12px;border-radius:7px;', 'e4e4e4')), 0, 8) : '');
    }

    /** The Vault card of a new customer. */
    private function drawWelcome(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'vault_status');
        $number = $this->pick($lines, 'vault_number');
        $title = $this->heading($lines);
        $html = $this->table('<td class="vname" style="width:1%;white-space:nowrap;">' . $this->text($title, 21, true, 'ffffff', 28) . '</td>' . ($status ? '<td align="left" style="padding-left:18px;">' . $this->pill('&#10003;&nbsp; ' . $status['value'], ['013f35', 'a6f7e6', 'a6f7e6', null, 18]) . '</td>' : ''));
        $html .= $number ? $this->text($number['label'], 17, false, 'e9f5f2', 23, 'padding-top:13px;') . $this->big($number['value'], 340, 'ffffff', 32) : '';
        $html .= $lines ? $this->hr('9dbcb5', '11px 40px 10px 0') . $this->others($lines, 'ffffff', '') : '';
        [$w] = $this->picture('va-card');
        $this->css['sl-013a32'] = '.sl-013a32{background-color:#013a32!important}.vname{width:auto!important;white-space:normal!important}';

        return $this->frame($this->table('<td class="st pad" style="padding:16px 0 15px 22px;">' . $html . '</td><td class="hs" width="' . $w . '" valign="bottom" align="right" style="width:' . $w . 'px;font-size:0;line-height:0;">' . $this->img('va-card') . '</td>', 'background-image:linear-gradient(180deg,#015249,#022929);', '013a32'));
    }

    /* ------------------------------------------------------------------ Mecarvi Cash */

    /** The movement on the coloured side, the new balance on the other side. */
    private function drawCash(array $lines, array $o): string
    {
        $lines = array_values($lines);
        $balance = $this->pick($lines, 'mecarvi_cash_balance');
        $lines = array_values($lines);
        $teal = $this->t['panel'];
        if (count($lines) > 1) { // before, change, after
            $cells = '';
            foreach ($lines as $i => $l) {
                $cells .= '<td class="st even" align="center" width="50%" style="' . ($i ? 'border-left:1px solid #a9adb3;' : '') . 'padding:0 4px;">' . $this->text($l['label'], 17, true, 'ffffff', 21, 'text-align:center;max-width:120px;margin:0 auto;') . $this->under($l['value'], 27) . '</td>';
            }

            return $this->slanted(array_values(array_filter([[$this->table($cells), '242a31', '', '14px 14px 14px 6px'], $balance ? [$this->table('<td align="center">' . $this->text($balance['label'], 17, true, 'ffffff', 21, 'text-align:center;max-width:140px;margin:0 auto;') . $this->under($balance['value'], 27) . '</td><td class="hs" width="52" align="right" style="width:52px;">' . $this->img($this->design['art'] . '-wheel') . '</td>'), $teal, 216, '0 0 0 24px'] : null])),
                $balance ? [['242a31', 61], [$this->t['pink'], 62.6], [$teal, 100]] : [['242a31', 100]], 128, $this->t['pink'], 110);
        }
        $l = $lines[0] ?? null;
        [$w] = $this->picture($this->design['art'] . '-wheel');
        $left = $l ? $this->table('<td class="hs" width="' . $w . '" style="width:' . $w . 'px;font-size:0;line-height:0;">' . $this->img($this->design['art'] . '-wheel') . '</td><td style="padding-left:12px;">' . $this->text($l['label'], 19, true, 'ffffff', 25) . $this->under($l['value'], 40, false) . '</td>') : '';

        return $this->slanted(array_values(array_filter([[$left, $teal, '', '0 4px 0 0'], $balance ? [$this->text($balance['label'], 19, true, '000000', 24, 'max-width:180px;padding-left:22px;') . '<div style="padding-top:5px;">' . $this->money($balance['value'], 32, $teal) . '</div>', 'ffffff', 232, '10px 4px 10px 22px'] : null])),
            $balance ? [[$teal, 57], [$this->t['pink'], 58.6], ['ffffff', 100]] : [[$teal, 100]], 132, $this->t['pink'], 116, '', "1px solid #{$teal}");
    }

    /** "+$40.00" with the currency below it. */
    private function under(string $value, int $size, bool $center = true): string
    {
        [$amount, $currency] = preg_match('/^(.*\d)\s+([A-Z]{3})$/s', trim($value), $m) ? [$m[1], $m[2]] : [$value, ''];

        return $this->money($amount, $size, 'ffffff', false, 19, $center) . ($currency !== '' ? $this->text($currency, 19, true, 'ffffff', 24, $center ? 'text-align:center;' : '') : '');
    }

    /* ------------------------------------------------------------------ order pickup */

    private function drawPickby(array $lines, array $o): string
    {
        $date = $this->pick($lines, 'pickup_deadline_day');
        $left = $this->pick($lines, 'days_left');
        $html = $this->stack($date, 27, '000000', '2e3238') . ($left ? '<div style="padding-top:7px;">' . $this->pill(($left['label'] !== '' ? $this->named($left) . ' ' : '') . $left['value'], ['00372f', 'ccf1e2', 'ccf1e2', null, 19], 19) . '</div>' : '') . $this->others($lines);

        return $this->panel($this->table('<td class="st" width="160" align="center" style="width:160px;padding:20px 0;">' . $this->img('or-cal-pink', '', 'margin:0 auto;') . '</td><td class="st pad even" style="padding:16px 10px 16px 0;"><div class="nol" style="border-left:1px solid #e07bb0;padding:4px 0 6px 24px;">' . $html . '</div></td>', 'border-radius:12px;', 'fde5f2'), 8, 8);
    }

    /** Facts next to each other between two lines. */
    private function drawFacts3(array $lines, array $o): string
    {
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $html .= '<td class="st lft even' . ($i ? ' gap' : '') . '" style="' . ($i ? 'border-left:1px solid #aab2ba;padding-left:20px;' : 'padding-left:12px;padding-right:8px;') . '">' . $this->stack($l, 19) . '</td>';
        }

        return $this->panel('<div style="border-top:1px solid #aab2ba;border-bottom:1px solid #aab2ba;padding:9px 0 10px;">' . $this->table($html) . '</div>', 7, 8);
    }

    /** Days late as a large number. */
    private function drawOverdue(array $lines, array $o): string
    {
        $days = $this->pick($lines, 'days_overdue');
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $html .= ($i ? $this->hr('d9b778', '8px 0') : '') . $this->stack($l, 21, '000000', self::INK);
        }
        $big = '';
        if ($days) {
            preg_match('/^(\d+)\s*(.*)$/s', trim(($days['label'] !== '' ? $this->named($days) . ' ' : '') . $days['value']), $m);
            $words = explode(' ', $m[2] ?? $days['value'], 2);
            $big = '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:0 auto;"><tr>' . (isset($m[1]) ? '<td style="padding-right:12px;">' . $this->text($m[1], 92, true, '9e5000', 92) . '</td>' : '') . '<td>' . $this->text(implode('<br>', $words), 32, true, '9e5000', 38) . '</td></tr></table>';
        }

        return $this->panel($this->table(($big ? '<td class="st bnd" style="padding:14px 8px;">' . $big . '</td>' : '') . ($html ? '<td class="st pad" width="236" style="width:236px;padding:12px 16px 12px 0;"><div class="nol" style="border-left:1px solid #d9b778;padding-left:22px;">' . $html . '</div></td>' : ''), 'border-left:10px solid #e69202;border-radius:9px;', 'fff0d2'), 8, 8);
    }

    /** Where the order is collected. $view: strip, columns, mint */
    private function drawPlace(array $lines, array $o): string
    {
        $view = $o['view'];
        $name = $this->pick($lines, 'pickup_location_name');
        $address = $this->pick($lines, 'pickup_address');
        $hours = $this->pick($lines, 'pickup_hours');
        $title = $this->heading($lines);
        $rows = $hours ? array_values(array_filter(array_map('trim', preg_split('/<br\s*\/?>/', $hours['value'])))) : [];
        $where = ($name ? $this->text($name['value'], 17, $view !== 'mint', '000000', 24) : '') . ($address ? $this->text($view === 'columns' ? preg_replace('/,\s*(?=[^,<]+,\s*[A-Z]{2}\b)/', '<br>', $address['value'], 1) : preg_replace('/<br\s*\/?>\s*/', ', ', $address['value']), 17, false, '111111', 24) : '') . $this->others($lines);
        if ($view === 'mint') {
            return $this->panel($this->table($this->cell($this->marked($this->img('or-pin', '', 'margin:0 auto;'), ($title !== '' ? $this->text($title, 19, true, '000000', 25) : '') . $where, '2' . $this->t['pink'], 80), 'padding:13px 14px 13px 10px;border-radius:11px;', 'ddf8eb')), 7, 8);
        }
        if ($view === 'strip') {
            $cells = '';
            foreach ($rows as $row) {
                [$day, $time] = array_pad(preg_split('/:\s+/', $row, 2), 2, '');
                $cells .= '<td class="st even lft" style="border-left:1px solid #7fc9b2;padding:0 6px 0 16px;">' . $this->text($day, 17, true, '000000', 22) . $this->text($time, 17, false, '111111', 22, 'white-space:nowrap;') . '</td>';
            }

            return $this->frame($this->beside($this->img('or-pin'), ($title !== '' ? $this->text($title, 21, true, '000000', 28) : '') . $where, 14, '', 'top')
                . ($cells ? $this->hr('cdd3da', '11px 0') . $this->table('<td class="st even" style="padding:0 8px 0 10px;">' . $this->text($hours['label'], 19, true, '02584a', 26, 'white-space:nowrap;') . '</td>' . $cells, 'border-radius:9px;border-top:12px solid #dff7ed;border-bottom:12px solid #dff7ed;', 'dff7ed') : ''), '1px solid #cdd3da;padding:14px 14px');
        }
        $side = $rows ? '<td class="st gap lft even" width="196" valign="top" style="width:196px;border-left:1px solid #b9c0c9;padding-left:24px;">' . $this->text($hours['label'], 17, true, '000000', 25) . $this->text(implode('<br>', $rows), 17, false, '111111', 24) . '</td>' : '';

        return $this->frame($this->beside($this->img('or-pin'), $this->text($title, 21, true, '000000', 28), 14) . (empty($o['line']) ? '<div style="height:8px;font-size:0;line-height:0;">&nbsp;</div>' : $this->hr('cdd3da', '9px 0 12px'))
            . $this->table('<td class="st even" valign="top" style="padding-right:12px;">' . $where . '</td>' . $side), '1px solid #cdd3da;padding:12px 16px 14px');
    }

    /** The order card of a collected order. */
    private function drawPicked(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'pickup_status');
        $number = $this->pick($lines, 'order_number');
        $cols = '';
        foreach (array_values($lines) as $i => $l) {
            $cols .= '<td class="st lft even' . ($i ? ' gap' : '') . '"' . ($i ? '' : ' width="34%"') . ' style="' . ($i ? 'border-left:2px solid #ffffff;padding-left:26px;' : 'padding-right:8px;') . '">' . $this->stack($l, 21, 'ffffff', 'ffffff') . '</td>';
        }
        [$w] = $this->picture('or-waves');

        return $this->frame($this->table('<td class="st pad" valign="middle" style="padding:22px 6px 4px 26px;">' . ($number ? $this->text($number['label'], 17, false, 'ffffff', 24, 'letter-spacing:3px;') . $this->big($number['value'], 330, 'ffffff', 32) : '') . '</td><td class="st pad" width="' . $w . '" align="right" valign="top" style="width:' . $w . 'px;"><div class="hs" style="font-size:0;line-height:0;">' . $this->img('or-waves') . '</div>'
            . ($status ? '<div style="padding:4px 14px 2px 0;"><table role="presentation" align="right" class="fl" cellspacing="0" cellpadding="0"><tr><td>' . $this->pill('&#10003;&nbsp; ' . $status['value'], ['024431', 'dafde6', 'dafde6', null, 20]) . '</td></tr></table></div>' : '') . '</td>')
            . '<div style="padding:0 26px 20px;">' . ($cols ? $this->hr('e6f2ee', '12px 0 14px') . $this->table($cols) : '') . '</div>', '', 13, 10, 8, '034130;background-image:linear-gradient(115deg,#034130,#036047 58%,#003226)');
    }

    /** Two or more facts with a picture above each one. */
    private function drawPeople(array $lines, array $o): string
    {
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $picture = $o['pictures'][$l['variables'][0] ?? ''] ?? null;
            $html .= '<td class="st nol even' . ($i ? ' gap' : '') . '" align="center" width="' . floor(100 / count($lines)) . '%" style="' . ($i ? 'border-left:1px solid #aab2ba;' : '') . 'padding:0 8px;">' . ($picture ? $this->img($picture, '', 'margin:0 auto 5px;') : '') . $this->text($l['label'], 17, true, '000000', 23, 'text-align:center;') . $this->text($l['value'], 17, false, '111111', 23, 'text-align:center;') . '</td>';
        }

        return $this->frame($this->table($html), '1px solid #c3c9d1;padding:10px 6px');
    }

    /** The order waits at the counter. */
    private function drawReady(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'pickup_status');
        $number = $this->pick($lines, 'order_number');
        $cols = '';
        foreach (array_values($lines) as $i => $l) {
            $by = in_array('pickup_deadline', $l['variables'], true);
            $cols .= '<td class="st lft even' . ($i ? ' gap' : '') . '" valign="top" style="' . ($i ? 'border-left:1px solid #aab2ba;padding-left:12px;' : 'padding-right:6px;') . '">' . ($by ? $this->text($l['label'], 17, false, self::INK, 22) . '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#fcdb8f" style="background-color:#fcdb8f;border-radius:7px;padding:2px 9px;">' . $this->text($l['value'], 19, true, '000000', 25, 'white-space:nowrap;') . '</td></tr></table>' : $this->stack($l, 19)) . '</td>';
        }

        return $this->frame($this->table('<td class="st bnd" width="92" align="center" bgcolor="#' . $this->t['panel'] . '" style="width:92px;background-color:#' . $this->t['panel'] . ';">' . $this->img('or-check-white', '', 'margin:0 auto;') . '</td><td class="st pad" style="padding:14px 12px 16px 20px;">'
            . $this->table('<td class="st even">' . ($number ? $this->stack($number, 23) : '') . '</td>' . ($status ? '<td class="st gap" align="right" style="width:1%;">' . $this->pill($status['value'], ['01510b', 'c5f6d1', 'c5f6d1', null, 15]) . '</td>' : ''))
            . ($cols ? $this->hr('aab2ba', '11px 0') . $this->table($cols) : '') . '</td>', '', 'ebf9f5'), '1px solid #c3dbd4');
    }

    /* ------------------------------------------------------------------ order production */

    /** Order number, order date and, when it is there, a status; each with a picture. */
    private function drawBasket(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'production_status');
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $picture = ['order_number' => 'or-cart', 'order_date' => 'or-cal'][$l['variables'][0] ?? ''] ?? null;
            $html .= '<td class="st lft even' . ($i ? ' gap' : '') . '" style="' . ($i ? 'border-left:1px solid #b5bcc5;padding-left:16px;' : '') . 'padding-right:6px;">' . ($picture ? $this->beside($this->img($picture), $this->stack($l, 17), $status ? 11 : 24) : $this->stack($l, 17)) . '</td>';
        }
        $side = $status ? '<td class="st gap" width="150" style="width:150px;border-left:1px solid #b5bcc5;padding-left:12px;">' . $this->table($this->cell($this->beside($this->img('or-warn-small'), $this->text(implode('<br>', explode(' ', $status['value'], 2)), 17, true, '88440b', 21), 9), 'padding:7px 8px;border-radius:9px;', 'fde8c4')) . '</td>' : '';

        return $this->panel($this->table($this->cell($this->table($html . $side), 'padding:12px ' . ($side ? 8 : 16) . 'px 12px 16px;border-radius:9px;', 'eff1f5')), 7, 7);
    }

    /** The photo of the embroidery machine with the production dates. */
    private function drawMachine(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'production_status');
        $html = $status ? $this->pill($status['value'], ['ffffff', '014ce6', '014ce6', null, 7], 19) . '<div style="height:12px;font-size:0;line-height:0;">&nbsp;</div>' : '';
        foreach (array_values($lines) as $i => $l) {
            $html .= ($i ? $this->hr('9fb0b8', '11px 0') : '') . $this->stack($l, 27, 'ffffff', 'ffffff');
        }
        [$w] = $this->picture('or-machine');

        return $this->frame($this->table('<td class="st pad" style="padding:14px 0 14px 22px;">' . $html . '</td><td class="hs" width="' . $w . '" valign="bottom" style="width:' . $w . 'px;font-size:0;line-height:0;">' . $this->img('or-machine') . '</td>', '', '023241'), '', 12);
    }

    /** Where the order is in production. $look: picture and ink of each step */
    private function drawTrack(array $lines, array $o): string
    {
        $n = count($lines);
        $bar = fn (?string $color) => '<div style="' . ($color ? "border-top:4px solid #{$color};" : '') . 'height:0;font-size:0;line-height:0;">&nbsp;</div>';
        $icons = $names = '';
        foreach (array_values($lines) as $i => $l) {
            [$picture, $ink] = $o['look'][$i] ?? ['or-next', '55585f'];
            $before = $i ? ($o['bars'][$i - 1] ?? 'c3c6ca') : null;
            $after = $i < $n - 1 ? ($o['bars'][$i] ?? 'c3c6ca') : null;
            $icons .= '<td width="' . floor(100 / $n) . '%" style="padding:0;">' . $this->table('<td valign="middle">' . $bar($before) . '</td><td width="' . $this->picture($picture)[0] . '">' . $this->img($picture) . '</td><td valign="middle">' . $bar($after) . '</td>') . '</td>';
            $names .= '<td valign="top" align="center" style="padding:4px 4px 0;">' . $this->text($l['value'], 17, $ink !== '55585f', $ink, 21, 'text-align:center;max-width:110px;margin:0 auto;') . '</td>';
        }

        return $this->row('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;table-layout:fixed;"><tr>' . $icons . '</tr><tr>' . $names . '</tr></table>', '10px 0 8px');
    }

    /** Production is finished. */
    private function drawFinished(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'production_status');
        $number = $this->pick($lines, 'order_number');
        $teal = $this->t['panel'];
        $cols = '';
        foreach (array_values($lines) as $i => $l) {
            $first = in_array('order_date', $l['variables'], true);
            $cols .= '<td class="st lft even' . ($i ? ' gap' : '') . '" width="50%" style="' . ($i ? 'border-left:1px solid #b5bcc5;padding-left:28px;' : '') . '">' . ($first ? $this->beside($this->img('or-cal'), $this->stack($l, 19), 18) : $this->stack($l, 23, $teal)) . '</td>';
        }

        return $this->frame($this->table('<td class="st pad" style="padding:12px 8px 12px 22px;">' . ($number ? $this->stack($number, 23, 'ffffff', 'ffffff') : '') . '</td>' . ($status ? '<td class="st pad" width="262" style="width:262px;padding:12px 0;"><div class="nol" style="border-left:1px solid #ffffff;padding:7px 0 7px 16px;">' . $this->pill('&#10003;&nbsp;' . $status['value'], ['0a2f25', 'cefcdf', 'cefcdf', null, 8]) . '</div></td>' : '')
            . '<td class="hs" width="42" align="right" valign="bottom" style="width:42px;font-size:0;line-height:0;">' . $this->img('or-corner') . '</td>', '', $teal) . ($cols ? '<div style="padding:18px 16px 18px 26px;">' . $this->table($cols) . '</div>' : ''), "2px solid #{$teal}", 10);
    }

    /** "This step | next step". */
    private function drawPath(array $lines, array $o): string
    {
        [$a, $b] = array_pad($this->columns($lines[0]), 2, '');
        $teal = $this->t['panel'];
        if ($b === '') {
            return $this->row($this->text($a, 19, true), "6px {$this->t['text']}px");
        }
        [$w, $h] = $this->picture('or-chevron');
        $this->css['pth'] = '.pth{border-right:2px solid #' . $teal . '!important;border-radius:9px!important}.ptn{border-radius:9px!important;height:auto!important}';

        return $this->panel($this->table('<td class="st pth" height="' . ($h - 4) . '" width="250" bgcolor="#ffffff" style="width:250px;height:' . ($h - 4) . "px;border:2px solid #{$teal};border-right:0;border-radius:9px 0 0 9px;padding:0 4px 0 22px;\">" . $this->table('<td>' . $this->beside($this->img('or-okc'), $this->text($a, 19, true, '000000', 24), 16) . '</td><td width="34" align="right">' . $this->img('or-arrow') . '</td>')
            . '</td><td class="hs" width="' . $w . '" style="width:' . $w . 'px;font-size:0;line-height:0;">' . $this->img('or-chevron') . '</td><td class="st gap ptn bnd" height="' . $h . '" bgcolor="#d1f3e8" style="height:' . $h . 'px;background-color:#d1f3e8;border-radius:0 9px 9px 0;padding:0 8px 0 26px;">' . $this->beside($this->img('or-box2'), $this->text($b, 19, true, '000000', 24), 16) . '</td>'), 4, 10);
    }

    /** The old and the new date of the production. */
    private function drawSchedule(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        $lines = array_values($lines);
        [$w, $h] = $this->picture('or-band');
        $html = '';
        foreach ($lines as $i => $l) {
            $new = in_array('revised_estimate', $l['variables'], true);
            [$edge, $top, $foot, $ink, $value, $picture] = $new ? ['b87318', 'fdf7e7', 'cd6f02', '7a3d08', 'ffffff', 'or-cal-orange'] : ['8b8e94', 'f6f8fa', 'dee0e4', '3c3f45', '3c3f45', 'or-cal-grey'];
            $html .= ($i ? '<td class="hs" width="66" align="center" style="width:66px;">' . $this->img('or-arrow2', '', 'margin:0 auto;') . '</td>' : '') . '<td class="st' . ($i ? ' gap' : '') . '" valign="top"><div style="border:2px solid #' . $edge . ';border-radius:11px;overflow:hidden;background-color:#' . $top . ';"><div style="padding:8px 10px 9px;">' . $this->img($picture, '', 'margin:0 auto 4px;') . $this->text($l['label'], 17, true, $ink, 21, 'text-align:center;max-width:170px;margin:0 auto;') . '</div><div style="background-color:#' . $foot . ';padding:9px 6px 10px;">' . $this->text($l['value'], 27, true, $value, 33, 'text-align:center;') . '</div></div></td>';
        }

        return ($title !== '' ? $this->panel('<div style="border-radius:8px;overflow:hidden;">' . $this->table('<td height="' . $h . '" style="height:' . $h . 'px;padding:0 0 0 20px;">' . $this->text($title, 21, true, 'ffffff', 27) . '</td><td width="' . $w . '" style="width:' . $w . 'px;font-size:0;line-height:0;">' . $this->img('or-band') . '</td>', '', $this->t['panel']) . '</div>', 7, 6) : '')
            . ($html ? $this->row($this->table($html), '6px 26px 8px') : '');
    }

    /** Coloured note: title, text, and below a line more facts. */
    private function drawCause(array $lines, array $o): string
    {
        $count = isset($o['count']) ? $this->pick($lines, $o['count']) : null;
        [$title, $rest] = $this->titled(array_values($lines), $o);
        $first = array_shift($rest);
        $ink = $o['ink'] ?? '000000';
        $html = ($title !== '' ? $this->text($title, 19, true, $ink, 26) : '') . ($first ? $this->text(($first['label'] !== '' ? $this->named($first) . ' ' : '') . $first['value'], 17, false, $o['text'] ?? '111111', 23) : '');
        foreach ($rest as $l) {
            $html .= (isset($o['rule']) ? $this->hr($o['rule'], '7px 0') : '') . $this->text($this->said($l), 17, false, $o['text'] ?? '111111', 23);
        }
        $html = $this->marked($this->img($o['picture'], '', 'margin:0 auto;'), $html, $o['line'] ?? 'ffffff', $this->picture($o['picture'])[0] + 34, isset($o['line']) ? 18 : 4);
        if ($count) {
            $html = $this->table('<td class="st even" style="padding-right:12px;">' . $html . '</td><td class="st gap nol" width="164" align="center" style="width:164px;border-left:1px solid #' . ($o['line2'] ?? $ink) . ';padding-left:10px;">' . $this->text($count['value'], 36, true, $ink, 42, 'text-align:center;white-space:nowrap;') . $this->text($count['label'], 17, true, $ink, 22, 'text-align:center;') . '</td>');
        }

        return $this->panel($this->table($this->cell($html, 'padding:13px 14px 14px 12px;'), 'border-radius:10px;' . (isset($o['edge']) ? "border-left:11px solid #{$o['edge']};" : ''), $o['back']), 7, 8);
    }

    /* ------------------------------------------------------------------ order refunds */

    /** Where each part of the refund went; a part that was not refunded has no line. */
    private function drawBreakdown(array $lines, array $o): string
    {
        $total = $this->pick($lines, 'refund_total');
        $type = $this->pick($lines, 'refund_type');
        $title = $this->heading($lines);
        $teal = $this->t['panel'];
        $left = '<div style="text-align:center;">' . ($total ? $this->text($total['label'], 21, true, 'ffffff', 27, 'text-align:center;max-width:140px;margin:0 auto;') . '<div style="padding-top:12px;">' . $this->under($total['value'], 36) . '</div>' : '')
            . ($type ? '<div style="width:96px;margin:14px auto 16px;border-top:3px solid #ffffff;height:0;font-size:0;line-height:0;">&nbsp;</div>' . $this->pill($type['value'], ['035943', 'd7fedf', 'd7fedf', null, 9], 19, 'center') : '') . '</div>';
        $html = $title !== '' ? $this->text($title, 23, true, '000000', 30, 'padding:0 0 8px 6px;') : '';
        foreach (array_values($lines) as $i => $l) {
            $kind = array_values(array_intersect(array_keys(self::REFUND_PICTURES), $l['variables']))[0] ?? null;
            $parts = $this->columns($l);
            $amount = array_shift($parts);
            $html .= ($i ? $this->hr('c3c7d3', '10px 0') : '') . $this->table('<td width="52" align="center" valign="middle" style="width:52px;padding-right:8px;">' . $this->sized(self::REFUND_PICTURES[$kind] ?? 'or-card', 40, 'margin:0 auto;') . '</td><td valign="top" style="border-left:1px solid #2d7d63;padding-left:10px;">' . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;"><tr><td valign="top">' . $this->text($l['label'], 17, true, '000000', 22) . '</td><td class="st lft" align="right" valign="top" style="width:1%;padding-left:6px;">' . $this->text($amount, 17, true, $teal, 22, 'white-space:nowrap;') . '</td></tr></table>'
                . (isset($parts[0]) ? $this->text($parts[0], 17, false, '0b6b0e', 21) : '') . (isset($parts[1]) ? $this->text(implode('<br>', array_slice($parts, 1)), 17, false, '111111', 21) : '') . '</td>');
        }

        return $this->slanted([[$left, $teal, 198, '18px 36px 18px 8px'], [$html, 'ffffff', '', '14px 12px 14px 8px']], [[$teal, 29.5], [$this->t['pink'], 31], ['ffffff', 100]], 300, $this->t['pink'], 101, '', "2px solid #{$teal}");
    }


    /** The part of a refund that did not go through. */
    private function drawMissing(array $lines, array $o): string
    {
        $amount = $this->pick($lines, 'failed_amount');
        $method = $this->pick($lines, 'failed_method');
        $status = $this->pick($lines, 'refund_status');
        $left = $amount ? $this->beside($this->img('or-warn-red'), $this->text($amount['label'], 17, true, '000000', 23) . $this->money($amount['value'], 32, 'b60105'), 12) : '';
        $right = $method || $status ? $this->table(($method ? '<td width="44">' . $this->sized('or-card', 36) . '</td><td>' . $this->text($method['value'], 17, true, '000000', 22) . '</td>' : '') . ($status ? '<td align="right" style="width:1%;padding-left:6px;">' . $this->pill($status['value'], ['ffffff', 'b60105', 'b60105', null, 6]) . '</td>' : '')) : '';
        $html = $this->table('<td class="st even" style="padding-right:8px;">' . $left . '</td>' . ($right ? '<td class="st gap lft even" width="304" style="width:304px;border-left:1px solid #e27b84;padding-left:10px;">' . $right . '</td>' : ''));
        foreach ($lines as $l) {
            $html .= $this->hr('e27b84', '11px 0 8px') . $this->text($l['label'], 17, true, '000000', 24) . $this->text($l['value']);
        }

        return $this->panel($this->table($this->cell($html, 'padding:15px 14px 15px 16px;border-radius:11px;', 'ffe3e8')), 7, 8);
    }

    /** The parts of the refund that did go through. */
    private function drawPaidback(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        if (! $lines) {
            return '';
        }
        $html = '';
        $rows = [];
        foreach (array_values($lines) as $l) {
            $kind = array_values(array_intersect(array_keys(self::REFUND_PICTURES), $l['variables']))[0] ?? null;
            $parts = $this->columns($l);
            $rows[] = $this->marked($this->sized(self::REFUND_PICTURES[$kind] ?? 'or-wallet', 34, 'margin:0 auto;'), $this->text($l['label'], 17, true, '000000', 22) . $this->money($parts[0], 21, $this->t['panel'], false, 21) . (isset($parts[1]) ? $this->text($parts[1], 17, false, '0b6b0e', 22) : ''), '2d7d63', 36, 9);
        }
        $this->css['mt8'] = '.mt8{margin-top:9px!important}';
        foreach (array_chunk($rows, 2) as $pair) {
            $html .= $this->panel($this->table(implode('<td class="hs" width="10" style="width:10px;font-size:0;line-height:0;">&nbsp;</td>', array_map(fn ($r, $i) => '<td class="st' . ($i ? ' mt8' : '') . '" width="' . (count($pair) > 1 ? '49%' : '100%') . '" valign="middle" bgcolor="#f0faf5" style="border:1px solid #2d7d63;border-radius:9px;background-color:#f0faf5;padding:11px 6px 12px 10px;">' . $r . '</td>', $pair, array_keys($pair)))), 4, 5);
        }

        return ($title !== '' ? $this->row($this->beside($this->sized('or-okc', 34), $this->text($title, 21, true, '000000', 28), 12), "9px {$this->t['inset']}px 4px") : '') . $html;
    }

    /* ------------------------------------------------------------------ shipping and delivery */

    /** The order on the left, the expected day on the right. */
    private function drawShipped(array $lines, array $o): string
    {
        $eta = $this->pick($lines, 'estimated_delivery');
        $number = $this->pick($lines, 'order_number');
        $cols = '';
        foreach (array_values($lines) as $i => $l) {
            $cols .= '<td style="' . ($i ? 'border-left:1px solid #b5bcd0;padding-left:16px;' : 'padding-right:8px;') . '">' . $this->stack($l, 19, '000000', self::INK, true) . '</td>';
        }
        $left = $this->stack($number, 27, '000000', self::INK, true) . ($cols ? $this->hr('c3cadb', '13px 0') . $this->table($cols) : '');

        return $this->panel($this->table('<td class="st pad" valign="middle" style="padding:8px 14px 8px 4px;">' . $left . '</td>' . ($eta ? '<td class="st gap" width="270" valign="top" style="width:270px;">' . $this->table('<td height="112" style="height:112px;padding:14px 10px 0 24px;">' . $this->img('or-cal-white', '', 'margin-bottom:8px;') . $this->text($eta['label'], 17, true, 'ffffff', 23) . $this->text($eta['value'], 27, true, 'ffffff', 34) . '</td></tr><tr><td align="right" style="font-size:0;line-height:0;">' . $this->img('or-waves-foot') . '</td>', '', $this->t['panel']) . '</td>' : '')), 8, 9);
    }

    /** One row for each package. */
    private function drawPackages(array $lines, array $o): string
    {
        $names = ['package_number', 'package_total', 'tracking_number', 'package_url'];
        $of = fn ($l) => (bool) preg_match('/\{\{\s*(' . implode('|', $names) . ')\s*\}\}/', $l['raw']);
        $own = array_values(array_filter($lines, $of));
        $head = array_values(array_filter($lines, fn ($l) => ! $of($l) && (! $l['variables'] || ! $l['empty'])));
        $title = $this->heading($head);
        $boxed = ! empty($o['boxed']);
        $rows = [];
        foreach ((array) $this->data['packages'] as $package) {
            $one = array_values(array_filter(array_map(fn ($l) => $this->line($l['raw'], (array) $package), $own), fn ($l) => ! $l['empty']));
            $track = $this->pick($one, 'tracking_number');
            $link = array_values(array_filter($one, fn ($l) => $l['url'] !== ''))[0] ?? null;
            $name = array_values(array_filter($one, fn ($l) => $l['url'] === ''));
            $rows[] = $this->table('<td class="st even" width="126" style="width:126px;padding:0 8px 0 ' . ($boxed ? 6 : 4) . 'px;">' . $this->text(implode('<br>', array_column($name, 'value')), 17, true, '000000', 23, 'white-space:nowrap;') . '</td><td class="st lft even" style="border-left:1px solid #b9c3dc;padding:0 6px 0 18px;">' . $this->stack($track, 17, '000000', '111111') . '</td>'
                . ($link ? '<td class="st gap" align="right" style="width:1%;">' . $this->mini([$link['value'], $link['url']]) . '</td>' : ''));
        }
        $list = implode($this->hr('c3cadb', '9px 0'), $rows);
        $picture = $this->img('or-box3');
        if ($o['view'] === 'card') { // the shipping email: everything in one box
            return $this->frame($this->beside($picture, $this->text($title, 21, true, '000000', 28), 12) . $this->hr('c3cadb', '7px 0') . ($head ? implode('', array_map(fn ($l) => $this->text($this->named($l) . ' <strong>' . $l['value'] . '</strong>', 17, false, self::INK, 23), $head)) . $this->hr('c3cadb', '7px 0 11px') : '') . $list, '1px solid #cdd3da;border-top:6px solid #' . $this->t['pink'] . ';padding:9px 12px 14px');
        }

        return $this->row($this->beside($picture, $this->text($title, 21, true, '000000', 27) . ($head ? $this->text(preg_replace('/^\s*•\s*/u', '', implode(' ', array_map(fn ($l) => ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'], $head))), 17, false, '111111', 22) : ''), 12), "9px {$this->t['text']}px 5px")
            . ($boxed ? $this->frame($list, '1px solid #cdd3da;padding:10px 10px', 9, 3, 6) : $this->row($list, "4px {$this->t['inset']}px 8px"));
    }

    private function mini(array $button): string
    {
        return '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#' . $this->t['pink'] . '" style="background-color:#' . $this->t['pink'] . ';border-radius:7px;"><a href="' . e($button[1]) . '" style="display:block;padding:7px 14px;' . self::FONT . 'font-size:17px;line-height:20px;font-weight:bold;color:#ffffff;text-decoration:none;white-space:nowrap;">' . rtrim(strip_tags($button[0]), ' →') . '&nbsp;&rarr;</a></td></tr></table>';
    }

    /** Two or more facts on a mint box: the address with a pin, and a short fact. */
    private function drawMint(array $lines, array $o): string
    {
        $address = $this->pick($lines, 'shipping_address');
        $cells = $address ? '<td class="st even" valign="top" style="padding-right:10px;">' . $this->beside($this->img('or-pin'), $this->text($address['label'], 19, true, '000000', 25) . $this->text($address['value'], 17, false, '111111', 23), 18, '', 'top') . '</td>' : '';
        foreach ($lines as $l) {
            $items = in_array('items_shipped', $l['variables'], true);
            $text = $this->text($l['label'], 19, true, '000000', 25);
            $cells .= '<td class="st' . ($cells ? ' gap' : '') . ' lft even" width="246" valign="' . ($items ? 'middle' : 'top') . '" style="width:246px;' . ($cells ? 'border-left:1px solid #2f9d74;padding-left:28px;' : '') . '">' . ($items
                ? $this->beside($this->sized('or-box3', 42), $text, 12) . $this->text($l['value'], 36, true, '000000', 44, 'padding-left:54px;')
                : $this->beside($this->img('or-pen'), $text . $this->text($l['value'], 23, true, '000000', 30, 'word-break:break-word;'), 16)) . '</td>';
        }

        return $this->panel($this->table($this->cell($this->table($cells), 'padding:13px 14px 14px 20px;border-radius:11px;', $o['back'] ?? 'e4f8ed')), 7, 8);
    }

    /** The day of the delivery, the address and the signature. */
    private function drawToday(array $lines, array $o): string
    {
        $day = $this->pick($lines, 'expected_day');
        $window = $this->pick($lines, 'delivery_window');
        $address = $this->pick($lines, 'shipping_address');
        $title = $this->heading($lines);
        [$w] = $this->picture('or-waves-head');
        $html = $this->table('<td width="78" align="right" style="width:78px;padding:7px 0;">' . $this->img('or-clock-white', '', 'margin-left:auto;') . '</td><td style="padding:7px 0 7px 14px;">' . $this->text($title, 23, true, 'ffffff', 30) . '</td><td class="hs" width="' . $w . '" valign="bottom" style="width:' . $w . 'px;font-size:0;line-height:0;">' . $this->img('or-waves-head') . '</td>', '', $this->t['panel']);
        $html .= $day || $window ? '<div style="background-color:#e3fcef;padding:12px 10px 14px;">' . ($day ? $this->text($day['value'], 32, true, '02402f', 40, 'text-align:center;') : '') . ($day && $window ? '<div style="width:90%;max-width:300px;margin:7px auto;border-top:1px solid #9fb9b0;height:0;font-size:0;line-height:0;">&nbsp;</div>' : '')
            . ($window ? $this->text($window['label'], 19, true, self::INK, 25, 'text-align:center;') . $this->text($window['value'], 29, true, '02402f', 36, 'text-align:center;') : '') . '</div>' : '';
        $sign = ! empty($this->data['signature_required']) && $lines ? array_shift($lines) : (($lines = []) ?: null);
        $cells = $address ? '<td class="st pad" valign="top" style="padding:14px 6px 16px 14px;">' . $this->table('<td width="50" valign="top" align="center" style="padding-right:10px;">' . $this->img('or-pin') . '</td><td style="border-left:2px solid #2f9d74;padding-left:16px;">' . $this->text($address['label'], 19, true, '000000', 25) . $this->text($address['value'], 17, false, '111111', 23) . '</td>') . '</td>' : '';
        $cells .= $sign ? '<td class="st pad" width="304" valign="top" style="width:304px;padding:14px 8px 16px 0;">' . $this->table($this->cell($this->marked($this->img('or-pen-brown'), $this->text($sign['label'], 19, true, '4b2200', 25) . $this->text($sign['value'], 17, false, '5a3510', 23), 'd99a2b', 44, 11), 'padding:15px 8px 16px 12px;border-radius:9px;', 'fef1c5')) . '</td>' : '';

        return $this->frame($html . ($cells ? $this->table($cells) : ''), '1px solid #cdd3da', 11, 9);
    }

    /** Thank you, with the shopping bag. */
    private function drawThanks(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        $title = preg_replace('/(<strong[^>]*>.*?<\/strong>)/s', '<span style="border-bottom:3px solid #' . $this->t['pink'] . ';">$1</span>', $title);

        return $this->frame($this->table('<td class="st" width="100" align="center" style="width:100px;">' . $this->sized('or-bag', 86, 'margin:0 auto;') . '</td><td class="st gap even nol" style="border-left:2px solid #' . $this->t['panel'] . ';padding:4px 0 6px 6px;">' . $this->text($title, 22, true, $this->t['panel'], 32, 'font-style:italic;text-align:center;')
            . $this->text(implode('<br>', array_column($lines, 'value')), 17, false, '111111', 23, 'font-style:italic;text-align:center;padding-top:7px;') . '</td>'), '1px solid #e9ecf0;padding:8px 8px');
    }

    /** The order was delivered. */
    private function drawArrived(array $lines, array $o): string
    {
        $count = $this->pick($lines, 'packages_count');
        $teal = $this->t['panel'];
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $html .= ($i ? $this->hr('d9ebe4', '9px 0') : '') . $this->stack($l, 23, 'ffffff', 'ffffff', true);
        }
        $ring = $count ? '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:0 auto;"><tr><td width="104" height="104" align="center" valign="middle" style="width:104px;height:104px;border:8px solid #' . $teal . ';border-radius:60px;">' . $this->text($count['value'], 27, true, '000000', 34, 'text-align:center;white-space:nowrap;') . '</td></tr></table><div style="padding-top:4px;">' . $this->beside($this->img('or-check'), $this->text($count['label'], 17, true, '000000', 22), 5, 'center') . '</div>' : '';

        return $this->slanted(array_values(array_filter([[$html, $teal, '', '16px 6px 16px 26px'], $ring ? [$ring, 'feeaf3', 226, '9px 8px 9px 4px'] : null])), $ring ? [[$teal, 59], [$this->t['pink'], 61], ['feeaf3', 100]] : [[$teal, 100]], 148, $this->t['pink'], 112, '', "4px double #{$teal}");
    }

    /** A discount for the next order; only for a coupon that can be used. */
    private function drawCoupon(array $lines, array $o): string
    {
        $codes = array_filter(array_map(fn ($l) => preg_match('/^\W*use code:?\s*(\S+)/i', strip_tags(($l['label'] !== '' ? $l['label'] . ': ' : '') . $l['value']), $m) ? $m[1] : null, $lines));
        $code = html_entity_decode((string) reset($codes));
        $values = is_array($this->data['coupon'] ?? null) ? $this->data['coupon'] : EmailModuleData::coupon($code, $this->data);
        if ($code === '' || ! $values) {
            return '';
        }
        $left = $right = [];
        $side = 'left';
        foreach (array_values($lines) as $i => $l) {
            if (isset($codes[$i])) {
                $side = 'right';
                $right[] = $this->text($l['label'] . ':', 17, true, '000000', 24, 'text-align:center;') . '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:3px auto;"><tr><td bgcolor="#' . $this->t['panel'] . '" style="background-color:#' . $this->t['panel'] . ';border-radius:8px;padding:4px 20px;">' . $this->text(e($code), 21, true, 'ffffff', 27, 'text-align:center;') . '</td></tr></table>';

                continue;
            }
            $l = $this->line($l['raw'], $values);
            $big = in_array('coupon_discount', $l['variables'], true);
            ${$side}[] = $side === 'left' ? $this->text($l['value'], $big ? 36 : 17, true, 'ffffff', $big ? 42 : 23, 'text-align:center;' . ($big ? 'font-style:italic;' : '')) : $this->text($l['value'], 17, true, '000000', 24, 'text-align:center;');
        }
        $pink = $o['pink'] ?? 'e1006a';

        return '<tr><td style="padding:0 ' . $this->t['inset'] . 'px;"><table role="presentation" class="wide" align="center" width="488" cellspacing="0" cellpadding="0" style="width:488px;margin:0 auto;">' . $this->slanted([[implode('', $left), $pink, '', '10px 24px 10px 10px'], [implode('', $right), 'ffffff', 232, '10px 10px 10px 4px']], [[$pink, 50], ['ffffff', 100]], 78, $pink, 108, '', "2px dashed #{$pink}") . '</table></td></tr>';
    }

    /** What the carrier does next, and the address. */
    private function drawNext(array $lines, array $o): string
    {
        $address = $this->pick($lines, 'shipping_address');
        $next = $this->pick($lines, 'next_attempt');
        $title = $this->heading($lines);
        $cells = $next ? '<td class="st pad" valign="middle" bgcolor="#daf9ef" style="background-color:#daf9ef;padding:14px 8px 14px 20px;">' . $this->beside($this->img('or-cal-big'), $this->text($next['label'], 17, true, '14181c', 22) . $this->text($next['value'], 21, true, '000000', 28, 'padding-top:4px;'), 16) . '</td>' : '';
        $cells .= $address ? '<td class="st pad" ' . ($next ? 'width="256"' : '') . ' valign="top" bgcolor="#f6f6f6" style="background-color:#f6f6f6;' . ($next ? 'width:256px;border-left:1px solid #' . $this->t['panel'] . ';' : '') . 'padding:10px 8px 12px 18px;">' . $this->beside($this->img('or-pin'), $this->text($address['label'], 19, true, '000000', 25) . $this->text($address['value'], 17, false, '111111', 22), 14, '', 'top') . '</td>' : '';

        return ($title !== '' ? $this->row($this->text($title, 21, true, '000000', 28), "7px {$this->t['text']}px 1px") : '') . ($cells ? $this->frame($this->table($cells), '1px solid #b9c3cc', 11, 5) : '');
    }

    /** From the customer back to us. */
    private function drawBackway(array $lines, array $o): string
    {
        $day = $this->pick($lines, 'return_estimate');
        $teal = $this->t['panel'];
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $place = in_array('shipping_address', $l['variables'], true);
            $html .= '<tr><td width="42" valign="top" align="center" style="width:42px;padding-top:' . ($i ? 10 : 4) . 'px;">' . $this->img('or-pin', '', 'margin:0 auto;') . ($i < count($lines) - 1 ? '<div class="hs" style="width:2px;height:62px;background-color:#6fb5a0;font-size:0;line-height:0;margin:4px auto 0;">&nbsp;</div>' : '') . '</td><td style="padding:' . ($i ? '10px' : '4px') . ' 0 ' . ($i < count($lines) - 1 ? '10px' : '4px') . ' 12px;' . ($i ? 'border-top:1px solid #aab2ba;' : '') . '">' . ($place ? $this->text($l['label'], 19, true, '000000', 25) . $this->text($l['value'], 17, false, '111111', 22) : $this->stack($l, 21, '000000', '000000', true)) . '</td></tr>';
        }

        return $this->frame($this->table('<td class="st pad" valign="middle" style="padding:12px 16px 12px 10px;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table></td>' . ($day ? '<td class="st pad bnd" width="232" valign="middle" bgcolor="#' . $teal . '" style="width:232px;background-color:#' . $teal . ';padding:14px 6px 14px 16px;">' . $this->img('or-back-white', '', 'margin:0 auto 8px;') . $this->text($day['label'], 17, true, 'ffffff', 23) . $this->text($this->broken($day['value']), 27, true, 'ffffff', 33) . '</td>' : '')), "2px solid #{$teal}");
    }

    /** "Friday, Jan 15, 2027" on two lines. */
    private function broken(string $day): string
    {
        return preg_replace('/^(\w+day,)\s+/', '$1<br>', $day);
    }

    /** The shipment is back. */
    private function drawReceived(array $lines, array $o): string
    {
        $date = $this->pick($lines, 'received_day');
        $count = $this->pick($lines, 'packages_count');
        $title = $this->heading($lines);
        $html = $title !== '' ? $this->table('<td width="88" align="right" style="width:88px;padding:13px 0;">' . $this->img('or-tick-white', '', 'margin-left:auto;') . '</td><td style="padding:13px 10px 13px 18px;">' . $this->text($title, 29, true, 'ffffff', 38) . '</td>', '', $this->t['panel']) : '';
        $left = '';
        if ($date) {
            [$day, $time] = array_pad(array_map('trim', explode(' at ', $date['value'], 2)), 2, '');
            $left = $this->text($date['label'], 17, true, '000000', 24) . $this->text($day, 23, true, '000000', 30) . ($time !== '' ? $this->text($time, 17, false, '111111', 23) : '');
        }
        $left .= $this->others($lines);
        $right = $count ? '<td class="st gap lft even" width="206" style="width:206px;border-left:1px solid #9fb0bd;padding-left:26px;">' . $this->text($count['value'], 32, true, '000000', 38) . $this->text($count['label'], 19, false, '111111', 25) . '</td>' : '';

        return $this->frame($html . ($left . $right !== '' ? '<div style="padding:15px 16px 17px 24px;">' . $this->table('<td class="st even" style="padding-right:10px;">' . $left . '</td>' . $right) . '</div>' : ''), "4px double #{$this->t['panel']}", 11, 9, 12, 'e5f9f2');
    }

    /** The old and the new day of the delivery. */
    private function drawMoved(array $lines, array $o): string
    {
        $old = $this->pick($lines, 'original_estimate');
        $new = $this->pick($lines, 'revised_estimate');
        $teal = $this->t['panel'];
        $side = fn (array $l, string $ink) => $this->text($l['label'], 19, true, $ink, 24, 'max-width:180px;') . $this->text($this->broken($l['value']), 27, true, $ink, 33, 'padding-top:5px;');
        [$w] = $this->picture('or-round');

        return $this->frame($this->table(($old ? '<td class="st pad" valign="middle" bgcolor="#e7e9eb" style="background-color:#e7e9eb;padding:18px 4px 20px 24px;">' . $side($old, '000000') . '</td>' : '') . ($old && $new ? '<td class="hs" width="' . $w . '" valign="middle" style="width:' . $w . "px;font-size:0;line-height:0;background-image:linear-gradient(90deg,#e7e9eb 50%,#{$teal} 50%);\">" . $this->img('or-round') . '</td>' : '')
            . ($new ? '<td class="st pad bnd" ' . ($old ? 'width="256"' : '') . ' valign="middle" bgcolor="#' . $teal . '" style="' . ($old ? 'width:256px;' : '') . 'background-color:#' . $teal . ';padding:18px 6px 20px ' . ($old ? 20 : 24) . 'px;">' . $side($new, 'ffffff') . '</td>' : '')), "4px double #{$teal}", 13);
    }

    /** Order number and another value, each with a small line below it. */
    private function drawIds(array $lines, array $o): string
    {
        [$a, $b] = [[], []];
        foreach ($lines as $l) {
            array_intersect($l['variables'], $o['right']) ? $b[] = $l : $a[] = $l;
        }
        $part = fn (array $lines) => implode('', array_map(fn ($l, $i) => $i ? $this->text($this->named($l) . ' ' . $l['value'], 17, false, '111111', 23) : $this->stack($l, $o['size'] ?? 23, $o['ink'] ?? '000000', $o['label'] ?? '000000', $o['bold'] ?? true), $lines, array_keys($lines)));
        $html = $this->table('<td class="st even" valign="top" style="padding-right:10px;">' . $part($a) . '</td>' . ($b ? '<td class="st gap lft even" width="' . ($o['width'] ?? 270) . '" valign="top" style="width:' . ($o['width'] ?? 270) . 'px;border-left:1px solid #b5bcd0;padding-left:' . ($o['space'] ?? 26) . 'px;">' . $part($b) . '</td>' : ''));

        return isset($o['back'])
            ? $this->panel($this->table($this->cell($html, 'padding:12px 14px 13px 18px;border-radius:' . ($o['radius'] ?? '9px') . ';', $o['back'])), 8, 8)
            : $this->row($html . (empty($o['line']) ? '' : $this->hr('b9c6dc', '14px 0 0')), "8px {$this->t['text']}px 8px");
    }
}
