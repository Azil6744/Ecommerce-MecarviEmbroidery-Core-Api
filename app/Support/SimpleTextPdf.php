<?php

namespace App\Support;

/**
 * Minimal text-only PDF writer (Helvetica, Letter size, automatic page breaks).
 * Used for emailed chat transcripts when Live Chat Settings > Transcript Format is "PDF";
 * the Core API has no PDF library installed.
 */
class SimpleTextPdf
{
    /** @param array<int, array{0:string,1?:bool}> $lines  [text, bold] */
    public static function make(string $title, array $lines): string
    {
        $pages = [];
        $y = 0;
        $ops = '';
        $newPage = function () use (&$pages, &$ops, &$y) {
            if ($ops !== '') {
                $pages[] = $ops;
            }
            $ops = '';
            $y = 750;
        };
        $newPage();
        $write = function (string $text, bool $bold, int $size) use (&$ops, &$y, $newPage) {
            foreach (self::wrap($text, $bold ? 82 : 92) as $part) {
                if ($y < 50) {
                    $newPage();
                }
                $ops .= 'BT /' . ($bold ? 'F2' : 'F1') . " {$size} Tf 50 {$y} Td (" . self::escape($part) . ") Tj ET\n";
                $y -= $size + 5;
            }
        };
        $write($title, true, 15);
        $y -= 6;
        foreach ($lines as $line) {
            $write((string) ($line[0] ?? ''), (bool) ($line[1] ?? false), 11);
        }
        $pages[] = $ops;

        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $kids = [];
        $n = 5;
        foreach ($pages as $content) {
            $pageId = $n++;
            $contentId = $n++;
            $kids[] = "{$pageId} 0 R";
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '<< /Length ' . strlen($content) . " >>\nstream\n{$content}endstream";
        }
        $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $count = max(array_keys($objects)) + 1;
        $pdf .= "xref\n0 {$count}\n0000000000 65535 f \n";
        for ($i = 1; $i < $count; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }

        return $pdf . "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }

    private static function wrap(string $text, int $width): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [''] as $para) {
            $out = array_merge($out, explode("\n", wordwrap($para, $width, "\n", true)));
        }

        return $out;
    }

    private static function escape(string $text): string
    {
        $text = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $text) ?: preg_replace('/[^\x20-\x7E]/', '?', $text);

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text);
    }
}
