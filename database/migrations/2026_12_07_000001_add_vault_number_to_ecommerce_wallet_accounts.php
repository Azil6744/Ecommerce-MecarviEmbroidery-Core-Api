<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('ecommerce_wallet_accounts', 'vault_number')) {
            Schema::table('ecommerce_wallet_accounts', function (Blueprint $table) {
                $table->string('vault_number', 16)->nullable()->unique()->after('wallet_code');
            });
        }

        // Give every existing vault its own random MV-XXXX-XXX number.
        $used = [];
        DB::table('ecommerce_wallet_accounts')->whereNull('vault_number')->orderBy('id')->select('id')
            ->chunkById(500, function ($rows) use (&$used) {
                foreach ($rows as $row) {
                    do {
                        $digits = str_pad((string) random_int(0, 9999999), 7, '0', STR_PAD_LEFT);
                        $number = 'MV-' . substr($digits, 0, 4) . '-' . substr($digits, 4);
                    } while (isset($used[$number]) || DB::table('ecommerce_wallet_accounts')->where('vault_number', $number)->exists());
                    $used[$number] = true;
                    DB::table('ecommerce_wallet_accounts')->where('id', $row->id)->update(['vault_number' => $number]);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ecommerce_wallet_accounts', 'vault_number')) {
            Schema::table('ecommerce_wallet_accounts', function (Blueprint $table) {
                $table->dropUnique(['vault_number']);
                $table->dropColumn('vault_number');
            });
        }
    }
};
