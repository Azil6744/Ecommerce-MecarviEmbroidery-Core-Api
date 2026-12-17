<?php

use App\Models\EcommerceDispute;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Dispute statuses written in other letter cases (the profile demo seeder used OPEN, UNDER REVIEW, RESOLVED, CLOSED)
 * become the admin Disputes names. "Closed" means declined, as in 2026_12_16_170000.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ecommerce_disputes' => 'status', 'ecommerce_dispute_activities' => 'status'] as $table => $column) {
            DB::table($table)->whereNotNull($column)->select('id', $column)->orderBy('id')->chunkById(500, function ($rows) use ($table, $column) {
                foreach ($rows as $row) {
                    $fixed = EcommerceDispute::normalizeStatus($row->{$column});
                    if ($fixed !== $row->{$column}) {
                        $update = [$column => $fixed];
                        if ($table === 'ecommerce_dispute_activities') {
                            // Status rows are titled with the status they moved to.
                            DB::table($table)->where('id', $row->id)->where('event', 'status')->update(['title' => $fixed]);
                        }
                        DB::table($table)->where('id', $row->id)->update($update);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        // Letter case is not restored.
    }
};
