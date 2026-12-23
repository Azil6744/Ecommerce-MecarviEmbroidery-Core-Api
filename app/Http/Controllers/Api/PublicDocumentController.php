<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\DocumentLinks;

/** Opens the document a customer was emailed about (the link itself is the key). */
class PublicDocumentController extends Controller
{
    public function show(string $kind, int $id, string $token)
    {
        abort_unless(in_array($kind, ['sales', 'contract', 'sample'], true) && hash_equals(DocumentLinks::token($kind, $id), $token), 404);
        $file = DocumentLinks::file($kind, $id);
        abort_unless((bool) $file, 404, 'This document is no longer available.');
        // Only PDFs and pictures open in the browser; any other file is downloaded.
        $known = in_array($file['mime'], ['application/pdf', 'image/png', 'image/jpeg'], true);
        $inline = $known && ! request()->boolean('download');

        return response($file['body'], 200, [
            'Content-Type' => $known ? $file['mime'] : 'application/octet-stream',
            'Content-Disposition' => ($inline ? 'inline' : 'attachment') . '; filename="' . preg_replace('/[^A-Za-z0-9._ -]/', '_', $file['name']) . '"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
