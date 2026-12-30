<?php

namespace App\Support;

use Illuminate\Support\Facades\Log;

/** Small copies of product, review and intake photos, so an email never carries the original file. */
final class EmailPhotos
{
    private const FOLDER = 'email-thumbs';

    /**
     * The address of a copy of exactly this size. $cover fills the size and cuts the rest, otherwise the
     * whole photo stays visible. A photo on another website is returned as it is; one that is gone gives ''.
     */
    public static function thumb(mixed $photo, int $width, int $height, bool $cover = false): string
    {
        $photo = is_string($photo) ? trim($photo) : '';
        if ($photo === '') {
            return '';
        }
        try {
            $file = null;
            if (preg_match('#^data:image/[\w.+-]+;base64,(.+)$#s', $photo, $m)) {
                $body = base64_decode($m[1], true) ?: '';
            } else {
                $file = self::file($photo);
                if (! $file) {
                    return preg_match('#^https://#i', $photo) ? $photo : '';
                }
                $body = null;
            }
            $name = md5(($file ? $file . filemtime($file) : $body) . "|{$width}x{$height}|" . (int) $cover) . '.png';
            $target = storage_path('app/public/' . self::FOLDER . '/' . $name);
            if (! is_file($target)) {
                $size = $file ? @getimagesize($file) : @getimagesizefromstring($body);
                // Larger pictures would need too much memory to open.
                if (! $size || $size[0] * $size[1] > 50_000_000 || ! ($from = @imagecreatefromstring($body ?? (string) file_get_contents($file)))) {
                    return '';
                }
                is_dir(dirname($target)) || @mkdir(dirname($target), 0775, true);
                $to = imagecreatetruecolor($width, $height);
                imagealphablending($to, false);
                imagesavealpha($to, true);
                imagefill($to, 0, 0, imagecolorallocatealpha($to, 255, 255, 255, 127));
                [$w, $h] = [$size[0], $size[1]];
                $scale = $cover ? max($width / $w, $height / $h) : min($width / $w, $height / $h);
                [$dw, $dh] = [(int) round($w * $scale), (int) round($h * $scale)];
                imagecopyresampled($to, $from, intdiv($width - $dw, 2), intdiv($height - $dh, 2), 0, 0, $dw, $dh, $w, $h);
                if (! imagepng($to, $target, 9)) {
                    return '';
                }
            }

            return '/storage/' . self::FOLDER . '/' . $name;
        } catch (\Throwable $e) {
            Log::warning('Email photo could not be prepared: ' . $e->getMessage());

            return '';
        }
    }

    /** The photo on this server; null when it is somewhere else. */
    private static function file(string $photo): ?string
    {
        $path = rawurldecode((string) parse_url($photo, PHP_URL_PATH));
        if (str_contains($path, '..')) {
            return null;
        }
        $path = str_contains($path, '/storage/') ? substr($path, strpos($path, '/storage/') + 9) : (preg_match('#^https?://#i', $photo) ? '' : ltrim($path, '/'));
        foreach ($path === '' ? [] : [storage_path('app/public/' . $path), public_path($path)] as $file) {
            if (is_file($file) && preg_match('/\.(png|jpe?g|webp|gif|bmp)$/i', $file)) {
                return $file;
            }
        }

        return null;
    }
}
