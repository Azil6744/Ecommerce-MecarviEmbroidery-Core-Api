<?php

namespace App\Support;

use App\Models\SiteSetting;
use Illuminate\Support\Facades\File;

/**
 * Emails follow Settings > Theme Colors: teal is the primary color and pink the secondary color.
 * With the standard colors the approved designs are shown exactly as they are; with other colors every teal
 * and pink shade, also inside the pictures, becomes the same shade of the chosen color. Red, orange, green
 * and grey keep their meaning.
 */
final class EmailThemeColors
{
    private const STANDARD = ['008080', 'e91e63'];

    /** How strong the teal and the pink of the approved designs are. */
    private const STRENGTH = [0.3, 0.98];

    /** @var array<string, string> */
    private static array $known = [];

    /** @param array{0: string, 1: string} $colors primary and secondary, six digits */
    private function __construct(private readonly array $colors)
    {
    }

    /** Null while both colors are the standard ones. */
    public static function current(): ?self
    {
        try {
            $row = SiteSetting::query()->orderBy('id')->first(['theme_primary_color', 'theme_secondary_color']);
        } catch (\Throwable) {
            return null;
        }

        return self::of($row?->theme_primary_color, $row?->theme_secondary_color);
    }

    public static function of(?string $primary, ?string $secondary): ?self
    {
        $colors = [];
        foreach ([$primary, $secondary] as $i => $color) {
            $hex = strtolower(ltrim(trim((string) $color), '#'));
            $hex = preg_match('/^[0-9a-f]{3}$/', $hex) ? $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2] : $hex;
            $colors[$i] = preg_match('/^[0-9a-f]{6}$/', $hex) ? $hex : self::STANDARD[$i];
        }

        return $colors === self::STANDARD ? null : new self($colors);
    }

    /** Colors in the styles of an email; texts such as "Order #203866" are not touched. */
    public function html(string $html): string
    {
        $swap = fn ($m) => preg_replace_callback('/#([0-9a-f]{6})\b/i', fn ($c) => '#' . $this->shade(strtolower($c[1])), $m[0]);

        return preg_replace_callback(['/(?:style|bgcolor)="[^"]*"/i', '/<style>.*?<\/style>/s'], $swap, $html) ?? $html;
    }

    public function shade(string $hex): string
    {
        $key = implode('', $this->colors) . $hex;

        return self::$known[$key] ??= $this->change($hex);
    }

    private function change(string $hex): string
    {
        $c = self::parts($hex);
        [$low, $high] = [min($c), max($c)];
        $strong = $high - $low;
        if ($strong < 0.022) {
            return $hex;
        }
        $hue = match ($high) {
            $c[0] => fmod(($c[1] - $c[2]) / $strong + 6, 6),
            $c[1] => ($c[2] - $c[0]) / $strong + 2,
            default => ($c[0] - $c[1]) / $strong + 4,
        } * 60;
        $which = $hue >= 143 && $hue <= 206 ? 0 : ($hue >= 308 && $hue <= 346 ? 1 : null);
        if ($which === null || $this->colors[$which] === self::STANDARD[$which]) {
            return $hex;
        }
        if ($which === 0 && $low < 0.35 && $strong > self::STRENGTH[0]) {
            $strong = max(self::STRENGTH[0], $strong - 0.16); // the panels are all about as dark as the main teal
        }
        $new = self::parts($this->colors[$which]);
        $most = max(max($new), 0.01);
        $gain = 1 + ($most / self::STRENGTH[$which] - 1) * (1 - $low) ** 2;
        $out = array_map(fn ($v) => max(0, min(1, $low + $strong * $gain * $v / $most)), $new);

        // The main shades are exactly the chosen color.
        $near = max(array_map(fn ($a, $b) => abs($a - $b), $out, $new));

        return $near < ($which ? 0.12 : 0.09) ? $this->colors[$which] : self::hex($out);
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function parts(string $hex): array
    {
        return array_map(fn ($p) => hexdec($p) / 255, str_split($hex, 2));
    }

    private static function hex(array $c): string
    {
        return vsprintf('%02x%02x%02x', array_map(fn ($v) => (int) round($v * 255), $c));
    }

    /** The same picture in the chosen colors; made once and then kept. */
    public function picture(string $file): string
    {
        if (! function_exists('imagecreatefrompng')) {
            return $file;
        }
        $copy = storage_path('app/email-theme/' . implode('-', $this->colors) . '/' . basename($file));
        if (is_file($copy) && filemtime($copy) >= filemtime($file)) {
            return $copy;
        }
        $image = @imagecreatefrompng($file);
        if (! $image) {
            return $file;
        }
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        [$w, $h] = [imagesx($image), imagesy($image)];
        $done = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $at = imagecolorat($image, $x, $y);
                if (($at >> 24) === 127) {
                    continue;
                }
                $rgb = $at & 0xFFFFFF;
                $new = $done[$rgb] ??= hexdec($this->change(sprintf('%06x', $rgb)));
                if ($new !== $rgb) {
                    imagesetpixel($image, $x, $y, ($at & 0x7F000000) | $new);
                }
            }
        }
        try {
            File::ensureDirectoryExists(dirname($copy));
            $part = $copy . '.' . uniqid('', true);
            $saved = imagepng($image, $part, 6) && @rename($part, $copy);
        } catch (\Throwable) {
            $saved = false;
        }

        return $saved ? $copy : $file;
    }
}
