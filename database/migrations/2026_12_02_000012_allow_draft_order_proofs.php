<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The admin Order Proofs page saves proofs as "draft" (and older ones as "pending"); the database refused both. */
return new class extends Migration
{
    private const ALL = ['draft', 'pending', 'awaiting_approval', 'approved', 'rejected', 'revision_requested'];

    public function up(): void
    {
        $this->constraint(self::ALL);
    }

    public function down(): void
    {
        $this->constraint(['awaiting_approval', 'approved', 'rejected', 'revision_requested']);
    }

    private function constraint(array $values): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $quoted = implode(', ', array_map(fn ($v) => "'{$v}'", $values));
        DB::statement('ALTER TABLE ecommerce_order_proofs DROP CONSTRAINT IF EXISTS ecommerce_order_proofs_status_check');
        DB::statement("ALTER TABLE ecommerce_order_proofs ADD CONSTRAINT ecommerce_order_proofs_status_check CHECK (status IN ({$quoted}))");
    }
};
