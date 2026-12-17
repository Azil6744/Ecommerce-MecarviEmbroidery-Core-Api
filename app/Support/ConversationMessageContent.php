<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * Message text and attachments for the Messages pages.
 *
 * Messages are written in a small rich-text editor (bold, italic, underline, lists, alignment, links),
 * so the body is HTML. Only those tags survive; every attribute except a safe link href and a
 * text-align style is dropped. Older messages are plain text, optionally with an
 * "[attachment:{json}]" tag, and are still read.
 */
class ConversationMessageContent
{
    public const ALLOWED_TAGS = '<b><strong><i><em><u><ul><ol><li><p><div><br><a><span>';

    /** Extensions a customer or admin may attach (create popup: PDF, JPG, PNG, DOC, DOCX). */
    public const FILE_MIMES = 'pdf,jpg,jpeg,png,doc,docx';

    /** Max size per file in kilobytes (10 MB). */
    public const FILE_MAX_KB = 10240;

    public const MAX_FILES = 5;

    public static function clean(?string $html): string
    {
        $html = trim((string) $html);
        if ($html === '') {
            return '';
        }

        // Plain text (no tags): keep it as typed.
        if (! preg_match('/<[a-z][\s\S]*>/i', $html)) {
            return $html;
        }

        $html = preg_replace('#<(script|style|iframe|object|embed)[^>]*>.*?</\1>#is', '', $html) ?? '';
        $html = strip_tags($html, self::ALLOWED_TAGS);

        $html = preg_replace_callback('#<(/?)([a-z0-9]+)([^>]*)>#i', function ($m) {
            $closing = $m[1];
            $tag = strtolower($m[2]);
            $attrs = $m[3];
            if ($closing === '/') {
                return "</{$tag}>";
            }
            $keep = '';
            if ($tag === 'a' && preg_match('/href\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $attrs, $h)) {
                $href = html_entity_decode($h[2] !== '' ? $h[2] : ($h[3] ?? ''), ENT_QUOTES);
                if (preg_match('#^(https?://|mailto:)#i', trim($href))) {
                    $keep .= ' href="' . htmlspecialchars(trim($href), ENT_QUOTES) . '" target="_blank" rel="noopener noreferrer"';
                }
            }
            if (in_array($tag, ['p', 'div', 'li', 'ul', 'ol'], true)
                && preg_match('/text-align\s*:\s*(left|right|center|justify)/i', $attrs, $a)) {
                $keep .= ' style="text-align:' . strtolower($a[1]) . '"';
            }
            return "<{$tag}{$keep}>";
        }, $html) ?? '';

        return trim($html);
    }

    /** True when the message has no visible text (e.g. "<p><br></p>"). */
    public static function isBlank(?string $html): bool
    {
        return trim(str_replace("\u{00A0}", ' ', self::plain($html))) === '';
    }

    /** Plain text of a message (for list previews, search and emails). */
    public static function plain(?string $text): string
    {
        $text = (string) $text;
        $text = preg_replace('/\[attachment:\{.*?\}\]/s', '', $text) ?? $text;
        $text = preg_replace('#<(br|/p|/div|/li)\s*/?>#i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);

        return trim(preg_replace("/[ \t]+/", ' ', $text) ?? $text);
    }

    /** Legacy "[attachment:{...}]" tags embedded in the message text. */
    public static function legacyAttachments(?string $text): array
    {
        if (! preg_match_all('/\[attachment:(\{.*?\})\]/s', (string) $text, $matches)) {
            return [];
        }
        $out = [];
        foreach ($matches[1] as $json) {
            $data = json_decode($json, true);
            if (is_array($data) && ! empty($data['name'])) {
                $out[] = [
                    'name' => (string) $data['name'],
                    'size' => (string) ($data['size'] ?? ''),
                    'type' => (string) ($data['type'] ?? 'file'),
                    'url' => $data['url'] ?? null,
                ];
            }
        }

        return $out;
    }

    /** Message text without legacy attachment tags. */
    public static function body(?string $text): string
    {
        return trim(preg_replace('/\[attachment:\{.*?\}\]/s', '', (string) $text) ?? '');
    }

    /** Validation rules for the uploaded files of one message ("files[]", or the older single "file"/"attachment"). */
    public static function fileRules(): array
    {
        $file = ['file', 'mimes:' . self::FILE_MIMES, 'max:' . self::FILE_MAX_KB];

        return [
            'files' => ['nullable', 'array', 'max:' . self::MAX_FILES],
            'files.*' => $file,
            'file' => array_merge(['nullable'], $file),
            'attachment' => array_merge(['nullable'], $file),
        ];
    }

    /** @return UploadedFile[] */
    public static function uploadedFiles(Request $request): array
    {
        $files = [];
        foreach ((array) $request->file('files', []) as $f) {
            if ($f instanceof UploadedFile) {
                $files[] = $f;
            }
        }
        foreach (['file', 'attachment'] as $key) {
            $f = $request->file($key);
            if ($f instanceof UploadedFile) {
                $files[] = $f;
            }
        }

        return $files;
    }

    public static function hasFiles(Request $request): bool
    {
        return count(self::uploadedFiles($request)) > 0;
    }

    /** Store the files on the public disk and return the attachment list saved on the message. */
    public static function storeFiles(array $files, int $conversationId): array
    {
        $out = [];
        foreach ($files as $file) {
            $path = $file->store('conversation-attachments/' . $conversationId, 'public');
            $mime = $file->getClientMimeType() ?: 'application/octet-stream';
            $bytes = (int) ($file->getSize() ?: 0);
            $out[] = [
                'name' => $file->getClientOriginalName(),
                'size' => self::formatSize($bytes),
                'bytes' => $bytes,
                'type' => str_starts_with($mime, 'image/') ? 'image' : (str_contains($mime, 'pdf') ? 'pdf' : 'document'),
                'mime' => $mime,
                'path' => $path,
                'url' => asset('storage/' . $path),
            ];
        }

        return $out;
    }

    public static function formatSize(int $bytes): string
    {
        if ($bytes >= 1048576) {
            return rtrim(rtrim(number_format($bytes / 1048576, 1), '0'), '.') . ' MB';
        }

        return max(1, (int) round($bytes / 1024)) . ' KB';
    }
}
