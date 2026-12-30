<?php

namespace App\Support;

/**
 * The approved designs of the customer emails. The starting texts are in resources/email/designs.php, the
 * pictures in public/images/email (sizes in resources/email/pictures.php).
 *
 * Everything the customer reads is in the template the admin edits. The message is a list of blocks
 * separated by an empty line; each block keeps the look of the block it came from in the starting text:
 *   - a sentence is a paragraph
 *   - "Label: {{value}}" lines are details; a line is left out when its value is empty
 *   - "[Text](link)" is a link, or a button when it is alone on its line; "**text**" is bold
 *   - "✓ text" and "⊖ text" get the matching icon; "A | B" are columns
 */
final class EmailDesigns
{
    use EmailDesignMoney;
    use EmailDesignOrders;
    use EmailDesignPanels;
    use EmailDesignVerification;

    private const FONT = 'font-family:Arial,Helvetica,sans-serif;';

    private const INK = '33383f';

    private const REFUND_PICTURES = ['card_refund' => 'or-card', 'paypal_refund' => 'or-card', 'bank_refund' => 'or-card', 'other_refund' => 'or-card', 'cash_refund' => 'or-wallet', 'gift_card_refund' => 'or-wallet', 'store_credit_refund' => 'or-wallet', 'voucher_refund' => 'or-ticket'];

    private static ?array $designs = null;

    private static ?array $pictures = null;

    /** @var callable(string): string */
    private $src;

    private array $t;

    private function __construct(private readonly string $key, private readonly array $design, private readonly array $data, callable $src)
    {
        $this->t = $design['colors'] + ['label' => '111111', 'grey' => 'eef0f4', 'inset' => 12, 'text' => 16, 'radius' => 10];
        $this->src = $src;
    }

    public static function all(): array
    {
        return self::$designs ??= array_merge(...array_map(
            fn ($file) => require resource_path("email/{$file}.php"),
            ['designs', 'designs_rewards', 'designs_service', 'designs_money', 'designs_orders', 'designs_verification'],
        ));
    }

    public static function has(?string $event): bool
    {
        return $event !== null && isset(self::all()[$event]);
    }

    /** The starting content of a designed template (what "Restore" brings back). */
    public static function content(string $event, string $audience): ?array
    {
        if (! $d = self::all()[$event] ?? null) {
            return null;
        }
        $greeting = $audience === 'business' ? 'Hi {{business_name}},' : 'Hi {{first_name}},';

        return [
            'subject' => $d['subject'],
            'heading' => $d['heading'],
            'body_text' => implode("\n\n", [$greeting, ...array_column($d['blocks'], 1)]),
            'button_text' => $d['button'][0] ?? null,
            'button_url' => isset($d['button']) ? '{{' . $d['button'][1] . '}}' : null,
            'footer_text' => $d['footer'] ?? "Need assistance? [Contact support]({{support_url}})\nMecarvi Embroidery",
        ];
    }

    /** Starting sentences that change with the situation, e.g. "changed" instead of "reset". Edited sentences stay as they are. */
    public static function word(?string $text, array $data): string
    {
        return str_replace(array_keys($data['wording'] ?? []), array_values($data['wording'] ?? []), str_replace("\r", '', (string) $text));
    }

    /**
     * @param  array{heading: string, body: string, button_text: string, button_url: string, footer: string, preview: string, image: string, logo: string}  $parts
     * @param  callable(string): string  $src  address of a picture in public/images/email
     */
    public static function render(string $event, array $parts, array $data, callable $src): string
    {
        return (new self($event, self::all()[$event], $data, $src))->page($parts);
    }

    /* ------------------------------------------------------------------ page */

    private function page(array $p): string
    {
        $t = $this->t;
        $wide = $t['inset'] > 20; // membership emails: the header fills the card
        $name = $this->design['art'];
        $header = $p['logo'] !== ''
            ? $p['logo']
            : ($p['logo'] === '' && empty($p['hide_logo']) ? $this->img($name . '-header', 'Mecarvi Embroidery', 'width:100%;height:auto;' . self::FONT . 'font-size:21px;font-weight:bold;color:#e6007e;') : '');
        $html = $header === '' ? '' : $this->row($header, $wide ? '0' : '12px 12px 0');
        if ($p['image'] !== '') {
            $html .= $this->row('<img src="' . e($p['image']) . '" alt="" style="display:block;width:100%;height:auto;border:0;">', "14px {$t['inset']}px 0");
        }

        $icon = $this->picture($name . '-icon');
        // "First line | second line": the second line is coloured.
        [$first, $second] = array_pad(array_map('trim', explode('|', $p['heading'], 2)), 2, '');
        $title = '<h1 style="margin:0;' . self::FONT . 'font-size:21px;line-height:26px;font-weight:bold;color:#000000;">' . e($first) . '</h1>';
        $hero = $this->design['hero'] ?? null;
        $status = $hero === 'status' && $second !== '' ? $this->pill(e($second), $this->design['status']) : '';
        $second = $second === '' || $status !== '' ? '' : $this->text(e($second), $hero === 'large' ? 21 : 19, true, $this->design['second'] ?? $t['teal'], 26);
        $html .= $this->row($hero === 'above' ? $this->table('<td' . ($icon ? ' width="' . ($icon[0] + 12) . '">' . $this->img($name . '-icon') . '</td><td' : '') . '>' . $second . '</td>') . '<div style="padding-top:6px;">' . $title . '</div>'
            : ($hero === 'center' ? '<div align="center" style="text-align:center;">' . $this->img($name . '-icon', '', 'margin:0 auto 8px;') . $title . $second . '</div>'
            : ($status !== '' ? $this->table('<td class="st" valign="middle" style="padding-right:12px;">' . $title . '</td><td class="st gap" align="right" valign="middle" style="width:1%;">' . $status . '</td>')
            : ($hero ? $this->table('<td valign="middle" style="padding-right:12px;">' . $title . $second . '</td>' . ($icon ? '<td width="' . $icon[0] . '" align="right" valign="middle">' . $this->img($name . '-icon', '', '', empty($this->design['small_icon']) ? 'hero' : 'fluid0') . '</td>' : ''))
            : ($icon
            ? $this->table('<td width="' . ($icon[0] + 14) . '" valign="middle">' . $this->img($name . '-icon') . '</td><td valign="middle"' . (isset($this->design['divider']) ? ' style="border-left:1px solid #' . $this->design['divider'] . ';padding-left:22px;"' : '') . '>' . $title . $second . '</td>')
            : $title . $second)))), "14px {$t['text']}px " . (empty($t['rule']) ? '8px' : '12px'));
        if (! empty($t['rule'])) {
            $html .= $this->row('<div style="height:4px;line-height:4px;font-size:1px;background:#' . $t['pink'] . ';' . (isset($this->design['short']) ? 'width:' . $this->design['short'] . '%;' : '') . '">&nbsp;</div>', "0 {$t['text']}px 10px");
        }
        $html .= $this->blocks($p);

        $footer = array_map(fn ($l) => $this->slantedHelp(str_replace('font-weight:inherit', empty($t['bold_link']) ? 'font-weight:inherit' : 'font-weight:bold', $this->inline($l))), $this->texts($p['footer']));
        if (! empty($t['plain_link'])) {
            $footer = str_replace('text-decoration:underline', 'text-decoration:none', $footer);
        }
        if (($t['bold_footer'] ?? '') === 'last' && $footer) {
            $footer[] = '<strong>' . array_pop($footer) . '</strong>';
        }
        $line = empty($t['no_line']) ? 'border-top:1px solid #' . ($t['foot'] ?? 'dde0e7') . ';' : '';
        $html .= $this->row('<div style="' . $line . 'padding-top:16px;">' . $this->text(implode('<br>', $footer), 17, ($t['bold_footer'] ?? '') === 'all', '000000', 23) . '</div>', "20px {$t['text']}px 28px");

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light"><meta name="supported-color-schemes" content="light"><style>'
            . 'body{margin:0;padding:0;-webkit-text-size-adjust:100%}img{border:0}table{border-spacing:0}'
            . '@media(max-width:620px){.page{padding:12px 8px!important}.st{display:block!important;width:100%!important;box-sizing:border-box!important;height:auto!important}'
            . '.hs{display:none!important}.gap{padding-top:10px!important}.wide{width:100%!important}.fluid{width:100%!important;height:auto!important}'
            . '.even{padding-left:0!important;padding-right:0!important}.bnd{padding-top:10px!important;padding-bottom:10px!important}.digit{padding:0 2px!important}.digit-box{width:38px!important}.pad{padding-left:16px!important;padding-right:16px!important}.lft{text-align:left!important;border-left:0!important}.wrap{word-break:break-word!important}.hero{width:104px!important;height:auto!important}.nol{border-left:0!important}.tkl{width:122px!important}.amt{font-size:19px!important;line-height:25px!important;white-space:nowrap!important}.ppr{padding:12px 10px!important}.cmr{padding:10px 20px 14px!important}.vtl{padding-bottom:0!important}.lnk{font-size:17px!important}' . implode('', $this->css) . '}'
            . '</style></head><body style="margin:0;padding:0;background:#' . $t['page'] . ';">'
            . '<div style="display:none;max-height:0;overflow:hidden;">' . e($p['preview']) . '</div>'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#' . $t['page'] . '" style="background:#' . $t['page'] . ';"><tr><td class="page" align="center" style="padding:28px 12px;">'
            . '<table role="presentation" class="wide" width="600" cellspacing="0" cellpadding="0" bgcolor="#ffffff" style="width:600px;max-width:600px;background:#ffffff;">'
            . preg_replace('/<strong(?: style="([^"]*)")?>/', '<strong style="font-weight:bold;$1">', $html) . '</table></td></tr></table></body></html>';
    }

    /** The message: every block with the look of the block it came from. */
    private function blocks(array $p): string
    {
        $button = $p['button_text'] !== '' && $p['button_url'] !== '' ? [$p['button_text'], $p['button_url']] : null;
        $place = $this->design['place'] ?? 'beside';
        $blocks = $this->matched($p['body']);
        $out = '';
        $second = null; // the outlined button next to the main one

        foreach ($blocks as $i => $b) {
            if ($b['type'] === 'p' && count($b['lines']) === 1 && ($b['lines'][0]['url'] ?? '') !== '') {
                $second = $b['lines'][0];
                unset($blocks[$i]);
            }
        }
        $blocks = array_values($blocks);
        $paragraphs = array_keys(array_filter($blocks, fn ($b) => $b['type'] === 'p'));
        $last = $paragraphs && end($paragraphs) === count($blocks) - 1 ? end($paragraphs) : null;
        if ($last !== null && ! empty($this->design['after']) && in_array($last - $this->design['after'], array_slice($paragraphs, 1), true)) {
            $last -= $this->design['after']; // sentences below the button
        }
        // The button inside a box: only while that box is still in the message.
        $inPanel = $place === 'panel' && array_filter($blocks, fn ($b) => in_array($b['type'], ['reset', 'redeem'], true) || ! empty($b['options']['holds_button']));

        for ($i = 0; $i < count($blocks); $i++) {
            $b = $blocks[$i];
            if ($i === $last && $button && ! $second && $i > 0 && ! $inPanel) {
                if ($place === 'before_last') {
                    $out .= $this->buttons($button, null, $this->design['align'] ?? 'right');
                    $button = null;
                } elseif ($place === 'beside') {
                    $out .= $this->noteAndButton($b['lines'], $button);
                    $button = null;

                    continue;
                }
            }
            if ($b['type'] === 'half') {
                $right = ($blocks[$i + 1]['type'] ?? '') === 'half' ? $blocks[++$i] : null;
                $out .= $this->halves($b, $right);

                continue;
            }
            $next = $blocks[$i + 1]['type'] ?? '';
            if ($inPanel && ! empty($b['options']['holds_button'])) {
                $b['options']['with_button'] = $button;
            }
            $out .= $b['type'] === 'reset' ? $this->reset($b['lines'], $inPanel ? $button : null)
                : $this->{'draw' . ucfirst($b['type'])}($b['lines'], $b['options'] + ['next' => $next, 'first' => $i === 0]);
        }

        return $out . ($button && ! $inPanel ? $this->buttons($button, $second, $this->design['align'] ?? 'right') : ($second ? $this->buttons(null, $second, 'left') : ''));
    }

    /** @return list<array{type: string, options: array, lines: list<array>}> */
    private function matched(string $body): array
    {
        $defaults = [];
        foreach ($this->design['blocks'] as $i => $b) {
            $defaults[$i] = ['type' => $b[0], 'options' => $b[2] ?? [], 'lines' => $this->texts(self::word($b[1], $this->data))];
        }
        $blocks = array_map(fn ($b) => $this->texts($b), preg_split('/\n[ \t]*\n+/', trim($body)) ?: []);
        $blocks = array_values(array_filter($blocks));

        // 1: the same block, maybe with some words changed
        $links = [];
        foreach ($blocks as $b => $lines) {
            foreach ($defaults as $d => $default) {
                if ($default['type'] !== 'p' && ($score = $this->likeness($lines, $default['lines'])) >= 2) {
                    $links[] = [$score, -abs($b - $d - 1), $b, $d];
                }
            }
        }
        rsort($links);
        $match = $used = [];
        foreach ($links as [, , $b, $d]) {
            if (! isset($match[$b]) && ! isset($used[$d])) {
                $match[$b] = $d;
                $used[$d] = true;
            }
        }
        // 2: a block whose words were all replaced keeps the look of the block that is missing
        foreach ($blocks as $b => $lines) {
            if (isset($match[$b]) || (count($lines) === 1 && ! $this->line($lines[0])['label'])) {
                continue;
            }
            foreach ($defaults as $d => $default) {
                if ($default['type'] !== 'p' && ! isset($used[$d]) && abs($b - $d - 1) <= 1) {
                    $match[$b] = $d;
                    $used[$d] = true;
                    break;
                }
            }
        }

        $out = [];
        foreach ($blocks as $b => $lines) {
            $d = isset($match[$b]) ? $defaults[$match[$b]] : null;
            $rows = isset($d['options']['each']) && is_array($this->data[$d['options']['each']] ?? null) ? $this->data[$d['options']['each']] : [[]];
            foreach ($rows as $row) {
                $own = isset($d['options']['rows']) && is_string($d['options']['rows']) ? $d['options']['rows'] : null; // the block fills in its own rows
                $shown = array_values(array_filter(array_map(fn ($l) => $this->line($l, (array) $row), $lines), fn ($l) => $own ? ! empty($this->data[$own]) : ! $l['empty']));
                $labels = count(array_filter($lines, fn ($l) => str_contains($l, '{{')));
                if (isset($d['options']['need']) && blank($this->data[$d['options']['need']] ?? null)) {
                    continue;
                }
                if (! $shown || ($labels && ! array_filter($shown, fn ($l) => $l['variables']) && empty($d['options']['keep']))) {
                    continue; // nothing is known: no empty box or lonely title
                }
                $type = $d['type'] ?? (array_filter($shown, fn ($l) => $l['label'] === '') ? 'p' : 'rows');
                $out[] = ['type' => $type, 'options' => $d['options'] ?? [], 'lines' => $shown];
            }
        }

        return $out;
    }

    private function likeness(array $a, array $b): float
    {
        $variables = fn ($lines) => preg_match_all('/\{\{\s*(\w+)\s*\}\}/', implode(' ', $lines), $m) ? array_unique($m[1]) : [];
        $score = 3 * count(array_intersect($variables($a), $variables($b)));
        foreach ($a as $x) {
            $best = 0;
            foreach ($b as $y) {
                similar_text(mb_strtolower($x), mb_strtolower($y), $percent);
                $best = max($best, $percent);
            }
            $score += $best > 70 ? 2 * $best / 100 + 1 : 0;
        }

        return $score;
    }

    /** @return list<string> */
    private function texts(string $block): array
    {
        return array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $block))), fn ($l) => $l !== ''));
    }

    /** One line of the message with its values filled in as safe HTML. */
    private function line(string $raw, array $extra = []): array
    {
        $data = $extra + $this->data;
        preg_match_all('/\{\{\s*(\w+)\s*\}\}/', $raw, $m);
        $main = array_diff($m[1], ['currency']) ?: $m[1]; // a currency alone says nothing
        $filled = array_filter($main, fn ($v) => is_scalar($data[$v] ?? null) && trim((string) $data[$v]) !== '');
        $out = ['raw' => $raw, 'label' => '', 'value' => '', 'icon' => '', 'url' => '', 'variables' => $m[1], 'empty' => $m[1] && ! $filled];
        if (preg_match('/^\[([^\]]+)\]\(([^)]+)\)$/', $raw, $link)) {
            $url = trim($this->fill($link[2], $data, false));

            return ['value' => $this->fill($link[1], $data), 'url' => $url, 'empty' => $url === ''] + $out;
        }
        if (preg_match('/^([✓⊖])\s*(.+)$/u', $raw, $mark)) {
            $out['icon'] = $mark[1] === '✓' ? 'check' : 'minus';
            $raw = $mark[2];
        }
        if (preg_match('/^([^:|.]{1,60}(?:\.(?=:))?):\s+(.+)$/u', $raw, $pair) && ! preg_match('/^(https?|\[|\*\*)/i', $raw)) {
            $out['label'] = $this->fill($pair[1], $data);
            $raw = $pair[2];
        }
        $out['value'] = $this->inline($raw, $data);

        return $out;
    }

    private function fill(string $text, array $data, bool $safe = true): string
    {
        $text = $safe ? e($text, false) : $text;

        return preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', function ($m) use ($data, $safe) {
            $value = $data[$m[1]] ?? '';

            return is_scalar($value) ? ($safe ? nl2br(e(trim((string) $value)), false) : (string) $value) : '';
        }, $text);
    }

    /** Text with **bold** and [links](address). */
    private function inline(string $raw, ?array $data = null): string
    {
        $data ??= $this->data;
        $links = [];
        $raw = preg_replace_callback('/\[([^\]]+)\]\(([^)]+)\)/', function ($m) use (&$links, $data) {
            $url = trim($this->fill($m[2], $data, false));
            $links[] = preg_match('/^(https?:|mailto:|tel:)/i', $url)
                ? '<a href="' . e($url) . '" style="color:#' . $this->t['link'] . ';text-decoration:underline;font-weight:' . (empty($this->t['strong_link']) ? 'inherit' : 'bold') . ';">' . $this->fill($m[1], $data) . '</a>'
                : $this->fill($m[1], $data);

            return "\x01" . (count($links) - 1) . "\x02";
        }, $raw);
        $html = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', e($raw, false));
        $html = preg_replace_callback('/\{\{\s*(\w+)\s*\}\}/', fn ($m) => $this->fill($m[0], $data), $html);

        return preg_replace_callback('/\x01(\d+)\x02/', fn ($m) => $links[(int) $m[1]] ?? '', $html);
    }

    /* ------------------------------------------------------------------ pieces */

    private function picture(string $name): ?array
    {
        self::$pictures ??= require resource_path('email/pictures.php');

        return self::$pictures[$name] ?? null;
    }

    private function img(string $name, string $alt = '', string $style = '', string $class = 'fluid0'): string
    {
        [$w, $h] = $this->picture($name) ?? [0, 0];

        return $w ? '<img src="' . e(($this->src)($name . '.png')) . "\" width=\"{$w}\" height=\"{$h}\" class=\"{$class}\" alt=\"" . e($alt) . '" style="display:block;border:0;width:' . $w . 'px;height:' . $h . 'px;' . $style . '">' : '';
    }

    private function row(string $html, string $padding): string
    {
        return $html === '' ? '' : '<tr><td style="padding:' . $padding . ';">' . $html . '</td></tr>';
    }

    /** A block as wide as the coloured panels. */
    private function panel(string $html, int $top = 10, int $bottom = 10): string
    {
        return $this->row($html, "{$top}px {$this->t['inset']}px {$bottom}px");
    }

    private function table(string $cells, string $style = '', string $color = ''): string
    {
        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0"' . ($color ? " bgcolor=\"#{$color}\"" : '')
            . ' style="width:100%;border-collapse:separate;' . ($color ? "background-color:#{$color};" : '') . $style . '"><tr>' . $cells . '</tr></table>';
    }

    private function cell(string $html, string $style = '', string $color = '', string $extra = ''): string
    {
        return '<td valign="middle" ' . ($color ? "bgcolor=\"#{$color}\" " : '') . $extra . ' style="' . ($color ? "background-color:#{$color};" : '') . $style . '">' . $html . '</td>';
    }

    private function text(string $html, int $size = 17, bool $bold = false, string $color = '111111', ?int $line = null, string $more = ''): string
    {
        return '<div style="' . self::FONT . "font-size:{$size}px;line-height:" . ($line ?? $size + 6) . 'px;font-weight:' . ($bold ? 'bold' : 'normal') . ";color:#{$color};{$more}\">{$html}</div>";
    }

    /** Big values get smaller when they are long, so they stay on one line. */
    private function big(string $html, int $room, string $color = '000000', int $size = 21): string
    {
        $long = mb_strlen(html_entity_decode(strip_tags($html)));
        while ($size > 17 && $long * $size * 0.58 > $room) {
            $size -= 2;
        }

        if ($long * $size * 0.58 > $room) {
            $html = str_replace('@', '@<wbr>', $html); // a long email address breaks after the @
        }

        return $this->text($html, $size, true, $color, $size + 7, 'word-break:break-word;');
    }

    private function gradient(array $colors, string $direction = ''): string
    {
        return $colors[0] === $colors[1] ? '' : "background-image:linear-gradient({$direction}#{$colors[0]},#{$colors[1]});";
    }

    private function button(array $button, bool $full = false, bool $outline = false): string
    {
        $t = $this->t;
        $label = rtrim(strip_tags($button[0]), " →");
        $size = $full || mb_strlen($label) > 18 ? 17 : 19;
        $full = $full || (! $outline && ! empty($t['full']));
        $color = $outline ? 'ffffff' : ($t['button'] ?? $t['pink']);
        $ink = $outline ? $t['teal'] : 'ffffff';
        $inner = $outline
            ? '<img src="' . e(($this->src)('download.png')) . '" width="22" height="20" alt="" style="border:0;vertical-align:-4px;margin-right:9px;">' . $label
            : (isset($t['button_icon']) ? $this->small($t['button_icon'], 26) : '') . $label . '&nbsp;&rarr;';

        return '<table role="presentation" cellspacing="0" cellpadding="0"' . ($full ? ' width="100%"' : '') . ' style="border-collapse:separate;' . ($full ? 'width:100%;' : '') . '"><tr>'
            . '<td align="center" bgcolor="#' . $color . '" style="background-color:#' . $color . ';' . (isset($t['button2']) && ! $outline ? $this->gradient([$color, $t['button2']]) : '') . 'border-radius:' . ($t['button_radius'] ?? ($t['inset'] > 20 ? 3 : 8)) . 'px;' . ($outline ? "border:2px solid #{$t['teal']};" : '') . '">'
            . '<a href="' . e($button[1]) . '" style="display:block;padding:' . ($outline ? '9px 14px' : (! empty($t['full']) ? '11px 8px' : ($t['button_pad'] ?? '11px 20px'))) . ';' . self::FONT . "font-size:{$size}px;line-height:22px;font-weight:bold;color:#{$ink};text-decoration:none;white-space:nowrap;\">{$inner}</a></td></tr></table>";
    }

    private function buttons(?array $main, ?array $second, string $align): string
    {
        if ($second && ! empty($this->design['link_below'])) {
            $link = '<a href="' . e($second['url']) . '" style="color:#' . $this->t['teal'] . ';text-decoration:underline;">' . $second['value'] . '</a>';

            return ($main ? $this->buttons($main, null, $align) : '') . $this->row($this->text($link, 17, true, $this->t['teal'], 23, 'text-align:center;'), "4px {$this->t['text']}px 4px");
        }
        if ($second) {
            $second = [$second['value'], $second['url']];

            return $this->panel($this->table($main
                ? '<td class="st even" width="50%" style="padding-right:5px;">' . $this->button($second, true, true) . '</td><td class="st gap even" width="50%" style="padding-left:5px;">' . $this->button($main, true) . '</td>'
                : '<td>' . $this->button($second, false, true) . '</td>'), 12, 4);
        }

        if (! empty($this->t['full'])) {
            return $this->panel($this->button($main), 10, 8);
        }

        return $this->row('<table role="presentation" align="' . $align . '" cellspacing="0" cellpadding="0"><tr><td>' . $this->button($main) . '</td></tr></table>', "10px {$this->t['inset']}px 8px" . ($align === 'left' ? " {$this->t['text']}px" : ''));
    }

    /** "Need assistance? Contact support." in italics, where the design has it. */
    private function slantedHelp(string $html): string
    {
        return ! empty($this->design['slanted_help']) && str_contains($html, '<a ') ? '<em>' . str_replace('font-weight:inherit', 'font-weight:bold', $html) . '</em>' : $html;
    }

    private function noteAndButton(array $lines, array $button): string
    {
        $divider = $this->t['note_line'] ?? null;
        if (isset($this->design['strong'])) {
            $lines = array_map(fn ($l) => ['value' => str_replace('<strong>', '<strong style="color:#' . $this->design['strong'] . ';">', $l['value'])] + $l, $lines);
        }
        $note = $this->text($this->slantedHelp(implode('<br>', array_column($lines, 'value'))), 17, ! empty($this->t['note_bold']), '111111', 23);

        return $this->row($this->table('<td class="st" valign="middle" style="padding-right:14px;">' . $note . '</td><td class="st gap lft" valign="middle" align="right" style="width:1%;' . ($divider ? "border-left:1px solid #{$divider};padding-left:14px;" : '') . '"><table role="presentation" cellspacing="0" cellpadding="0"><tr><td>'
            . $this->button($button) . '</td></tr></table></td>'), "14px {$this->t['inset']}px 8px {$this->t['text']}px");
    }

    /** "✓ Saved" lines. */
    private function mark(array $line, string $color): string
    {
        $name = $line['icon'] === 'minus' ? 'pm_deleted-check' : ($this->design['check'] ?? 'pm_added-check');
        [$w, $h] = $this->picture($name);
        $k = 20 / max($w, $h);

        return $this->text('<img src="' . e(($this->src)($name . '.png')) . '" width="' . round($w * $k) . '" height="' . round($h * $k) . '" alt="" style="border:0;vertical-align:-4px;margin-right:7px;">' . $line['value'], 17, true, $color, 25);
    }

    private function named(array $line): string
    {
        return $line['label'] !== '' ? $line['label'] . ':' : '';
    }

    /** Details in two columns. */
    private function pairs(array $lines, int $width, array $o = []): string
    {
        $html = '';
        $right = ! empty($o['right']);
        foreach ($lines as $l) {
            $label = $l['label'] . ($l['label'] !== '' && ! empty($o['colon']) ? ':' : '');
            $whole = ! str_contains($l['value'], ' ') && mb_strlen($l['value']) <= 18 ? 'white-space:nowrap;' : 'word-break:break-word;'; // document numbers stay on one line
            $pad = $o['pad'] ?? 2;
            $html .= $l['label'] === ''
                ? '<tr><td colspan="2" style="padding:' . $pad . 'px 0;">' . $this->text($l['value']) . '</td></tr>'
                : '<tr><td valign="top"' . ($right ? '' : " width=\"{$width}\"") . ' style="padding:' . $pad . 'px 10px ' . $pad . 'px 0;">' . $this->text($label, 17, $o['bold'] ?? true, '000000', 23, $right ? (mb_strlen($label) <= 24 ? 'white-space:nowrap;' : '') : "min-width:" . min($width - 10, 110) . 'px;')
                    . '</td><td valign="top"' . ($right ? ' align="right"' : '') . ' style="padding:' . $pad . 'px 0;">' . $this->text($l['value'], 17, false, $l['color'] ?? '111111', 23, $whole) . '</td></tr>';
        }

        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>';
    }

    /* ------------------------------------------------------------------ simple blocks */

    private function drawP(array $lines, array $o): string
    {
        $greeting = ! empty($o['first']) && count($lines) === 1 && mb_strlen(strip_tags($lines[0]['value'])) < 90;
        $html = implode('<br>', array_map(fn ($l) => ($l['label'] !== '' ? '<strong>' . $this->named($l) . '</strong> ' : '') . $l['value'], $lines));
        $bold = $greeting && ! empty($this->t['bold_hi']);

        return $this->row($this->text($html, $bold ? 19 : 17, $bold, '111111', $bold ? 25 : 23), ($greeting ? '4px ' : '5px ') . "{$this->t['text']}px " . ($greeting ? ($bold ? '2px' : '6px') : '7px'));
    }

    private function drawRows(array $lines, array $o): string
    {
        if ($this->t['inset'] > 20) {
            return $this->memberRows($lines, $o);
        }

        return $this->row($this->pairs($lines, $o['width'] ?? 150, ['colon' => true]), "8px {$this->t['text']}px");
    }

    private function drawInline(array $lines, array $o): string
    {
        return $this->drawP($lines, []);
    }

    /* ------------------------------------------------------------------ memberships */

    private function memberRows(array $lines, array $o): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $i => $l) {
            $border = $i ? "border-top:1px solid #" . ($t['divider'] ?? 'd9dce5') . ';' : '';
            $html .= '<tr><td width="' . ($l['label'] === '' ? '100%" colspan="2' : '47%') . '" valign="top" style="padding:7px 8px 7px 22px;' . $border . '">' . $this->text($l['label'] ?: $l['value'], 17, $l['label'] !== '', '000000', 22) . '</td>'
                . ($l['label'] === '' ? '' : '<td valign="top" style="padding:7px 16px 7px 0;' . $border . '">' . $this->text($l['value'], 17, false, '111111', 22, 'word-break:break-word;') . '</td>') . '</tr>';
        }
        $joined = in_array($o['next'] ?? '', ['highlight', 'strip'], true);

        return $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" bgcolor="#' . $t['cell'] . '" style="width:100%;background-color:#' . $t['cell'] . ';border-radius:' . ($joined ? '3px 3px 0 0' : '3px') . ';">' . $html . '</table>', 6, $joined ? 0 : 8);
    }

    private function drawHighlight(array $lines, array $o): string
    {
        $t = $this->t;
        [$back, $ink] = $t['highlight'];
        $l = $lines[0];

        return $this->panel($this->table($this->cell($this->text($l['label'], 17, true, $ink, 23), 'padding:8px 8px 8px 22px;', '', 'width="47%"')
            . $this->cell($this->text($l['value'], 19, true, $ink, 23), 'padding:8px 16px 8px 0;'), ($t['highlight'][2] ?? '') . 'border-radius:0 0 3px 3px;', $back), 0, 8);
    }

    private function drawStrip(array $lines, array $o): string
    {
        [$back, $ink] = $this->t['highlight'];
        $cells = '';
        foreach ($lines as $i => $l) {
            $cells .= $this->cell(($i ? '<div class="lft" style="border-left:1px solid #9fcfc8;padding-left:22px;">' : '<div>') . $this->text($l['label'], 17, true, $ink, 21) . $this->text($l['value'], 21, true, $ink, 27) . '</div>', 'padding:9px 10px 9px ' . ($i ? '0' : '22px') . ';', '', 'width="50%"');
        }

        return $this->panel($this->table($cells, 'border-radius:0 0 3px 3px;', $back), 2, 8);
    }

    private function drawBand(array $lines, array $o): string
    {
        $t = $this->t;
        $tall = ! empty($t['tall']);
        [$left, $right] = [$lines[0], $lines[1] ?? null];
        $height = $tall ? 100 : 68;
        $room = $tall ? 290 : 285;
        $inner = fn ($l, $ink, $room) => $this->text($l['label'], 17, false, $ink, 21) . $this->big($l['value'], $room, $ink);
        $fits = $right && mb_strlen(html_entity_decode(strip_tags($left['value']))) <= 27 && ! str_contains($left['value'] . $right['value'], '<br');
        if (! $right) {
            return $this->panel($this->table($this->cell($inner($left, 'ffffff', 480), 'padding:12px 22px;border-radius:3px;' . $this->gradient($t['band']), $t['band'][0])), 8, 6);
        }

        return $this->panel($this->table(
            $this->cell($inner($left, 'ffffff', $room), "height:{$height}px;padding:0 0 0 22px;border-radius:3px 0 0 3px;" . $this->gradient($t['band']), $t['band'][0], 'class="st pad bnd" height="' . $height . '"')
            . ($fits ? '<td class="hs" width="' . ($tall ? 60 : 46) . '" style="width:' . ($tall ? 60 : 46) . 'px;font-size:0;line-height:0;">' . $this->img($this->design['art'] . '-slant') . '</td>' : '')
            . $this->cell($inner($right, $t['right'][1], 170), "height:{$height}px;padding:0 14px 0 " . ($fits ? '10px' : '20px') . ';border-radius:0 3px 3px 0;' . (! empty($t['center']) ? 'text-align:center;' : ''), $t['right'][0], 'class="st pad lft bnd" width="' . ($tall ? 170 : 182) . '" height="' . $height . '"')
        ), 8, 6);
    }

    private function drawSwap(array $lines, array $o): string
    {
        $t = $this->t;
        $tall = ! empty($t['tall']);
        $height = $tall ? 94 : 70;
        $slant = $tall ? 112 : 99;
        [$a, $b] = [$lines[0], $lines[1] ?? $lines[0]];
        $align = $tall ? 'text-align:center;' : '';
        $fits = mb_strlen(html_entity_decode(strip_tags($a['value']))) <= 24 && mb_strlen(html_entity_decode(strip_tags($b['value']))) <= 24;
        $inner = fn ($l, $ink) => $this->text($l['label'], 17, $tall, $ink, 21) . $this->big($l['value'], 210, $ink);

        return $this->panel($this->table(
            $this->cell($inner($a, '000000'), "height:{$height}px;padding:0 0 0 " . ($tall ? 8 : 22) . "px;border-radius:3px 0 0 3px;{$align}", $t['grey'], 'class="st pad lft bnd" width="' . ($tall ? 212 : 196) . '" height="' . $height . '"')
            . ($fits ? '<td class="hs" width="' . $slant . '" style="width:' . $slant . 'px;font-size:0;line-height:0;">' . $this->img($this->design['art'] . '-slant') . '</td>' : '')
            . $this->cell($inner($b, 'ffffff'), "height:{$height}px;padding:0 10px 0 " . ($fits ? 4 : 18) . "px;border-radius:0 3px 3px 0;{$align}" . $this->gradient($t['band']), $t['band'][0], 'class="st pad lft bnd" height="' . $height . '"')
        ), 8, 6);
    }

    /* ------------------------------------------------------------------ account security */

    private function drawWave(array $lines, array $o): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $i => $l) {
            $value = ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'];
            $html .= $i === 1 ? $this->text($value, 21, true, 'ffffff', 30) : $this->text($value, 17, $i === 0, 'ffffff', 23, $i ? 'padding-top:4px;' : '');
        }

        return $this->panel($this->table($this->cell($html, 'padding:16px 6px 16px 22px;border-radius:10px 0 0 10px;', $t['panel'], 'class="st"')
            . '<td class="hs" width="225" align="right" valign="bottom" bgcolor="#' . $t['panel'] . '" style="width:225px;font-size:0;line-height:0;border-radius:0 10px 10px 0;">' . $this->img($this->design['art'] . '-art') . '</td>', 'border-radius:10px;', $t['panel']));
    }

    private function drawTile(array $lines, array $o): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $l) {
            $html .= $l['icon'] ? $this->mark($l, $t['teal']) : ($l['label'] !== '' ? $this->text($l['label'], 17, true) : '') . $this->big($l['value'], 345);
        }

        return $this->panel($this->table($this->cell('<div align="center">' . $this->img($o['picture'], '', 'margin:0 auto;') . '</div>', 'padding:18px 0;border-radius:10px 0 0 10px;', $t['panel'], 'class="st" width="160" align="center"')
            . $this->cell($html, 'padding:16px 14px 16px 22px;border-radius:0 10px 10px 0;', $t['grey'], 'class="st"'), 'border-radius:10px;', $t['grey']));
    }

    private function drawRequest(array $lines, array $o): string
    {
        $t = $this->t;
        $bar = array_filter($lines, fn ($l) => $l['label'] === '');
        $rows = array_filter($lines, fn ($l) => $l['label'] !== '');
        $html = $rows ? '<tr>' . $this->cell($this->pairs($rows, 180, ['colon' => true, 'pad' => 6]), "padding:14px 16px 14px 22px;border-left:12px solid #{$t['panel']};border-radius:" . ($bar ? '10px 10px 0 0' : '10px') . ';', $t['grey']) . '</tr>' : '';
        foreach ($bar as $l) {
            $html .= '<tr>' . $this->cell($this->table('<td width="46">' . $this->img($o['picture']) . '</td><td>' . $this->text($l['value'], 19, true, 'ffffff') . '</td>'), 'padding:9px 16px 9px 34px;border-radius:' . ($rows ? '0 0 10px 10px' : '10px') . ';', $t['panel']) . '</tr>';
        }

        return $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>');
    }

    private function drawAlert(array $lines, array $o): string
    {
        $t = $this->t;
        $title = $lines[0]['label'] === '' ? array_shift($lines) : null;
        $html = '';
        while ($lines && $lines[0]['label'] === '') {
            $html .= $this->text(array_shift($lines)['value'], 19, true, '000000', 28);
        }

        return $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">'
            . ($title ? '<tr>' . $this->cell($this->table('<td>' . $this->text($title['value'], 19, true, 'ffffff') . '</td><td width="50" align="right">' . $this->img($o['picture']) . '</td>'), 'padding:8px 20px 8px 24px;border-radius:10px 10px 0 0;', $t['panel']) . '</tr>' : '')
            . '<tr>' . $this->cell($html . $this->pairs($lines, 165, ['colon' => true]), "padding:12px 16px 14px 20px;border-left:8px solid #{$t['pink']};border-radius:0 0 10px 10px;", $t['grey']) . '</tr></table>');
    }

    private function drawLock(array $lines, array $o): string
    {
        $t = $this->t;
        [$a, $b] = [$lines[0], $lines[1] ?? null];
        $words = preg_match('/^(\d+)\s+(.*)$/s', $a['value'], $m)
            ? '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td valign="middle" style="padding-right:16px;">' . $this->text($m[1], 64, true, $t['pink'], 66, 'font-style:italic;') . '</td><td valign="middle">' . $this->text($m[2], 17, false, '111111', 23, 'max-width:130px;') . '</td></tr></table>'
            : $this->big($a['value'], 270);

        return $this->panel($this->table($this->cell($this->text($a['label'], 19, true) . $words, "padding:14px 12px 12px 26px;border-left:8px solid #{$t['pink']};border-radius:10px" . ($b ? ' 0 0 10px' : '') . ';', $t['grey'], 'class="st"')
            . ($b ? $this->cell('<div align="center">' . $this->img($o['picture'], '', 'margin:0 auto 4px;') . '</div>' . $this->text($b['label'], 19, true, 'ffffff', null, 'text-align:center;') . $this->big($b['value'], 230, 'ffffff'), 'padding:14px 8px;text-align:center;border-radius:0 10px 10px 0;', $t['panel'], 'class="st" width="248" align="center"') : ''), 'border-radius:10px;', $t['grey']));
    }

    /** Old value, arrow, new value. */
    private function drawChange(array $lines, array $o): string
    {
        $t = $this->t;
        $box = fn ($l, $back, $ink) => $this->cell($this->text($l['label'], 17, true, $ink, 22) . $this->big($l['value'], 250, $ink, 17), 'padding:12px 4px 12px 11px;border-radius:9px;', $back, 'class="st" width="271"');

        return $this->panel($this->table($box($lines[0], $t['grey'], '000000') . (isset($lines[1]) ? '<td class="hs" width="32" align="center">' . $this->img($o['picture'], '', 'margin:0 auto;') . '</td>' . $box($lines[1], $t['panel'], 'ffffff') : '')));
    }

    private function drawPassword(array $lines, array $o): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $i => $l) {
            $html .= $this->text($l['value'], $i ? 17 : 21, ! $i, $i ? '111111' : '000000', $i ? 23 : 29);
        }

        return $this->panel($this->table('<td class="hs" width="181" bgcolor="#' . $t['grey'] . '" style="width:181px;font-size:0;line-height:0;">' . $this->img('password_changed-panel', '', 'border-radius:10px 0 0 10px;') . '</td>'
            . $this->cell($html, 'padding:12px 12px 12px 16px;border-radius:0 10px 10px 0;', $t['grey'], 'class="st"'), 'border-radius:10px;', $t['grey']));
    }

    private function reset(array $lines, ?array $button): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $l) {
            $html .= ($l['label'] !== '' ? $this->text($l['label'], 17, false, 'ffffff') : '') . $this->big($l['value'], 340, 'ffffff', 19);
        }
        $html .= $button ? '<div style="padding-top:14px;">' . $this->button($button) . '</div>' : '';

        return $this->panel($this->table($this->cell($html, 'padding:18px 4px 18px 28px;', $t['panel'], 'class="st pad"')
            . '<td class="hs" width="203" valign="bottom" align="right" style="width:203px;font-size:0;line-height:0;">' . $this->img('password_reset-art') . '</td>', '', $t['panel']), 10, 0);
    }

    private function drawClock(array $lines, array $o): string
    {
        return $this->panel($this->table('<td width="58" align="right" style="padding:9px 14px 9px 0;">' . $this->img($o['picture'], '', 'margin-left:auto;') . '</td><td style="padding:9px 12px 9px 0;">' . $this->text($lines[0]['value']) . '</td>', '', $this->t['grey']), 0, 10);
    }

    private function drawDevice(array $lines, array $o): string
    {
        $t = $this->t;
        $title = $lines[0]['label'] === '' ? array_shift($lines) : null;

        return $this->panel($this->table($this->cell('<div align="center">' . $this->img($o['picture'], '', 'margin:0 auto 6px;') . '</div>' . ($title ? $this->text($title['value'], 19, true, 'ffffff', null, 'text-align:center;') : ''), 'padding:16px 8px;border-radius:10px 0 0 10px;', $t['panel'], 'class="st" width="190" align="center"')
            . $this->cell($this->pairs($lines, 125, ['colon' => true, 'pad' => 6]), 'padding:12px 12px 12px 20px;border-radius:0 10px 10px 0;', $t['grey'], 'class="st"'), 'border-radius:10px;', $t['grey']));
    }

    /* ------------------------------------------------------------------ payment methods */

    private function drawCard(array $lines, array $o): string
    {
        $t = $this->t;
        $brand = strtolower((string) preg_replace('/[^a-z]/i', '', (string) ($this->data['card_brand'] ?? '')));
        $brand = ['americanexpress' => 'amex'][$brand] ?? $brand;
        $name = $this->picture("card-{$brand}") ? $brand : 'card';
        $last4 = substr((string) preg_replace('/\D/', '', (string) ($this->data['card_last4'] ?? '')), -4);
        [$w, $h] = $this->picture("card-{$name}");
        [$footWidth, $footHeight] = $this->picture('card-foot');
        $card = '<table role="presentation" width="' . $w . '" cellspacing="0" cellpadding="0" bgcolor="#02676c" style="width:' . $w . 'px;background-color:#02676c;border-radius:12px;"><tr><td colspan="2" style="font-size:0;line-height:0;">' . $this->img("card-{$name}", '', 'border-radius:12px 12px 0 0;')
            . '</td></tr><tr><td valign="top" height="' . $footHeight . '" style="padding:4px 0 0 22px;">' . $this->text($last4 !== '' ? '<span style="letter-spacing:2px;">&bull;&bull;&bull;&bull;</span>&nbsp; ' . $last4 : '&nbsp;', 19, true, 'ffffff', 26)
            . '</td><td width="' . $footWidth . '" style="font-size:0;line-height:0;">' . $this->img('card-foot', '', 'border-radius:0 0 12px 0;') . '</td></tr></table>';
        $html = '';
        $named = false;
        foreach ($lines as $l) {
            if ($l['icon']) {
                $html .= '<div style="padding-top:4px;">' . $this->mark($l, $t['teal']) . '</div>';
            } elseif ($l['label'] !== '' && $named) {
                $html .= $this->text($this->named($l) . ' ' . $l['value'], 17);
            } else {
                $html .= ($l['label'] !== '' ? $this->text($l['label'], 17, false, $o['muted'] ?? '111111') : '') . $this->big($l['value'], 232, '000000', 19);
                $named = true;
            }
        }

        return $this->panel($this->table('<td class="st" width="' . ($w + 14) . '" style="padding:6px;">' . $card . '</td>' . $this->cell($html, 'padding:10px 8px 10px 14px;', '', 'class="st"'), 'border-radius:12px;', $t['grey']));
    }

    /** "Expiration date: 08/2027 → 08/2029" lines as a small table. */
    private function drawFields(array $lines, array $o): string
    {
        $t = $this->t;
        $rows = [];
        $titles = ['', '', ''];
        $title = '';
        foreach ($lines as $l) {
            if (str_contains($l['raw'], '|')) {
                $titles = array_map('trim', array_pad(explode('|', $l['value']), 3, ''));
            } elseif (str_contains($l['value'], '→')) {
                foreach (preg_split('/<br>\s*/', $l['raw'] !== '' && $l['label'] !== '' ? $l['label'] . ': ' . $l['value'] : $l['value']) as $change) {
                    [$name, $values] = array_pad(explode(': ', trim($change), 2), 2, '');
                    [$from, $to] = array_pad(explode(' → ', $values, 2), 2, '');
                    $rows[] = [$name, $from, $to];
                }
            } else {
                $title = $l['value'];
            }
        }
        if (! $rows) {
            return '';
        }
        $boxed = ! empty($o['boxed']);
        $dark = $t['teal'];
        $cells = fn ($r, $head, $end) => '<tr><td valign="middle" style="padding:4px 8px 4px 16px;">' . $this->text($r[0], $head && $boxed ? 19 : 17, true, '000000')
            . '</td><td valign="middle" ' . ($t['old'] ? "bgcolor=\"#{$t['old']}\" " : '') . 'width="' . ($o['widths'][0] ?? 150) . '" align="' . ($o['align'] ?? 'left') . '" style="padding:4px 8px 4px 14px;' . ($t['old'] ? "background-color:#{$t['old']};" : '') . ($head ? 'border-radius:8px 0 0 0;' : ($end ? 'border-radius:0 0 0 8px;' : '')) . '">' . $this->text($r[1] === '' ? '&nbsp;' : $r[1], 17, $head && ! $boxed, '5d6068')
            . '</td><td valign="middle" ' . ($t['new'] ? "bgcolor=\"#{$t['new']}\" " : '') . 'width="' . ($o['widths'][1] ?? 150) . '" align="' . ($o['align'] ?? 'left') . '" style="padding:4px 8px 4px 14px;' . ($t['new'] ? "background-color:#{$t['new']};" : '') . ($head ? 'border-radius:0 8px 0 0;' : ($end ? 'border-radius:0 0 8px 0;' : '')) . '">' . $this->text($r[2] === '' ? '&nbsp;' : $r[2], 17, true, $dark) . '</td></tr>';
        $html = array_filter($titles) ? $cells($titles, true, false) : '';
        foreach ($rows as $i => $r) {
            $html .= $cells($r, false, $i === count($rows) - 1);
        }
        $inner = '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table>';
        if ($boxed) {
            return $this->panel($this->table($this->cell($inner, 'padding:12px 14px 12px 0;'), 'border-radius:12px;', $t['box'] ?? $t['grey']), 0, 8);
        }

        return $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">'
            . ($title !== '' ? '<tr>' . $this->cell($this->text($title, 19, true, 'ffffff'), 'padding:6px 16px;border-radius:9px 9px 0 0;', $t['panel']) . '</tr>' : '')
            . '<tr><td bgcolor="#' . ($o['back'] ?? 'f6f6f6') . '" style="background-color:#' . ($o['back'] ?? 'f6f6f6') . ';' . (! empty($o['line']) ? 'border:1px solid #d3d7dd;border-top:0;padding:4px 0;' : '') . 'border-radius:0 0 9px 9px;">' . $inner . '</td></tr></table>', 8, 8);
    }

    /* ------------------------------------------------------------------ account updates */

    private function drawBoxes(array $lines, array $o): string
    {
        $t = $this->t;
        $flat = ! empty($o['flat']);
        $value = fn ($l) => str_contains($l['value'], '<br') ? $this->text($l['value'], 17, false, '000000', 23) : $this->big($l['value'], 225, '000000', 19);
        $old = fn ($l) => $flat
            ? '<div style="border-top:5px solid #' . $t['edge'] . ';border-radius:9px;background:#' . $t['grey'] . ';padding:9px 12px 14px 16px;">' . $this->text($l['label'], 17, true, '4a4d55') . '<div style="padding-top:8px;">' . $value($l) . '</div></div>'
            : $this->boxed($l, $t['grey'], '000000', $t['body'], $value($l), false);
        [$a, $b] = [$lines[0], $lines[1] ?? null];
        if (! $b) {
            return $this->panel($this->boxed($a, $t['panel'], 'ffffff', 'ffffff', $value($a), $a['icon'] ?: 'check'));
        }

        return $this->panel($this->table('<td class="st" width="265" valign="top">' . $old($a) . '</td><td class="hs" width="44" align="center" valign="middle">' . $this->img($o['picture'], '', 'margin:0 auto;') . '</td><td class="st gap" width="265" valign="top">'
            . $this->boxed($b, $t['panel'], 'ffffff', 'ffffff', $value($b), 'check') . '</td>'));
    }

    private function boxed(array $l, string $head, string $ink, string $body, string $value, string|false $icon): string
    {
        $name = $icon === 'minus' ? 'address_deleted-minus' : 'white-check';
        [$w, $h] = $this->picture($name);
        $k = 22 / max($w, $h);
        $picture = $icon ? '<img src="' . e(($this->src)($name . '.png')) . '" width="' . round($w * $k) . '" height="' . round($h * $k) . '" alt="" style="display:block;border:0;margin-left:auto;">' : '';

        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;border:1px solid #c3c7d0;border-radius:9px;border-collapse:separate;background:#' . $body . ';"><tr><td bgcolor="#' . $head . '" style="background-color:#' . $head . ';border-radius:8px 8px 0 0;padding:8px 14px;">'
            . $this->table('<td>' . $this->text($l['label'], 17, true, $ink) . '</td>' . ($picture ? '<td width="30" align="right">' . $picture . '</td>' : '')) . '</td></tr><tr><td style="padding:12px 14px 16px 16px;">' . $value . '</td></tr></table>';
    }

    private function drawEmails(array $lines, array $o): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $i => $l) {
            $new = $i === count($lines) - 1;
            $html .= '<tr><td style="padding:11px 0;' . ($i ? 'border-top:1px solid #ccd1da;' : '') . '">' . $this->table('<td>' . $this->text($l['label'], 17, $new, $new ? $t['teal'] : '4a4d55', 22) . $this->big($l['value'], 440, '000000', 19) . '</td>' . ($new ? '<td width="34">' . $this->img($o['picture']) . '</td>' : '')) . '</td></tr>';
        }

        return $this->row('<div style="border-top:3px solid #' . $t['pink'] . ';background:#' . $t['grey'] . ';padding:4px 24px;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . $html . '</table></div>', '10px 14px');
    }

    private function drawCode(array $lines, array $o): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $l) {
            $code = trim(html_entity_decode(strip_tags($l['value'])));
            if ($l['label'] !== '' && in_array('verification_code', $l['variables'], true)) {
                $cells = '';
                foreach (mb_str_split($code) as $digit) {
                    $cells .= '<td class="digit" style="padding:0 5px;"><div class="digit-box" style="width:48px;border:1px solid #cfd4dc;border-bottom:3px solid #' . $t['teal'] . ';border-radius:4px;background:#ffffff;text-align:center;">' . $this->text(e($digit), 34, true, '000000', 58) . '</div></td>';
                }
                $html .= $this->text($l['label'], 19, true, '000000', 26, 'text-align:center;') . '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:10px auto;"><tr>' . $cells . '</tr></table>';
            } else {
                $text = ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'];
                $html .= '<table role="presentation" align="center" cellspacing="0" cellpadding="0" style="margin:0 auto;clear:both;"><tr><td style="padding-right:10px;">' . $this->img($o['picture']) . '</td><td>' . $this->text(str_replace('<strong>', '<strong style="color:#' . $t['teal'] . ';">', $text)) . '</td></tr></table>';
            }
        }

        return $this->row('<div style="border-top:3px solid #' . $t['pink'] . ';background:#' . $t['grey'] . ';padding:10px 8px 14px;text-align:center;">' . $html . '</div>', '10px 24px');
    }

    private function drawBirthday(array $lines, array $o): string
    {
        $t = $this->t;
        $first = $lines[0];
        [$month, $day] = array_pad(explode(' ', trim(strip_tags($first['value'])), 2), 2, '');
        $html = $this->text($first['label'], 17, true, '5d6068') . $this->text($first['value'], 21, true, '000000', 30);
        foreach (array_slice($lines, 1) as $l) {
            $html .= $l['icon'] ? $this->mark($l, $t['teal']) : $this->text($l['value']);
        }
        [$w] = $this->picture('dob-calendar');

        return $this->panel($this->table('<td class="st" width="250" height="148" valign="middle" bgcolor="#' . $t['panel'] . '" style="width:250px;height:148px;background-color:#' . $t['panel'] . ';border-radius:10px 0 0 10px;"><table role="presentation" align="center" cellspacing="0" cellpadding="0"><tr><td style="padding:12px 18px 12px 26px;">' . $this->img('dob-calendar')
            . '</td><td style="border-left:2px solid #ffffff;padding:0 0 0 20px;">' . $this->text(mb_strtoupper(mb_substr($month, 0, 3)), 21, true, 'ffffff', 26) . $this->text($day, 46, true, 'ffffff', 48) . '</td></tr></table></td><td class="hs" width="66" style="width:66px;font-size:0;line-height:0;">' . $this->img('dob-slant') . '</td>'
            . $this->cell($html, 'padding:10px 10px 10px 12px;border-radius:0 10px 10px 0;', $t['grey'], 'class="st pad"'), 'border-radius:10px;', $t['grey']));
    }

    private function drawPromo(array $lines, array $o): string
    {
        $t = $this->t;
        $html = '';
        foreach ($lines as $i => $l) {
            $html .= $this->text(($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'], $i ? 17 : 21, ! $i, $i ? '111111' : $t['pink'], $i ? 23 : 28, $i ? 'padding-top:4px;' : '');
        }

        return $this->panel('<div style="border:2px solid #' . $t['pink'] . ';border-radius:12px;overflow:hidden;">' . $this->img('dob-top', '', 'width:100%;', 'fluid')
            . $this->table($this->cell($html, 'padding:4px 6px 4px 34px;', '', 'class="pad"') . '<td class="hs" width="160" align="center">' . $this->img('dob-gift', '', 'margin:0 auto;') . '</td>') . $this->img('dob-bottom', '', 'width:100%;', 'fluid') . '</div>');
    }

    /* ------------------------------------------------------------------ credit memos, estimates, invoices */

    /** "$535.00 USD": the currency goes on its own line. */
    private function amount(array $l, int $size = 21): string
    {
        [$value, $currency] = preg_match('/^(.*\d)\s+([A-Z]{3})$/s', $l['value'], $m) ? [$m[1], $m[2]] : [$l['value'], ''];

        return $this->text($l['label'], 17, true, 'ffffff', 23) . $this->text($value, $size, true, 'ffffff', $size + 8) . ($currency ? $this->text($currency, 17, true, 'ffffff', 21) : '');
    }

    private function drawAmount(array $lines, array $o): string
    {
        $t = $this->t;
        $right = ! empty($o['right']);
        $tile = $right ? array_pop($lines) : array_shift($lines);
        $a = $this->cell($this->amount($tile), 'padding:12px 8px 12px 22px;border-radius:' . ($right ? '0 9px 9px 0' : '9px 0 0 9px') . ';', $t['panel'], 'class="st pad" width="' . ($right ? 206 : 196) . '"');
        $b = $lines ? $this->cell($this->pairs($lines, $right ? 136 : 164), 'padding:10px 8px 10px 20px;border-radius:' . ($right ? '9px 0 0 9px' : '0 9px 9px 0') . ';', $t['grey'], 'class="st pad"') : '';

        return $this->panel($this->table($right ? $b . $a : $a . $b, 'border-radius:9px;', $t['grey']), 8, 6);
    }

    private function drawReason(array $lines, array $o): string
    {
        $edge = $o['edge'] ?? $this->t['pink'];
        $html = '';
        foreach ($lines as $i => $l) {
            $html .= ($l['label'] !== '' ? $this->text($l['label'], $o['size'] ?? 17, true, $o['ink'] ?? '000000', 24, $i ? 'padding-top:4px;' : '') : '') . $this->text($l['value']);
        }

        return $this->panel($this->table($this->cell($html, "padding:10px 14px 12px 16px;border-left:8px solid #{$edge};border-radius:8px;", $o['back'] ?? $this->t['box'] ?? $this->t['grey'])), 6, 8);
    }

    private function drawSums(array $lines, array $o): string
    {
        return $this->panel($this->table($this->cell($this->pairs($lines, 0, ['right' => true, 'pad' => 4]), "padding:10px 20px 10px 16px;border-left:8px solid #{$this->t['pink']};border-radius:8px;", $this->t['grey'])), 6, 8);
    }

    private function drawBar(array $lines, array $o): string
    {
        $large = ! empty($o['large']);
        $l = $lines[0];

        return $this->panel($this->table('<td width="8" bgcolor="#' . $this->t['pink'] . '" style="width:8px;background-color:#' . $this->t['pink'] . ';font-size:1px;border-radius:8px 0 0 8px;">&nbsp;</td><td width="74" align="center" style="padding:' . ($large ? 14 : 7) . 'px 0;">' . $this->img($o['picture'], '', 'margin:0 auto;') . '</td><td>'
            . $this->text($l['label'], $large ? 19 : 17, true) . '</td><td align="right" style="padding-right:16px;">' . $this->text($l['value'], $large ? 21 : 17, true, '000000') . '</td>', 'border-radius:8px;', $this->t['bar'] ?? $this->t['grey']), 4, 8);
    }

    private function drawAbout(array $lines, array $o): string
    {
        $html = '';
        foreach ($lines as $l) {
            $html .= ($l['label'] !== '' ? $this->text($l['label'], 19, true, '000000', 26) : '') . $this->text($l['value']);
        }

        return isset($o['back']) ? $this->panel($this->table($this->cell($html, 'padding:9px 14px 11px;border-radius:8px;', $o['back'])), 6, 8) : $this->row($html, "6px {$this->t['text']}px 8px");
    }

    /** Two lists next to each other. */
    private function halves(array $a, ?array $b): string
    {
        $t = $this->t;
        $part = function (array $block) use ($t) {
            $lines = $block['lines'];
            $o = $block['options'];
            $title = $lines[0]['label'] === '' ? array_shift($lines) : null;
            if (isset($o['facts'])) { // gift cards: "Label: value" lines under a coloured title
                return ($title ? $this->text($title['value'], 19, true, $o['facts'], 26, 'padding-bottom:5px;') : '')
                    . implode('', array_map(fn ($l) => $this->text($this->said($l), 17, false, '111111', 27, 'word-break:break-word;'), $lines));
            }
            if (isset($o['head'])) { // estimates: coloured titles
                return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . ($title ? '<tr>' . $this->cell($this->text($title['value'], 19, true, 'ffffff'), 'padding:4px 14px;', $o['head'] === 'pink' ? $t['pink'] : $t['panel']) . '</tr>' : '')
                    . '<tr>' . $this->cell($this->pairs($lines, 0, ['right' => true, 'colon' => $o['head'] === 'pink']), 'padding:7px 14px 9px;', $o['back']) . '</tr></table>';
            }
            $total = ! empty($o['total']) && count($lines) > 1 ? array_pop($lines) : null;

            return ($title ? '<div style="border-bottom:3px solid #' . $t['pink'] . ';padding-bottom:5px;margin-bottom:7px;">' . $this->text($title['value'], 19, true, '000000', 25) . '</div>' : '')
                . $this->pairs($lines, 128, ['right' => ! empty($o['right']), 'bold' => empty($o['right']), 'pad' => 3])
                . ($total ? '<div style="' . (! empty($o['total_line']) ? 'border-top:1px solid #c9ced4;' : '') . 'margin-top:5px;padding-top:6px;">' . $this->table('<td>' . $this->text($total['label'], 17, true, '000000') . '</td><td align="right">' . $this->text($total['value'], 19, true, $o['total'] === 'plain' ? '000000' : $o['total']) . '</td>') . '</div>' : '');
        };
        if (! $b) {
            return $this->panel($part($a), 8, 8);
        }
        $boxed = isset($a['options']['head']);
        [$p, $q] = $boxed ? ['0 1px 0 0', '0 0 0 1px'] : ['0 14px 0 4px', '0 4px 0 14px'];

        $back = fn ($o) => $boxed ? 'background-clip:content-box;background-color:#' . $o['options']['back'] . ';' : '';

        return $this->panel($this->table('<td class="st even" width="' . ($boxed ? 45 : 52) . '%" valign="top" style="padding:' . $p . ';' . $back($a) . '">' . $part($a) . '</td><td class="st gap lft even" width="' . ($boxed ? 55 : 48) . '%" valign="top" style="padding:' . $q . ';' . $back($b) . ($boxed ? '' : 'border-left:1px solid #ccd2d6;') . '">' . $part($b) . '</td>', $boxed ? 'border-radius:8px;overflow:hidden;' : ''), 8, 10);
    }

    private function drawRemaining(array $lines, array $o): string
    {
        $t = $this->t;
        [$a, $b] = [$lines[0], $lines[1] ?? null];

        return $this->panel($this->table($this->cell($this->table('<td width="82" align="center">' . $this->img('est_soon-clock', '', 'margin:0 auto;') . '</td><td style="padding-left:12px;">' . $this->text($a['label'], 17, true, 'ffffff') . $this->text($a['value'], 21, true, 'ffffff', 30) . '</td>'), 'height:107px;padding:0 0 0 16px;border-radius:10px 0 0 10px;', $t['panel'], 'class="st" height="107"')
            . '<td class="hs" width="33" style="width:33px;font-size:0;line-height:0;">' . $this->img('est_soon-slant') . '</td>'
            . ($b ? $this->cell('<div style="border-left:3px solid #' . $t['pink'] . ';padding-left:18px;">' . $this->text($b['label'], 17, true) . $this->text($b['value'], 21, true, '000000', 30) . '</div>', 'padding:12px 12px 12px 22px;border-radius:0 10px 10px 0;', $t['grey'], 'class="st" width="225"') : ''), 'border-radius:10px;', $t['grey']), 8, 8);
    }

    /** The teal amount panel of the invoice emails. */
    private function drawInvoice(array $lines, array $o): string
    {
        $t = $this->t;
        $first = array_shift($lines);
        $icon = isset($o['picture']) ? $this->picture($o['picture']) : null;
        $texts = array_values(array_filter($lines, fn ($l) => $l['url'] === ''));
        $links = array_values(array_filter($lines, fn ($l) => $l['url'] !== ''));
        $plain = fn ($l) => ($l['label'] !== '' ? $this->named($l) . ' ' : '') . $l['value'];
        $words = '';
        foreach ($texts as $i => $l) {
            if ($i === 0 && isset($o['badge'])) {
                [$w, $h] = isset($o['badge_picture']) ? $this->picture($o['badge_picture']) : [0, 0];
                $words .= '<table role="presentation" cellspacing="0" cellpadding="0"><tr><td bgcolor="#' . $o['badge'] . '" style="background-color:#' . $o['badge'] . ';border-radius:7px;padding:' . ($w ? '6px 14px' : '4px 12px') . ';">'
                    . $this->text(($w ? '<img src="' . e(($this->src)($o['badge_picture'] . '.png')) . '" width="24" height="' . round($h * 24 / $w) . '" alt="" style="border:0;vertical-align:-6px;margin-right:9px;">' : '') . $plain($l), 19, true, 'ffffff', 26, 'white-space:nowrap;') . '</td></tr></table>';
            } else {
                $words .= $this->text($plain($l), $i === 0 && ! empty($o['strong']) ? 21 : ($i && ! empty($o['strong']) ? 17 : 19), $i === 0 || empty($o['strong']), 'ffffff', 26, isset($o['badge']) ? 'padding-top:4px;' : '');
            }
        }
        $side = $words === '' ? '' : ($icon ? $this->table('<td width="' . ($icon[0] + 12) . '" valign="middle">' . $this->img($o['picture']) . '</td><td valign="middle">' . $words . '</td>') : $words);
        foreach ($links as $l) {
            $side .= '<div style="padding-top:' . ($side === '' ? 0 : 9) . 'px;">' . $this->button([$l['value'], $l['url']]) . '</div>';
        }

        return $this->panel($this->table($this->cell($this->amount($first), 'padding:18px 8px 18px 26px;', '', 'class="st pad" width="196"')
            . ($side !== '' ? '<td class="hs" width="2" style="padding:18px 0;"><div style="width:2px;height:88px;background:#d5e6e5;font-size:1px;">&nbsp;</div></td>' . $this->cell($side, 'padding:16px 0 16px 20px;', '', 'class="st pad"') : '')
            . '<td class="hs" width="66" align="right" valign="bottom" style="width:66px;font-size:0;line-height:0;">' . $this->swirl() . '</td>', 'border-radius:12px;' . $this->gradient([$t['panels'][0], $t['panels'][1] . ' 75%'], '100deg,'), $t['panels'][1]), 8, 8);
    }

    private function swirl(): string
    {
        $name = $this->design['art'] . '-art';
        [$w, $h] = $this->picture($name);
        $k = 122 / $h;

        return '<img src="' . e(($this->src)($name . '.png')) . '" width="' . round($w * $k) . '" height="122" alt="" style="display:block;border:0;border-radius:0 12px 12px 0;">';
    }

    /** Coloured title with details below it. */
    private function drawTitled(array $lines, array $o): string
    {
        $t = $this->t;
        $title = $lines[0]['label'] === '' ? array_shift($lines) : null;
        foreach ($lines as $i => $l) {
            if (isset($o['red']) && in_array($o['red'], $l['variables'], true)) {
                $lines[$i]['value'] = '<strong style="color:#e10d18;">' . $l['value'] . '</strong>';
            }
            if (isset($o['stamp']) && $i === count($lines) - 1) {
                $lines[$i]['value'] = '<span style="display:inline-block;background:#' . $o['stamp'] . ';color:#ffffff;font-weight:bold;padding:3px 16px;border-radius:4px;">' . $l['value'] . '</span>';
            }
        }

        return $this->panel('<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="width:100%;">' . ($title ? '<tr>' . $this->cell($this->text($title['value'], 19, true, 'ffffff'), 'padding:7px 16px;border-radius:9px 9px 0 0;', $t['panel']) . '</tr>' : '')
            . '<tr>' . $this->cell($this->pairs($lines, $o['width'] ?? 180, ['colon' => true, 'pad' => 3]), 'padding:10px 16px 12px;border-radius:0 0 9px 9px;' . (! empty($o['line']) ? 'border:1px solid #aeb3ba;border-top:0;' : ''), $o['back']) . '</tr></table>', 6, 8);
    }

    private function drawList(array $lines, array $o): string
    {
        $title = $lines[0]['label'] === '' ? array_shift($lines) : null;

        return $this->row(($title ? '<div style="border-bottom:3px solid #' . $this->t['pink'] . ';padding-bottom:5px;margin-bottom:7px;">' . $this->text($title['value'], 19, true, '000000', 25) . '</div>' : '') . $this->pairs($lines, 160), "6px {$this->t['text']}px 8px");
    }

    private function drawWarning(array $lines, array $o): string
    {
        return $this->panel($this->table('<td width="6" bgcolor="#' . $o['edge'] . '" style="width:6px;background-color:#' . $o['edge'] . ';font-size:1px;border-radius:7px 0 0 7px;">&nbsp;</td><td width="56" align="center">' . $this->img($o['picture'], '', 'margin:0 auto;') . '</td><td style="padding:8px 12px 8px 0;">' . $this->text(implode('<br>', array_column($lines, 'value'))) . '</td>', 'border-radius:7px;', $o['back']), 6, 8);
    }

    /* ------------------------------------------------------------------ product questions */

    private function drawProduct(array $lines, array $o): string
    {
        $image = trim((string) ($this->data['product_image'] ?? ''));
        $src = $image !== '' ? ($this->src)($image) : '';
        $html = '';
        foreach ($lines as $i => $l) {
            $html .= $i ? $this->text($l['value']) : $this->text($l['value'], 21, true, '000000', 28);
        }

        return $this->row($this->table(($src !== '' ? '<td width="176" align="center" style="padding-right:18px;"><img src="' . e($src) . '" width="150" alt="" style="display:block;border:0;width:150px;height:auto;margin:0 auto;"></td>' : '')
            . $this->cell($html, ($src !== '' ? 'border-left:1px solid #c5cad4;padding:14px 0 14px 18px;' : 'padding:4px 0;'))), "8px {$this->t['text']}px 10px");
    }

    private function columns(array $l): array
    {
        return array_map('trim', explode('|', $l['value']));
    }

    private function drawQuestion(array $lines, array $o): string
    {
        $head = array_pad($this->columns(array_shift($lines)), 2, '');

        return $this->panel($this->table($this->cell($this->table('<td>' . $this->text($head[0], 19, true, '000000') . '</td><td align="right">' . $this->text($head[1]) . '</td>')
            . $this->text(implode('<br>', array_column($lines, 'value')), 17, false, '111111', 23, 'padding-top:4px;'), 'padding:10px 14px 13px 16px;border-radius:8px;', $this->t['grey'])), 6, 6);
    }

    private function drawAnswer(array $lines, array $o): string
    {
        $head = array_pad($this->columns(array_shift($lines)), 3, '');
        $name = html_entity_decode(strip_tags($head[0]));
        $staff = $head[1] !== 'Customer';
        $color = $staff ? $this->t['panel'] : $this->t['pink'];
        $letters = implode('', array_map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)), array_slice(preg_split('/\s+/', trim($name)) ?: [], 0, $staff ? 1 : 2)));
        $html = $this->table('<td width="48"><div style="width:36px;height:36px;border-radius:18px;background:#' . $color . ';text-align:center;">' . $this->text(e($letters), 17, true, 'ffffff', 36) . '</div></td><td>'
            . $this->text('<strong>' . $head[0] . '</strong>&nbsp; <span style="color:#' . ($staff ? $this->t['teal'] : '5d6068') . ';">' . $head[1] . '</span>') . '</td><td align="right" style="white-space:nowrap;">' . $this->text($head[2]) . '</td>');
        foreach ($lines as $i => $l) {
            $html .= $this->text($l['value'], $i ? 17 : 19, ! $i && count($lines) > 1, '111111', 24);
        }

        return $this->panel($this->table($this->cell($html, "padding:6px 14px 13px 18px;border:1px solid #c5cad4;border-left:8px solid #{$color};border-radius:8px;", 'ffffff')), 5, 5);
    }
}
