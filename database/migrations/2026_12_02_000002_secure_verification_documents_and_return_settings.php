<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_settings') && ! Schema::hasColumn('site_settings', 'return_settings')) {
            Schema::table('site_settings', fn (Blueprint $t) => $t->json('return_settings')->nullable());
        }

        // ID and card photos were in the public folder: move them to private storage.
        foreach (DB::table('ecommerce_order_verifications')->whereNotNull('submitted_documents')->get(['id', 'submitted_documents']) as $row) {
            $documents = json_decode($row->submitted_documents, true);
            if (! is_array($documents)) {
                continue;
            }
            foreach ($documents as &$doc) {
                $url = (string) ($doc['file_url'] ?? '');
                if (! preg_match('#/storage/(verifications/.+)$#', $url, $m) || ! Storage::disk('public')->exists($m[1])) {
                    continue;
                }
                $private = "verifications/{$row->id}/" . basename($m[1]);
                if (Storage::disk('local')->put($private, Storage::disk('public')->get($m[1]))) {
                    Storage::disk('public')->delete($m[1]);
                    $doc['path'] = $private;
                    unset($doc['file_url']);
                }
            }
            unset($doc);
            DB::table('ecommerce_order_verifications')->where('id', $row->id)->update(['submitted_documents' => json_encode($documents)]);
        }

        // Files whose verification record is gone must not stay public either. (Never touch real files from tests.)
        if (! app()->environment('testing')) {
            foreach (Storage::disk('public')->allFiles('verifications') as $file) {
                if (Storage::disk('local')->put('verifications/unlinked/' . basename($file), Storage::disk('public')->get($file))) {
                    Storage::disk('public')->delete($file);
                }
            }
        }
    }

    public function down(): void
    {
        // Documents stay private.
        Schema::table('site_settings', fn (Blueprint $t) => $t->dropColumn('return_settings'));
    }
};
