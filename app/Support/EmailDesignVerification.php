<?php

namespace App\Support;

/** Panels of the order verification, order hold, order intake and review emails. Used by EmailDesigns only. */
trait EmailDesignVerification
{
    /* ------------------------------------------------------------------ shared pieces */

    /** A date with its time on the next line: [date, time]. */
    private function when(?array $l): array
    {
        return array_pad(array_map('trim', preg_split('/<br\s*\/?>/', $l['value'] ?? '', 2)), 2, '');
    }

    /** A photo of a product or an item, only as wide as it is shown. */
    private function shot(string $url, int $width, string $style = '', string $class = 'fluid0'): string
    {
        $src = trim($url) !== '' ? ($this->src)(trim($url)) : '';

        return $src === '' || $src === 'missing-picture' ? '' : '<img src="' . e($src) . '" width="' . $width . '" class="' . $class . '" alt="" style="display:block;border:0;width:' . $width . 'px;height:auto;' . $style . '">';
    }

    /** A name whose short words with a hyphen ("T-shirt") stay together. */
    private function unbroken(string $name): string
    {
        return preg_replace('/(?<!\S)[\w]+-[\w]+(?!\S)/u', '<span style="white-space:nowrap;">$0</span>', e($name));
    }

    /** Text with a coloured bar on its left side. */
    private function barred(string $html, string $color, int $width = 6, int $pad = 16): string
    {
        return '<div style="border-left:' . $width . 'px solid #' . $color . ';padding:1px 0 2px ' . $pad . 'px;">' . $html . '</div>';
    }

    /** Label and value of a column; the value may be a status label. */
    private function fact(array $l, array $o): string
    {
        $pill = array_intersect_key($o['pills'] ?? [], array_flip($l['variables']));
        if ($pill) {
            return $this->text($l['label'], 17, true, $o['label'], 23) . '<div style="padding-top:2px;">' . $this->pill($l['value'], reset($pill)) . '</div>';
        }
        [$day, $time] = $this->when($l);
        $size = $o['size'] ?? 17;
        $nowrap = 'white-space:nowrap;';

        return $this->text($l['label'], 17, $o['label_bold'] ?? true, $o['label'], 23, $nowrap)
            . $this->text($day, $size, ! array_intersect($l['variables'], $o['light'] ?? []), $o['ink'] ?? '000000', $size + 7, mb_strlen($day) <= 20 ? $nowrap : 'word-break:break-word;')
            . ($time !== '' ? $this->text($time, $size, true, $o['ink'] ?? '000000', $size + 5) : '');
    }

    /** Facts next to each other: on a colour, or between two lines. */
    private function drawColumns(array $lines, array $o): string
    {
        $o += ['label' => $this->t['label']];
        $html = '';
        foreach (array_values($lines) as $i => $l) {
            $html .= '<td class="st lft even' . ($i ? ' gap' : '') . '" valign="top" style="' . ($i ? "border-left:1px solid #{$o['line']};padding-left:" . ($o['space'] ?? 16) . 'px;' : '') . 'padding-right:8px;">' . $this->fact($l, $o) . '</td>';
        }
        $html = $this->table($html);

        return isset($o['back'])
            ? $this->panel($this->table($this->cell($html, 'padding:12px 10px 13px 16px;border-radius:' . ($o['radius'] ?? 10) . 'px;', $o['back'])), 8, 8)
            : $this->panel('<div style="border-bottom:1px solid #' . $o['line'] . ';' . (empty($o['open']) ? "border-top:1px solid #{$o['line']};" : '') . 'padding:11px 0 14px 16px;">' . $html . '</div>', 6, 9);
    }

    /* ------------------------------------------------------------------ order verification */

    /** What the customer has to do, with the button. $o['view']: card (date card), wide (button on the right), date (date on the left) */
    private function drawTask(array $lines, array $o): string
    {
        $teal = $this->t['panel'];
        $date = $this->pick($lines, 'deadline_date');
        $title = $o['view'] === 'date' ? '' : $this->heading($lines);
        [$day, $time] = $this->when($date);
        $button = ! empty($o['with_button']) ? $this->button($o['with_button']) : '';
        $text = implode('', array_map(fn ($l) => $this->text($this->said($l, false, 'ffffff'), 17, false, 'ffffff', 23), $lines));
        $box = fn (string $html, string $pad = '18px 18px 20px 26px') => $this->panel($this->table($this->cell($html, "padding:{$pad};border-radius:10px;", $teal)), 9, 9);

        if ($o['view'] === 'date') {
            $left = $date ? '<td class="st even" width="210" valign="middle" style="width:210px;padding-right:16px;">' . $this->text($date['label'], 21, true, 'ffffff', 28) . $this->text($day, 27, true, 'ffffff', 34, 'white-space:nowrap;') . $this->text($time, 19, false, 'ffffff', 26) . '</td>' : '';

            return $box($this->table($left . '<td class="st even gap lft" valign="middle" style="' . ($left !== '' ? 'border-left:2px solid #ffffff;padding-left:24px;' : '') . '">' . $text . '<div style="padding-top:10px;">' . $button . '</div></td>'), '16px 16px 18px 22px');
        }
        if ($o['view'] === 'wide') {
            return $box($this->table('<td class="st even" valign="middle" style="padding-right:14px;">' . $this->text($title, 23, true, 'ffffff', 31) . $text . '</td>' . ($button !== '' ? '<td class="st even gap lft" valign="middle" align="right" style="width:1%;"><table role="presentation" cellspacing="0" cellpadding="0"><tr><td>' . $button . '</td></tr></table></td>' : '')), '14px 14px 17px 22px');
        }
        $card = $date ? '<td class="st even gap" width="205" valign="middle" style="width:205px;">' . $this->table($this->cell($this->img('ov-cal', '', 'margin:0 auto 8px;') . $this->text($date['label'], 19, true, '000000', 25, 'text-align:center;')
            . $this->text($day, 25, true, $teal, 33, 'text-align:center;white-space:nowrap;') . $this->text($time, 19, false, '000000', 26, 'text-align:center;'), 'padding:22px 8px 20px;text-align:center;border-radius:8px;', 'fee3ee')) . '</td>' : '';

        return $box($this->table('<td class="st even" valign="middle" style="padding-right:22px;">' . $this->text($title, 29, true, 'ffffff', 36, 'padding-bottom:9px;') . $text . '<div style="padding-top:16px;">' . $button . '</div></td>' . $card), '20px 18px 20px 26px');
    }

    /** "What happens next?" in the look of each design. */
    private function drawAfter(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        $lines = array_values($lines);
        $ink = $o['ink'] ?? $this->t['teal'];
        $html = $title !== '' ? $this->text($title, $o['size'] ?? 25, true, $ink, ($o['size'] ?? 25) + 8) . (isset($o['under']) ? '<div style="width:' . $o['under'] . 'px;border-top:4px solid #' . $this->t['pink'] . ';font-size:0;line-height:0;margin:3px 0 9px;">&nbsp;</div>' : '') : '';
        foreach ($lines as $i => $l) {
            $html .= ($i && isset($o['between']) ? $this->hr($o['between'], '12px 8px 12px 0') : '') . $this->text($this->said($l), 17, false, '111111', 23, $i && ! isset($o['between']) ? 'padding-top:' . ($o['space'] ?? 8) . 'px;' : '');
        }
        if (isset($o['picture'])) {
            [$w] = $this->picture($o['picture']);
            $html = $this->table('<td width="' . ($w + 22) . '" valign="top" style="width:' . ($w + 22) . 'px;padding-top:8px;">' . $this->img($o['picture']) . '</td><td valign="top">' . $html . '</td>');
        }
        if (isset($o['bar'])) {
            $html = $this->barred($html, $o['bar'] === 'pink' ? $this->t['pink'] : ($o['bar'] === 'teal' ? $this->t['teal'] : $o['bar']), $o['bar_width'] ?? 6, isset($o['picture']) ? 20 : 15);
        }
        if (! empty($o['with_button'])) {
            $html .= '<table role="presentation" align="right" cellspacing="0" cellpadding="0"><tr><td style="padding-top:8px;">' . $this->button($o['with_button']) . '</td></tr></table>';
        }
        if (! isset($o['back'])) {
            return $this->row($html, "12px {$this->t['text']}px 6px");
        }

        return ! empty($o['edge'])
            ? $this->panel($this->table($this->cell($html, "padding:15px 18px 17px 22px;border-left:8px solid #{$o['edge']};", $o['back'])), 12, 8)
            : $this->panel($this->table($this->cell($html, 'padding:14px 14px 16px;border-radius:' . ($o['radius'] ?? 10) . 'px;', $o['back'])), 9, 8);
    }

    private function drawDue(array $lines, array $o): string
    {
        $status = $this->pick($lines, 'verification_status');
        $date = $this->pick($lines, 'deadline_date');
        $title = $this->heading($lines) ?: ($date['label'] ?? '');
        [$day, $time] = $this->when($date);
        $html = $this->table('<td class="st even" valign="middle">' . $this->text($title, 19, true, '1a1a1a', 26) . '</td>' . ($status ? '<td class="st even gap lft" align="right" valign="middle" style="width:1%;">' . $this->pill($status['value'], ['5e2900', 'fbd18a', 'fbd18a', 'ov-clock']) . '</td>' : ''))
            . $this->text($day, 32, true, $this->t['teal'], 42, 'padding-top:4px;') . $this->text($time, 23, true, '000000', 30) . $this->others($lines);

        return $this->panel($this->table($this->cell($html, "padding:12px 13px 15px 19px;border:1px solid #c98a3c;border-left:9px solid #{$this->t['pink']};border-radius:8px;", 'fdf0da')), 9, 9);
    }

    /** The information we still need: name and explanation of each one. */
    private function drawAsked(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        $html = $this->text($title, 25, true, $this->t['teal'], 33, 'padding-bottom:4px;');
        $n = 0;
        foreach ((array) ($this->data['requested_information'] ?? []) as $row) {
            $html .= ($n ? $this->hr('c3cddd', '11px 0 11px 22px') : '') . $this->barred($this->text(e($row['name'] ?? ''), 21, true, $this->t['teal'], 27) . (filled($row['about'] ?? null) ? $this->text(e($row['about'])) : ''), $n % 2 ? $this->t['teal'] : $this->t['pink'], 8, 14);
            $n++;
        }
        foreach ($lines as $l) {
            if (! $l['empty'] && ! in_array('requested_name', $l['variables'], true)) {
                $html .= $this->text($this->said($l), 17, false, '111111', 23, 'padding-top:10px;');
            }
        }

        return $this->frame('<div style="padding:10px 16px 16px;">' . $html . '</div>', '1px solid #' . $this->t['teal'], 10, 8, 9);
    }

    private function drawPassed(array $lines, array $o): string
    {
        $teal = $this->t['panel'];
        $status = $this->pick($lines, 'verification_status');
        $at = $this->pick($lines, 'verified_at');
        [$day, $time] = $this->when($at);
        $left = ($status ? $this->beside($this->img('ov-check'), $this->text($status['label'], 17, false, 'ffffff', 23, 'white-space:nowrap;') . $this->text($status['value'], 27, true, 'ffffff', 33), 9) : '')
            . ($status && $at ? $this->hr('ffffff', '20px 0 18px', 2) : '')
            . ($at ? $this->text($at['label'], 17, false, 'ffffff', 23) . $this->text($day, 25, true, 'ffffff', 32) . $this->text($time, 19, true, 'ffffff', 26) : '');
        $right = '';
        foreach (array_values($lines) as $i => $l) {
            $right .= ($i ? $this->hr('a9aeb4', '23px 0 20px') : '') . $this->text($l['label'], 17, true, $this->t['teal'], 24) . $this->big($l['value'], 300, '000000', $i ? 23 : 27);
        }

        return $this->panel($this->table($this->cell($left, "padding:22px 18px 20px 19px;border-left:6px solid #{$this->t['pink']};", $teal, 'class="st" width="232"')
            . ($right !== '' ? $this->cell($right, 'padding:18px 14px 18px 20px;border:1px solid #b4b8bd;border-left:0;', 'ffffff', 'class="st"') : '')), 10, 10);
    }

    /** The reason, and below it what happened to the order. */
    private function drawRefused(array $lines, array $o): string
    {
        $reason = $this->pick($lines, 'decline_reason');
        $status = $this->pick($lines, 'order_status');
        $at = $this->pick($lines, 'order_cancelled_at');
        [$day, $time] = $this->when($at);
        $top = $reason ? '<div style="background-color:#fef0f0;padding:14px;">' . $this->table('<td class="st" width="232" valign="middle" style="width:232px;border-left:7px solid #b50100;padding-left:18px;">' . $this->beside($this->img('ov-warn'), $this->text($reason['label'], 25, true, '900b0e', 31), 14)
            . '</td><td class="st gap lft even" valign="middle" style="border-left:1px solid #c0504f;padding:10px 4px 10px 24px;">' . $this->text($reason['value'], 19, false, '111111', 25) . '</td>') . '</div>' : '';
        $under = $status || $at ? '<div style="background-color:#23272c;padding:12px 14px 14px 30px;">' . $this->table(($status ? '<td class="st even" valign="middle" style="padding-right:14px;">' . $this->text($status['label'], 17, false, 'ffffff', 23) . '<div style="padding-top:5px;">'
            . ($at ? $this->beside($this->img('ov-x'), $this->text($status['value'], 32, true, 'ffffff', 38), 14) : $this->text($status['value'], 32, true, 'ffffff', 38)) . '</div></td>' : '')
            . ($at ? '<td class="st gap lft even" width="238" valign="middle" style="width:238px;border-left:2px solid #ffffff;padding-left:40px;">' . $this->text($at['label'], 17, false, 'ffffff', 23) . $this->text($day, 23, true, 'ffffff', 30) . $this->text($time, 21, true, 'ffffff', 27) . '</td>' : '')) . '</div>' : '';

        return $this->panel('<div style="border:1px solid #23272c;padding:3px;">' . $top . $under . '</div>', 10, 12);
    }

    /** The deadline and the order status next to each other. */
    private function drawMissed(array $lines, array $o): string
    {
        $date = $this->pick($lines, 'deadline_date');
        $status = $this->pick($lines, 'order_status');
        [$day, $time] = $this->when($date);
        $right = $status ? $this->text($status['label'], 19, true, '7c1112', 26) . $this->beside($this->text($status['value'], 32, true, '8c0a0b', 40, 'white-space:nowrap;'), $this->img('ov-pause'), 13) : '';
        foreach ($lines as $l) {
            [$d, $t] = $this->when($l);
            $right .= $l['label'] === '' ? $this->text($l['value']) : $this->text($l['label'], 19, false, '111111', 26, 'padding-top:4px;') . $this->text($d, 23, true, '1b1b1f', 30) . ($t !== '' ? $this->text($t, 23, true, '1b1b1f', 30) : '');
        }

        return $this->panel($this->table(($date ? $this->cell($this->text($date['label'], 19, true, $this->t['teal'], 26) . $this->text($day, 32, true, '1b1b1f', 42, 'padding-top:4px;white-space:nowrap;') . $this->text($time, 32, true, '1b1b1f', 42), "padding:14px 10px 18px 21px;border:1px solid #a9adb2;border-top:6px solid #{$this->t['panel']};", 'f2f2f2', 'class="st" width="50%" valign="top"') : '')
            . ($right !== '' ? $this->cell($right, 'padding:14px 10px 18px 24px;border:1px solid #a9adb2;border-left:0;border-top:6px solid #940203;', 'feebef', 'class="st" width="50%" valign="top"') : '')), 10, 6);
    }

    /* ------------------------------------------------------------------ order hold */

    private function drawAffected(array $lines, array $o): string
    {
        $name = $this->pick($lines, 'item_name');
        $options = $this->pick($lines, 'item_options');
        $missing = $this->pick($lines, 'unavailable_quantity');
        $date = $this->pick($lines, 'restock_date');
        $title = $this->heading($lines);
        $photo = $this->shot((string) ($this->data['item_image'] ?? ''), 142, 'margin:0 auto;');
        $middle = ($name ? $this->text($name['value'], 21, true, '000000', 27) : '') . ($options ? $this->text($options['value'], 17, false, '111111', 23, 'padding-top:4px;') : '')
            . ($missing ? $this->text($missing['label'], 17, false, '111111', 23, 'padding-top:10px;') . $this->text($missing['value'], 25, true, '8c0a0b', 32) : '') . $this->others($lines);
        $card = $date ? '<td class="st gap lft even" width="170" valign="middle" style="width:170px;border-left:1px solid #b3b9c0;padding-left:10px;">' . $this->table($this->cell($this->img('oh-cal', '', 'margin:0 auto 9px;') . $this->text($date['label'], 17, false, 'ffffff', 23, 'text-align:center;') . $this->text($date['value'], 25, true, 'ffffff', 33, 'text-align:center;white-space:nowrap;'), 'padding:20px 4px 22px;text-align:center;border-radius:8px;', $this->t['panel'])) . '</td>' : '';

        return $this->frame('<div style="padding:9px 9px 14px;">' . $this->text($title, 27, true, $this->t['teal'], 35, 'padding-left:7px;') . $this->hr($this->t['teal'], '5px 5px 12px 7px', 2)
            . $this->table(($photo !== '' ? '<td class="st" width="146" valign="middle" align="center" style="width:146px;padding:4px 6px 4px 3px;">' . $photo . '</td>' : '') . '<td class="st gap lft pad" valign="middle" style="' . ($photo !== '' ? 'border-left:1px solid #b3b9c0;' : '') . 'padding:4px 4px 4px 14px;">' . $middle . '</td>' . $card) . '</div>', '1px solid #' . $this->t['teal'], 11, 9, 9);
    }

    /** Why the order waits, for every reason that is not a missing item. */
    private function drawWhy(array $lines, array $o): string
    {
        $reason = $this->pick($lines, 'hold_type');
        $html = $reason ? $this->text($reason['label'], 17, true, $this->t['teal'], 24) . $this->text($reason['value'], 25, true, '000000', 33) : '';
        foreach ($lines as $l) {
            $html .= $this->text($this->said($l), 17, false, '111111', 23, 'padding-top:6px;');
        }

        return $this->frame('<div style="padding:13px 16px 15px;">' . $html . '</div>', '1px solid #' . $this->t['teal'], 11, 9, 9);
    }

    private function drawReleased(array $lines, array $o): string
    {
        $at = $this->pick($lines, 'hold_released_at');
        $number = $this->pick($lines, 'order_number');
        [$day, $time] = $this->when($at);
        $left = ($number ? $this->text($number['label'], 19, true, $this->t['teal'], 26) . $this->big($number['value'], 300, '000000', 27) : '') . implode('', array_map(fn ($l) => $this->text($this->named($l) . ' ' . $l['value'], 17, false, '111111', 23), $lines));
        $right = $at ? $this->text($at['label'], 19, true, $this->t['teal'], 26) . $this->text($day, 25, true, '1b1b1f', 33) . $this->text($time, 19, false, '111111', 26) : '';

        return $this->panel('<div style="border-top:1px solid #dfe3ea;border-bottom:1px solid #b7bfd3;padding:9px 0 10px;">' . $this->table('<td class="st pad even" valign="middle" style="padding:0 10px 0 16px;">' . $left . '</td>'
            . ($right !== '' ? '<td class="st gap lft even" width="262" style="width:262px;border-left:1px solid #' . $this->t['teal'] . ';padding-left:17px;">' . $this->table($this->cell($right, 'padding:7px 10px 9px 17px;border-radius:9px;', 'daf3ef')) . '</td>' : '')) . '</div>', 6, 10);
    }

    private function drawRestocked(array $lines, array $o): string
    {
        $name = $this->pick($lines, 'item_name');
        $options = $this->pick($lines, 'item_options');
        $count = $this->pick($lines, 'available_quantity');
        $title = $this->heading($lines);
        $photo = $this->shot((string) ($this->data['item_image'] ?? ''), 180, 'margin:0 auto;');
        $html = $this->text($title, 25, true, $this->t['teal'], 33) . ($name ? $this->text($name['value'], 27, true, '000000', 33, 'padding-top:3px;') : '') . ($options ? $this->text($options['value'], 19, false, '111111', 26, 'padding-top:5px;') : '') . $this->others($lines)
            . ($count ? '<div style="padding-top:10px;">' . $this->table($this->cell($this->marked($this->img('oh-ok', '', 'margin:0 auto;'), $this->text($count['label'], 17, false, '111111', 23) . $this->text($count['value'], 25, true, $this->t['teal'], 32), $this->t['teal'], 60, 18), 'padding:6px 8px 8px 6px;border-radius:9px;', 'd2eee9')) . '</div>' : '');

        return $this->frame($this->table($this->cell($html, 'padding:10px 14px 12px 20px;', 'fee2e9', 'class="st pad"') . ($photo !== '' ? '<td class="st" width="230" align="center" valign="middle" style="width:230px;padding:14px 0;">' . $photo . '</td>' : '')), '1px solid #' . $this->t['teal'], 11, 9, 9);
    }

    /** A date on a teal strip with a calendar. */
    private function drawEstimate(array $lines, array $o): string
    {
        $l = $this->pick($lines, 'revised_estimate');
        if (! $l) {
            return '';
        }

        return $this->panel($this->table('<td width="74" align="right" valign="middle" style="width:74px;padding:13px 16px 13px 0;">' . $this->img('oh-cal2', '', 'margin-left:auto;') . '</td><td class="st pad" valign="middle" style="padding:12px 8px;"><div class="nol even" style="border-left:1px solid #ffffff;padding-left:16px;">' . $this->text($l['label'], 19, true, 'ffffff', 24, 'max-width:200px;') . '</div></td><td class="st pad lft bnd" align="right" valign="middle" style="padding:12px 22px 12px 8px;">' . $this->text($l['value'], 32, true, 'ffffff', 38, 'white-space:nowrap;') . '</td>', 'border-radius:9px;', $this->t['panel']), 9, 8);
    }

    /* ------------------------------------------------------------------ review */

    private function drawReview(array $lines, array $o): string
    {
        $name = $this->pick($lines, 'product_name');
        $options = $this->pick($lines, 'item_options');
        $rating = $this->pick($lines, 'rating');
        $comment = $this->pick($lines, 'review_comment');
        $title = $this->heading($lines);
        $photo = $this->shot((string) ($this->data['product_image'] ?? ''), 128, 'margin:0 auto;');
        $stars = '';
        for ($i = 1; $i <= 5; $i++) {
            $stars .= '<td style="padding-right:3px;">' . $this->img($i <= (int) round((float) ($this->data['rating'] ?? 0)) ? 'rv-on' : 'rv-off') . '</td>';
        }
        $facts = ($name ? $this->text($name['value'], 21, true, '000000', 27) : '') . ($options ? $this->text($options['value']) : '')
            . ($rating ? '<table role="presentation" cellspacing="0" cellpadding="0" style="margin:3px 0;"><tr>' . $stars . '<td style="padding-left:16px;">' . $this->text($rating['value']) . '</td></tr></table>' : '')
            . implode('', array_map(fn ($l) => $this->text($this->named($l) . ' ' . $l['value']), $lines));
        $html = $this->text($title, 23, true, $this->t['teal'], 31, 'padding-bottom:7px;')
            . $this->table(($photo !== '' ? '<td class="st" width="150" valign="middle" style="width:150px;padding:0 18px 0 12px;">' . $this->table($this->cell($photo, 'padding:3px;', 'ffffff', 'align="center"')) . '</td>' : '') . '<td class="st gap lft even" valign="top" style="' . ($photo !== '' ? 'border-left:1px solid #a9b4cf;padding-left:16px;' : '') . '">' . $facts . '</td>');
        $photos = '';
        foreach (array_slice((array) ($this->data['review_photos'] ?? []), 0, 4) as $url) {
            $shown = $this->shot((string) $url, 114, 'border:2px solid #ffffff;border-radius:6px;', 'rvp');
            $photos .= $shown !== '' ? '<td style="padding-right:9px;">' . $shown . '</td>' : '';
        }
        $this->css['rvp'] = '.rvp{width:66px!important}';
        $html .= $comment || $photos !== '' ? $this->hr('b9c3da', '10px 4px 8px 0') . ($comment ? $this->text($comment['value']) : '') . ($photos !== '' ? '<table role="presentation" cellspacing="0" cellpadding="0" style="margin-top:9px;"><tr>' . $photos . '</tr></table>' : '') : '';

        return $this->panel($this->table($this->cell($html, 'padding:8px 14px 14px 18px;border-radius:10px;', $this->t['grey'])), 8, 8);
    }

    /** A title with a short line below it. */
    private function drawTitle(array $lines, array $o): string
    {
        return $this->row($this->text($lines[0]['value'], 23, true, '000000', 30) . '<div style="width:62px;border-top:5px solid #' . $this->t['teal'] . ';font-size:0;line-height:0;">&nbsp;</div>', "5px {$this->t['text']}px 1px");
    }

    /** The points on the teal side and the coupon on the light side; one of them alone fills the box. */
    private function drawRewards(array $lines, array $o): string
    {
        $teal = $this->t['panel'];
        $points = $this->pick($lines, 'points_earned');
        $value = $this->pick($lines, 'coupon_value');
        $code = $this->pick($lines, 'coupon_code');
        $until = $this->pick($lines, 'coupon_expiry');
        $has = fn (string $v) => filled($this->data[$v] ?? null);
        $title = $this->heading($lines);
        $texts = array_values(array_column($lines, 'value')); // credited, next order, single use
        $center = 'text-align:center;';
        $left = $has('points_earned') && $points ? $this->img('rv-star', '', 'margin:0 auto 2px;') . $this->text($points['value'], 48, true, 'ffffff', 52, $center) . $this->text($points['label'], 23, true, 'ffffff', 30, $center) . $this->text($texts[0] ?? '', 17, false, 'ffffff', 23, $center) : '';
        $right = $has('coupon_code') && $code ? $this->text($value['value'] ?? '', 38, true, $this->t['pink'], 43, $center) . $this->text($texts[1] ?? '', 21, true, '000000', 26, $center)
            . '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:4px auto 5px;border-collapse:separate;"><tr><td bgcolor="#ffffff" align="center" style="background-color:#ffffff;border:1px solid #' . $teal . ';border-radius:8px;padding:2px 34px 4px;">' . $this->text($code['label'], 17, true, '000000', 21, $center) . $this->text($code['value'], 25, true, $teal, 29, $center . 'white-space:nowrap;') . '</td></tr></table>'
            . ($until ? $this->text($this->named($until) . ' ' . $until['value'], 17, true, '000000', 22, $center) : '') . $this->text($texts[2] ?? '', 17, false, '111111', 22, $center) : '';
        if ($left === '' && $right === '') {
            return '';
        }
        $head = $title !== '' ? $this->drawTitle([['value' => $title]], []) : '';
        if ($left === '' || $right === '') {
            return $head . $this->panel($this->table($this->cell($left . $right, 'padding:14px 12px 16px;border-radius:10px;', $left !== '' ? $teal : 'fae6ec')), 8, 6);
        }

        return $head . $this->slanted([[$left, $teal, '', '12px 34px 14px 4px'], [$right, 'fae6ec', 292, '8px 6px 10px 6px']], [[$teal, 44.5], [$this->t['pink'], 46], ['fae6ec', 100]], 174, $this->t['pink'], 108);
    }

    /** A link on the left and the button on the right. */
    private function drawMore(array $lines, array $o): string
    {
        $links = implode('<br>', array_map(fn ($l) => ($l['url'] ?? '') !== '' ? '<a href="' . e($l['url']) . '" style="color:#' . $this->t['link'] . ';text-decoration:underline;font-weight:bold;">' . $l['value'] . '</a>' : $l['value'], $lines));

        return ! empty($o['with_button']) ? $this->noteAndButton([['value' => $links]], $o['with_button']) : $this->row($this->text($links), "8px {$this->t['text']}px");
    }

    /* ------------------------------------------------------------------ order intake */

    /** Name, email, number and phone in two columns. */
    private function drawPerson(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        $lines = array_values($lines);
        $teal = $this->t['teal'];
        $columns = [[], []];
        foreach ($lines as $i => $l) {
            $columns[$i % 2][] = $l;
        }
        $part = function (array $rows) use ($o, $teal) {
            $html = '';
            foreach ($rows as $i => $l) {
                $html .= ($i ? (isset($o['between']) ? $this->hr($o['between'], '7px 22px 6px 0') : '<div style="height:6px;font-size:0;line-height:0;">&nbsp;</div>') : '') . $this->text($l['label'], 17, true, '000000', 22) . $this->text(str_replace('@', '@<wbr>', $l['value']), 19, true, $teal, 25, 'word-break:break-word;');
            }

            return $html;
        };
        $html = $this->text($title, 23, true, $teal, 30, 'padding-bottom:5px;') . $this->table('<td class="st even" width="47%" valign="top" style="padding:0 6px 0 12px;">' . $part($columns[0]) . '</td>'
            . ($columns[1] ? '<td class="st gap lft even" valign="top" style="border-left:1px solid #a9b4bd;padding-left:' . (isset($o['border']) ? 22 : 30) . 'px;">' . $part($columns[1]) . '</td>' : ''));

        return isset($o['border'])
            ? $this->frame('<div style="padding:5px 14px 13px;">' . $html . '</div>', '1px solid #' . $teal, 10, 8, 8)
            : $this->panel($this->table($this->cell($html, 'padding:7px 14px 11px;border-radius:9px;', $o['back'])), 8, 5);
    }

    /** Where the items were handed over, and who did it. $o['view']: boxes or strip */
    private function drawHanded(array $lines, array $o): string
    {
        $store = $this->pick($lines, 'pickup_location_name');
        $address = $this->pick($lines, 'pickup_address');
        $title = $this->heading($lines);
        $teal = $this->t['teal'];
        $strip = $o['view'] === 'strip';
        $place = $this->text($title, 17, true, '000000', 22) . ($store ? $this->text($store['value'], $strip ? 17 : 19, true, $teal, $strip ? 23 : 25, $strip && mb_strlen($store['value']) <= 20 ? 'white-space:nowrap;' : '') : '') . ($address ? $this->text($address['value'], 17, false, '111111', 22) : '');
        if ($strip) {
            $html = '<td class="st even" valign="middle" style="padding-right:8px;">' . $this->beside($this->sized('oi-pin', 27), $place, 10) . '</td>';
            foreach ($lines as $l) {
                $html .= '<td class="st gap lft even" valign="middle" style="border-left:1px solid #c9b3c1;padding-left:9px;padding-right:4px;">' . $this->beside($this->sized('oi-person', 23), $this->text($l['label'], 17, true, '000000', 22, 'white-space:nowrap;') . $this->text($l['value'], 17, true, $teal, 22, mb_strlen($l['value']) <= 15 ? 'white-space:nowrap;' : ''), 7) . '</td>';
            }

            return $this->panel($this->table($this->cell($this->table($html), "padding:11px 2px 12px 12px;border-left:8px solid #{$this->t['pink']};border-radius:6px;", 'fdecf4')), 7, 7);
        }
        $people = '';
        foreach (array_values($lines) as $i => $l) {
            $people .= ($i ? $this->hr('bcc8d8', '6px 0') : '') . $this->table('<td width="60" valign="middle" style="width:60px;padding-left:10px;">' . $this->img('oi-person') . '</td><td valign="middle">' . $this->text($l['label'], 17, true, '000000', 22) . $this->text($l['value'], 19, true, $teal, 24) . '</td>');
        }
        $edge = "border:1px solid #{$teal};border-radius:8px;";
        $left = '<td width="58" valign="middle" style="width:58px;">' . $this->img('oi-pin') . '</td><td valign="middle" style="border-left:1px solid #' . $teal . ';padding-left:14px;">' . $place . '</td>';

        return $this->panel($this->table('<td class="st even" width="52%" valign="top" style="padding-right:5px;">' . $this->table($this->cell($this->table($left), "padding:13px 8px 13px 18px;height:92px;{$edge}", 'e5f4eb', 'height="92"')) . '</td>'
            . ($people !== '' ? '<td class="st gap even" valign="top" style="padding-left:5px;">' . $this->table($this->cell($people, "padding:8px 10px;height:102px;{$edge}", 'ffffff', 'height="102"')) . '</td>' : '')), 7, 7);
    }

    /** The items we received, one row each. */
    private function drawIntake(array $lines, array $o): string
    {
        $teal = $this->t['panel'];
        $head = array_pad($this->columns($lines[0]), 2, '');
        $titles = array_pad(isset($lines[1]) ? $this->columns($lines[1]) : [], 4, '');
        $line = '#a9b0c4';
        // On a phone every item is a small list, and the titles stand in front of the values.
        $this->css['itk'] = '.ith{display:none!important}.itk{display:block!important;width:auto!important;padding:3px 14px!important}.itk:last-child{padding-bottom:10px!important}.itd{border-left:0!important;padding:0!important}.itd div{text-align:left!important}.itl{display:inline!important}.itk0{padding-top:10px!important}';
        $wide = ['', ' width="84"', ' width="108"', ' width="78"'];
        $html = '<tr class="ith">';
        foreach ($titles as $i => $t) {
            $html .= '<td class="ith" valign="middle" bgcolor="#dfe1e5"' . $wide[$i] . ' style="background-color:#dfe1e5;padding:4px 4px 5px ' . ($i ? 6 : 14) . 'px;"><div style="' . ($i ? "border-left:1px solid {$line};padding-left:8px;" : '') . '">' . $this->text($t, 17, true, '000000', 21) . '</div></td>';
        }
        $html .= '</tr>';
        foreach (array_values((array) ($this->data['intake_items'] ?? [])) as $n => $it) {
            $photo = $this->shot((string) ($it['image'] ?? ''), 70, 'border-radius:6px;');
            $name = $this->text($this->unbroken($it['name'] ?? ''), 17, true, '000000', 22) . (filled($it['options'] ?? null) ? $this->text(e($it['options']), 17, false, '111111', 22) : '');
            $said = fn (int $i) => '<span class="itl" style="display:none;mso-hide:all;font-size:17px;font-weight:bold;color:#000000;">' . $titles[$i] . ': </span>';
            $cells = [
                $photo !== '' ? $this->table('<td width="82" valign="middle" style="width:82px;">' . $photo . '</td><td valign="middle">' . $name . '</td>') : $name,
                $this->text($said(1) . e($it['condition'] ?? ''), 17, false, '111111', 22),
                $this->text($said(2) . e($it['notes'] ?? ''), 17, false, '111111', 22, 'word-break:break-word;'),
                $this->text($said(3) . e((string) ($it['quantity'] ?? '')), 23, true, $teal, 30, 'text-align:center;'),
            ];
            $back = $n % 2 ? 'eceef1' : 'ffffff';
            $html .= '<tr>';
            foreach ($cells as $i => $c) {
                $html .= '<td class="itk itk' . $i . '" valign="middle" bgcolor="#' . $back . '"' . $wide[$i] . ' style="background-color:#' . $back . ';padding:5px 4px 5px ' . ($i ? 6 : 14) . 'px;"><div class="itd" style="' . ($i ? "border-left:1px solid {$line};padding:18px 0 18px 8px;" : '') . '">' . $c . '</div></td>';
            }
            $html .= '</tr>';
        }

        return $this->frame($this->table($this->cell($this->text($head[0], 25, true, 'ffffff', 32), 'padding:3px 8px 4px 15px;', $teal) . $this->cell($this->text($head[1], 21, true, 'ffffff', 28, 'text-align:right;white-space:nowrap;'), 'padding:3px 12px 4px 8px;', $teal, 'align="right"'))
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>', "1px solid #{$teal}", 9, 7, 8);
    }

    private function drawPickedup(array $lines, array $o): string
    {
        $teal = $this->t['panel'];
        $date = $this->pick($lines, 'handed_at');
        $number = $this->pick($lines, 'order_number');
        $count = $this->pick($lines, 'items_count');
        [$day, $time] = $this->when($date);
        $left = $date ? $this->text($date['label'], 21, true, '000000', 28) . $this->text($day, 32, true, $teal, 39) . ($time !== '' ? $this->text($time, 23, true, '000000', 30) : '') : '';
        $center = 'text-align:center;';
        $right = ($number ? $this->text($number['value'], 19, false, 'ffffff', 26, $center . 'white-space:nowrap;') : '') . ($count ? $this->text($count['value'], 46, true, 'ffffff', 52, $center) . $this->text($count['label'], 23, true, 'ffffff', 29, $center) : '');

        return $this->slanted([[$left, 'efefef', '', '10px 6px 14px 30px'], [$right, $teal, 270, '12px 8px 12px 12px']], [['efefef', 53.5], [$this->t['pink'], 55], [$teal, 100]], 130, $this->t['pink'], 113);
    }

    private function drawCollected(array $lines, array $o): string
    {
        $title = $this->heading($lines);
        $word = trim(preg_replace('/^\D*\d*\s*/', '', $this->said(array_values(array_filter($lines, fn ($l) => in_array('items_picked_up', $l['variables'], true)))[0] ?? ['label' => '', 'value' => 'picked up', 'variables' => []]))) ?: 'picked up';
        $html = '<div style="padding:7px 12px 0;">' . $this->text($title, 25, true, '000000', 32) . '<div style="width:58px;border-top:5px solid #' . $this->t['teal'] . ';font-size:0;line-height:0;margin:3px 0 4px;">&nbsp;</div></div>';
        foreach (array_values((array) ($this->data['intake_items'] ?? [])) as $n => $it) {
            $photo = $this->shot((string) ($it['image'] ?? ''), 72, 'margin:0 auto;');
            $html .= ($n ? $this->hr('bfc8dc', '0 8px') : '') . $this->table(($photo !== '' ? '<td width="112" valign="middle" align="center" style="width:112px;padding:6px 10px 6px 14px;">' . $photo . '</td>' : '') . '<td class="st even" valign="middle" style="padding:8px 8px 8px ' . ($photo !== '' ? 6 : 16) . 'px;">' . $this->text($this->unbroken($it['name'] ?? ''), 19, true, '000000', 25) . (filled($it['options'] ?? null) ? $this->text(e($it['options']), 17, false, '111111', 23) : '')
                . '</td><td class="st even lft" align="right" valign="middle" style="width:1%;padding:6px 12px 6px 6px;"><table role="presentation" cellspacing="0" cellpadding="0"><tr><td>' . $this->pill(e((string) ($it['quantity'] ?? '')) . ' ' . $word, [$this->t['teal'], 'dbf5e5', 'dbf5e5', null, 7], 19) . '</td></tr></table></td>');
        }

        return $this->panel($this->table($this->cell($html, 'padding:0 0 8px;border-radius:9px;', 'f1f1f1')), 7, 8);
    }
}
