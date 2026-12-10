<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Sales & CRM builders: invoices, estimates and credit memos (admin panel only).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales_documents')) {
            return;
        }

        Schema::create('sales_documents', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20)->index();          // invoice | estimate | credit_memo
            $table->string('number', 40)->unique();       // INV-000001 / EST-000001 / CM-000001
            $table->string('status', 30)->default('draft');
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->unsignedBigInteger('related_document_id')->nullable()->index();
            $table->json('customer')->nullable();
            $table->json('details')->nullable();
            $table->json('items')->nullable();
            $table->json('charges')->nullable();
            $table->json('totals')->nullable();
            $table->json('attachments')->nullable();
            $table->text('message')->nullable();
            $table->text('terms')->nullable();
            $table->decimal('total', 12, 2)->default(0);
            $table->string('currency', 10)->default('USD');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_documents');
    }
};
