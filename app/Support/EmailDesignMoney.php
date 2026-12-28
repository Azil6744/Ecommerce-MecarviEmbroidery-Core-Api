<?php

namespace App\Support;

/** Panels of the affiliate and Mecarvi Vault emails. Used by EmailDesigns only. */
trait EmailDesignMoney
{
    /** "$150.00 USD": a big amount with a small currency. */
    private function money(string $html, int $size, string $ink, bool $serif = false, int $small = 19, bool $center = false): string
    {
        $html = trim(str_replace('-', '&minus;', $html));
        [$amount, $currency] = preg_match('/^(.*\d%?)\s+([A-Z]{3})$/s', $html, $m) ? [$m[1], $m[2]] : [$html, ''];
        $long = mb_strlen(html_entity_decode($amount));
        $size = $long > 11 ? (int) round($size * .62) : ($long > 8 ? (int) round($size * .8) : $size);
        $font = $serif ? "font-family:'Times New Roman',Times,serif;" : self::FONT;

        return '<div class="mny" style="' . $font . "font-size:{$size}px;line-height:" . ($size + 6) . "px;font-weight:bold;color:#{$ink};white-space:nowrap;" . ($center ? 'text-align:center;' : '') . '">' . $amount
            . ($currency !== '' ? '<span style="' . self::FONT . "font-size:{$small}px;font-weight:bold;\"> {$currency}</span>" : '') . '</div>';
    }

    private function dash(string $color, int $width = 92, bool $center = false): string
    {
        return '<table role="presentation" width="' . $width . '"' . ($center ? ' align="center"' : '') . ' cellspacing="0" cellpadding="0" style="width:' . $width . 'px;margin-top:4px;"><tr><td height="4" bgcolor="#' . $color . '" style="height:4px;line-height:4px;font-size:1px;background-color:#' . $color . ';">&nbsp;</td></tr></table>';
    }

    private function dotted(array $l, string $dot): string
    {
        return $this->text('<span style="color:#' . $dot . ';font-size:21px;line-height:17px;">&#9679;</span>&nbsp; ' . ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'], 17, true, 'ffffff', 24);
    }

    /** Lines that show one of these values, and the other lines. */
    private function split(array $lines, array $names): array
    {
        $in = fn ($l) => (bool) array_intersect($l['variables'], $names);

        return [array_values(array_filter($lines, $in)), array_values(array_filter($lines, fn ($l) => ! $in($l)))];
    }

    /** Commissions: the total on the left, the rates of the affiliate on the right. */
    private function drawCommission(array $lines, array $o): string
    {
        $t = $this->t;
        $total = array_shift($lines);
        [$status, $rates] = $this->split($lines, ['commission_status']);
        $right = $status ? '<div style="padding-bottom:5px;">' . $this->pill($status[0]['value'], $o['pill'], 17, 'center') . '</div>' : '';
        foreach ($rates as $i => $l) {
            $right .= ($i ? '<div style="border-top:1px solid #' . $t['panel'] . ';height:0;font-size:0;line-height:0;margin:5px 0;">&nbsp;</div>' : '') . $this->text($l['label'] . ($i ? ':' : ''), 17, ! $i, '000000', 21)
                . ($i ? $this->text($l['value'], 17, true, '000000', 21) : $this->money($l['value'], 32, $t['panel']));
        }
        [$w, $h] = $this->picture($o['slash']);

        return $this->panel($this->table('<td class="st" valign="middle" height="' . ($h - 28) . '" bgcolor="#' . $t['panel'] . '" style="height:' . ($h - 28) . 'px;background-color:#' . $t['panel'] . ';padding:14px 4px 14px 20px;">' . $this->text($total['label'], 19, true, 'ffffff', 25) . $this->money($total['value'], 56, 'ffffff', true) . $this->dash($t['pink'], 84)
            . '</td><td class="hs" width="' . $w . '" valign="top" bgcolor="#ffffff" style="width:' . $w . 'px;font-size:0;line-height:0;">' . $this->img($o['slash']) . '</td>'
            . '<td class="st cmr" width="204" valign="middle" style="width:204px;padding:2px 8px 2px 4px;">' . $right . '</td>', 'border:2px solid #' . $t['panel'] . ';', 'ffffff'), 8, 6);
    }

    /** One card for every referral activity; the activities are rows of data. */
    private function drawActivities(array $lines, array $o): string
    {
        $title = $lines[0]['variables'] ? null : array_shift($lines);
        $html = '';
        foreach ($this->data[$o['rows']] as $row) {
            $own = array_values(array_filter(array_map(fn ($l) => $this->line($l['raw'], (array) $row), $lines), fn ($l) => ! $l['empty']));
            [$name, $own] = $this->split($own, ['activity']);
            [$side, $facts] = $this->split($own, ['activity_amount', 'activity_basis']);
            $left = implode('', array_map(fn ($l) => $this->text($l['value'], 19, true, $this->t['panel'], 25), $name)) . implode('', array_map(fn ($l) => $this->text($this->said($l), 17, false, '111111', 22), $facts));
            $right = implode('', array_map(fn ($l) => in_array('activity_amount', $l['variables'], true) ? $this->money($l['value'], 27, $o['ink'], false, 21) : $this->text($l['value'], 17, false, '111111', 22), $side));
            $html .= '<div style="padding-top:8px;">' . $this->table('<td width="8" style="width:8px;padding:11px 0 11px 10px;"><table role="presentation" width="7" height="100%" cellspacing="0" cellpadding="0" style="width:7px;height:100%;"><tr><td bgcolor="#' . $o['bar'] . '" style="background-color:#' . $o['bar'] . ';border-radius:4px;font-size:1px;line-height:' . max(44, 22 * count($facts) + 22) . 'px;">&nbsp;</td></tr></table></td>'
                . '<td style="padding:8px 8px 9px 14px;">' . $this->table('<td class="st" valign="middle">' . $left . '</td><td class="st gap lft even" width="205" valign="middle" style="width:205px;border-left:1px solid #aab4cf;padding-left:22px;">' . $right . '</td>') . '</td>', 'border:1px solid #c9d0e2;border-radius:9px;', 'fbfbfd') . '</div>';
        }

        return $this->panel($this->table($this->cell(($title ? $this->text($title['value'], 21, true, $this->t['panel'], 28, 'padding-left:6px;') : '') . $html, 'padding:9px 9px 10px;border-radius:9px;', $o['back'])), 6, 7);
    }

    /** Payout: the amount on the left, status or details on the right. */
    private function drawPayout(array $lines, array $o): string
    {
        $t = $this->t;
        $total = array_shift($lines);
        [$status, $lines] = $this->split($lines, ['payout_status']);
        [$right, $rest] = $this->split($lines, $o['side'] ?? []);
        $pill = $status ? $this->pill($status[0]['value'], $o['pill'], $o['pill_size'] ?? 21) : '';
        $left = $this->text($total['label'], 19, true, 'ffffff', 26) . $this->money($total['value'], 50, 'ffffff', false, 21) . (empty($o['no_dash']) ? $this->dash($t['pink'], 88) : '');
        $dots = implode('', array_map(fn ($l) => $this->dotted($l, $o['dot'] ?? 'f7b21b'), $rest));

        if (isset($o['picture'])) { // bank transfer that failed
            $method = $right ? $this->table('<td width="70">' . $this->img($o['picture']) . '</td><td style="padding-left:12px;">' . implode('', array_map(fn ($l) => $this->text($l['value'], 17, true, 'ffffff', 24), $right)) . '</td>') : '';

            return $this->panel($this->table($this->cell($this->table('<td class="st">' . $left . '</td>' . ($method ? '<td class="st gap lft even" width="248" style="width:248px;border-left:1px solid #b9d6d2;padding-left:22px;">' . $method . '</td>' : ''))
                . ($dots !== '' ? '<div style="border-top:1px solid #b9d6d2;margin-top:12px;padding-top:9px;">' . $dots . '</div>' : ''), 'padding:14px 20px 12px 22px;border-radius:10px;', $t['panel'])), 8, 8);
        }
        $html = '';
        foreach ($right as $i => $l) {
            $html .= $i ? '<div style="border-top:1px solid #b3b9c2;margin-top:7px;padding-top:6px;">' . $this->text($this->named($l) . '&nbsp; ' . $l['value'], 17, false, '111111', 22) . '</div>'
                : $this->text($l['label'], 17, true, '000000', 22) . $this->money($l['value'], 29, $t['panel'], false, 19);
        }
        if (! isset($o['side_back'])) {
            return $this->panel($this->table('<td class="st" style="padding:16px 8px 17px 22px;">' . $left . $dots . '</td>' . ($pill ? '<td class="st" align="right" style="width:1%;padding:14px 18px 14px 14px;">' . $pill . '</td>' : ''), '', $t['panel']), 8, 8);
        }
        $pill = $pill === '' ? '' : ($html === '' ? '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:0 auto;"><tr><td>' . $pill . '</td></tr></table>' : '<table role="presentation" align="right" cellspacing="0" cellpadding="0"><tr><td>' . $pill . '</td></tr></table><div style="clear:both;height:4px;font-size:0;line-height:0;">&nbsp;</div>');

        return $this->panel($this->table('<td class="st" bgcolor="#' . $t['panel'] . '" style="background-color:#' . $t['panel'] . ';padding:17px 8px 17px 20px;">' . $left . ($dots ? '<div style="padding-top:6px;">' . $dots . '</div>' : '') . '</td>'
            . '<td class="st" width="' . ($html ? 250 : 232) . '" valign="middle" style="width:' . ($html ? 250 : 232) . 'px;padding:10px 12px;">' . $pill . $html . '</td>', "border:2px solid #{$t['panel']};", $o['side_back']), 8, 8);
    }

    /** How the affiliate is paid. */
    private function drawMethod(array $lines, array $o): string
    {
        [$aside, $lines] = $this->split($lines, ['processing_time']);
        [$name, $rest] = $this->split($lines, ['payout_method']);
        $title = $rest && ! $rest[0]['variables'] ? array_shift($rest)['value'] : '';
        $details = $this->text(implode('<br>', array_map(fn ($l) => ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'], $rest)), 17, false, '111111', 22);
        $method = $this->text($name[0]['value'] ?? '', $aside ? 17 : 19, true, '000000', 25);
        $head = $title !== '' ? $this->text($title, 19, true, '000000', 26, 'padding-bottom:3px;') : '';
        $html = $aside
            ? $this->table('<td class="st" valign="top" style="padding-right:10px;">' . $head . $this->table('<td width="62">' . $this->img('af-bank') . '</td><td>' . $method . $details . '</td>') . '</td><td class="st gap lft even" width="265" valign="top" style="width:265px;border-left:1px solid #b9c0c9;padding-left:20px;">'
                . $this->text($aside[0]['label'], 19, true, '000000', 26, 'padding-bottom:9px;') . $this->table('<td width="52">' . $this->img('af-clock') . '</td><td>' . $this->text($aside[0]['value'], 21, false, '000000', 27) . '</td>') . '</td>')
            : $head . $this->table('<td width="78" align="center">' . $this->img('af-bank', '', 'margin:0 auto;') . '</td><td style="padding-left:10px;">' . $method . '</td>' . ($rest ? '<td class="st gap lft even" width="260" style="width:260px;border-left:1px solid #b9c0c9;padding-left:28px;">' . $details . '</td>' : ''));

        return $this->panel($this->table($this->cell($html, 'padding:10px 14px 12px 16px;border-radius:9px;', $o['back'])), 7, 7);
    }

    /** Where the request is now. $states: ok, wait, next, clock, no, off */
    private function drawSteps(array $lines, array $o): string
    {
        $teal = $this->t['panel'];
        $look = ['ok' => ['af-step-ok', $teal], 'wait' => ['af-step-wait', 'c4600a'], 'next' => ['af-step-next', '777a80'], 'clock' => ['af-step-clock', 'c07a08'], 'no' => ['af-step-x-red', 'd6080d'], 'off' => ['af-step-x-grey', '505054']];
        $n = count($lines);
        $line = fn (?string $color) => '<div style="' . ($color ? "border-top:3px solid #{$color};" : '') . 'height:0;font-size:0;line-height:0;">&nbsp;</div>';
        $icons = $names = '';
        foreach ($lines as $i => $l) {
            $state = $o['states'][$i] ?? 'next';
            $after = $o['states'][$i + 1] ?? null;
            $icons .= '<td width="' . floor(100 / $n) . '%" style="padding:0;">' . $this->table('<td valign="middle">' . $line($i ? ($state === 'ok' || $n === 2 || $state === 'wait' || $state === 'no' ? $teal : 'c3c6ca') : null) . '</td><td width="' . $this->picture($look[$state][0])[0] . '">' . $this->img($look[$state][0]) . '</td><td valign="middle">'
                . $line($i < $n - 1 ? ($after === 'ok' || $n === 2 || $after === 'wait' || $after === 'no' ? $teal : 'c3c6ca') : null) . '</td>') . '</td>';
            $names .= '<td valign="top" align="center" style="padding:5px 0 0;">' . $this->text($l['value'], 17, true, $look[$state][1], 21, 'text-align:center;') . '</td>';
        }

        return $this->row('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;table-layout:fixed;"><tr>' . $icons . '</tr><tr>' . $names . '</tr></table>', '10px 0 10px');
    }

    /** The referral link in a box. */
    private function drawReferral(array $lines, array $o): string
    {
        $url = array_values(array_filter($lines, fn ($l) => $l['url'] !== ''))[0] ?? null;
        $title = $lines[0]['url'] === '' ? $lines[0]['value'] : '';
        $link = $url ? '<a class="lnk" href="' . e($url['url']) . '" style="color:#' . (empty($o['inside']) ? $this->t['panel'] : '000000') . ';text-decoration:none;">' . $url['value'] . '</a>' : '';
        $inside = ! empty($o['inside']);
        $html = ($inside && $title !== '' ? $this->text($title, 19, true, $this->t['panel'], 25) : '') . $this->text($link, 21, true, $this->t['panel'], 27, 'word-break:break-word;');

        return ($inside || $title === '' ? '' : $this->row($this->text($title, 21, true, '000000', 28), "9px {$this->t['text']}px 2px"))
            . $this->panel($this->table($this->cell($this->pictured($o['picture'], $html, '7fb0b5'), 'padding:' . ($inside ? 10 : 7) . 'px 12px ' . ($inside ? 10 : 7) . "px 6px;border:1px solid #{$o['border']};border-radius:7px;", $o['back'])), $inside ? 9 : 3, 5);
    }

    /** "A | B | C" with a picture for each word. */
    private function drawTrio(array $lines, array $o): string
    {
        $html = '';
        foreach ($cells = $this->columns($lines[0]) as $i => $word) {
            $html .= '<td class="st even nol" align="center" width="' . floor(100 / count($cells)) . '%" style="' . ($i ? 'border-left:1px solid #9fb9bc;' : '') . 'padding:2px 4px;"><table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:0 auto;"><tr><td style="padding-right:10px;">' . (isset($o['pictures'][$i]) ? $this->img($o['pictures'][$i]) : '') . '</td><td>' . $this->text($word, 17, true, $this->t['panel'], 24) . '</td></tr></table></td>';
        }

        return $this->panel($this->table($html), 9, 8);
    }

    /** Store credit: the movement, the balance and, below them, the dates. */
    private function drawVault(array $lines, array $o): string
    {
        $t = $this->t;
        $strip = $grid = '';
        $head = [];
        $columns = [];
        foreach ($lines as $l) {
            if (in_array('expiry_date', $l['variables'], true)) {
                $strip = '<tr><td class="bnd" colspan="2" bgcolor="#' . $o['strip'] . '" style="background-color:#' . $o['strip'] . ';padding:9px 14px 9px 44px;border-radius:0 0 8px 0;"><table role="presentation" cellspacing="0" cellpadding="0"><tr><td style="padding-right:18px;">' . $this->img('vt-cal-teal') . '</td><td style="border-left:1px solid #8ab4bb;padding-left:14px;">'
                    . $this->text($this->named($l) . ' <span style="font-size:21px;white-space:nowrap;">' . $l['value'] . '</span>', 17, true, $t['teal'], 27) . '</td></tr></table></td></tr>';
            } elseif (! $l['variables'] && str_contains($l['raw'], '|')) {
                $head = $this->columns($l);
            } elseif (in_array('expired_credits', $l['variables'], true)) {
                $grid = $this->cellsOf($l);
            } else {
                $columns[] = $l;
            }
        }
        if ($grid) {
            $row = fn (array $cells, bool $first, bool $last) => '<tr>' . implode('', array_map(fn ($c, $i) => '<td' . ($first ? '' : ' bgcolor="#ffffff"') . ' style="padding:' . ($first ? '4px' : '5px') . ' 2px 5px ' . ($i ? 5 : 8) . 'px;' . ($first ? '' : 'background-color:#ffffff;') . ($first || $last ? '' : 'border-bottom:1px solid #f3cdd6;') . '">' . $this->text($c, 17, true, $first ? $o['ink'] : '000000', 21) . '</td>', $cells, array_keys($cells))) . '</tr>';
            $table = $head ? $row($head, true, false) : '';
            foreach ($grid as $i => $cells) {
                $table .= $row($cells, false, $i === count($grid) - 1);
            }
            $strip = '<tr><td colspan="2" bgcolor="#' . $o['strip'] . '" style="background-color:#' . $o['strip'] . ';padding:7px 7px 9px 8px;border-radius:0 0 8px 0;">' . $this->table('<td class="hs" width="42" valign="top" style="padding-top:4px;">' . $this->img('vt-cal-red') . '</td><td><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $table . '</table></td>') . '</td></tr>';
        }
        $balance = array_pop($columns);
        $n = count($columns);
        $left = '';
        foreach ($columns as $i => $l) {
            $ink = $n === 1 || $i ? ($o['ink'] ?? $t['teal']) : '000000';
            $left .= '<td class="st lft even" width="' . floor(100 / $n) . '%" valign="middle" style="padding:0 6px;' . ($i ? 'border-left:1px solid #5f6670;' : '') . '">' . $this->text($l['label'], $n > 1 ? 17 : 19, true, '000000', 24, 'text-align:center;') . $this->money($l['value'], $n > 1 ? 27 : 46, $ink, false, $n > 1 ? 17 : 19, true) . '</td>';
        }
        $side = $n > 1 ? 206 : 226;

        return $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="width:100%;border-collapse:separate;background-color:#ffffff;border:2px solid #' . $t['teal'] . ';border-radius:10px;"><tr><td rowspan="' . ($strip ? 2 : 1) . '" width="20" bgcolor="#' . $t['pink'] . '" style="width:20px;background-color:#' . $t['pink'] . ';border-radius:7px 0 0 7px;font-size:1px;">&nbsp;</td>'
            . '<td class="st vtl" valign="middle" style="padding:12px 6px 12px 10px;">' . ($left !== '' ? $this->table($left) : '') . '</td><td class="st" width="' . $side . '" valign="middle" style="width:' . $side . 'px;padding:10px 9px 10px 0;">'
            . $this->table('<td class="hs" width="10" style="width:10px;border-left:1px solid #5f6670;font-size:1px;">&nbsp;</td>' . $this->cell($this->text($balance['label'], 17, true, '000000', 22, 'text-align:center;padding:0 12px;') . $this->money($balance['value'], $n > 1 ? 29 : 32, '000000', false, 17, true), 'padding:12px 6px 13px;border-radius:9px;', $o['pink'])) . '</td></tr>' . $strip . '</table>', 8, 8);
    }
}
