<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * These three texts are notices for the team ("a new order was placed by ..."), but they were set to go
 * to the customer, who already gets the confirmation. They now go to the team only.
 */
return new class extends Migration
{
    private const KEYS = ['new_order', 'customer_qoute_request', 'message_from_customer'];

    public function up(): void
    {
        DB::table('email_templates')->whereIn('event_key', self::KEYS)->update(['send_to_customer' => false, 'send_to_admin' => true]);
    }

    public function down(): void
    {
        DB::table('email_templates')->whereIn('event_key', self::KEYS)->update(['send_to_customer' => true, 'send_to_admin' => false]);
    }
};
