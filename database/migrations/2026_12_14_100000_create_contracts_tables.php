<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Admin Contracts module (user's mockups, 2026-12-14): contracts plus their payment schedule,
 * milestones, amendments, documents, internal notes, payment contact history and activity log.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contracts')) {
            Schema::create('contracts', function (Blueprint $table) {
                $table->id();
                $table->string('number', 40)->unique();            // CTR-2026-014
                $table->string('contract_type', 120)->nullable();
                $table->string('title')->nullable();
                $table->text('description')->nullable();
                $table->string('status', 20)->default('pending')->index(); // pending | active | expired | cancelled
                $table->decimal('value', 14, 2)->default(0);
                $table->string('payment_terms', 120)->nullable();
                $table->date('start_date')->nullable();
                $table->date('end_date')->nullable();
                $table->string('version', 20)->default('v1.0');
                $table->boolean('renewal_option')->default(false);
                $table->text('deliverables')->nullable();
                $table->text('scope_of_work')->nullable();
                $table->text('notes')->nullable();
                $table->string('billing_frequency', 120)->nullable();
                $table->json('accepted_methods')->nullable();
                $table->string('currency', 10)->default('USD');
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->json('provider')->nullable();   // company, contact, address, email, phone
                $table->json('client')->nullable();     // company, contact, address, email, phone, fax, website
                $table->json('sections')->nullable();   // [{title, body}]
                $table->json('signatures')->nullable(); // {provider: {signature, name, title, date}, client: {...}}
                $table->boolean('notify_client')->default(false);
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contract_payments')) {
            Schema::create('contract_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
                $table->string('description');
                $table->decimal('amount', 14, 2)->default(0);
                $table->date('due_date')->nullable();
                $table->string('status', 20)->default('pending'); // pending | paid
                $table->date('paid_at')->nullable();
                $table->string('method', 120)->nullable();
                $table->string('transaction_id', 40)->nullable();
                $table->string('reference', 190)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contract_milestones')) {
            Schema::create('contract_milestones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
                $table->string('title');
                $table->string('description', 500)->nullable();
                $table->string('icon', 40)->default('flag');
                $table->date('due_date')->nullable();
                $table->string('status', 20)->default('pending'); // pending | in_progress | completed
                $table->date('completed_at')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contract_amendments')) {
            Schema::create('contract_amendments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
                $table->string('number', 20);                       // AMD-001 (per contract)
                $table->string('title');
                $table->text('description')->nullable();
                $table->date('effective_date')->nullable();
                $table->decimal('value_change', 14, 2)->default(0);
                $table->string('term_change')->nullable();
                $table->date('new_end_date')->nullable();
                $table->string('status', 20)->default('pending'); // pending | effective | superseded
                $table->boolean('applied')->default(false);       // value / end date already applied to the contract
                $table->unsignedBigInteger('created_by')->nullable();
                $table->string('created_by_name')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contract_documents')) {
            Schema::create('contract_documents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
                $table->unsignedBigInteger('amendment_id')->nullable()->index();
                $table->string('name');
                $table->string('path');
                $table->unsignedBigInteger('size')->default(0);
                $table->string('mime', 120)->nullable();
                $table->unsignedInteger('pages')->nullable();
                $table->string('document_type', 60)->default('Other'); // Contract | Scope of Work | Terms | Pricing | Addendum | Amendment | Other
                $table->string('version', 20)->nullable();
                $table->boolean('is_current')->default(true);
                $table->boolean('generated')->default(false);   // made from the contract itself
                $table->unsignedBigInteger('uploaded_by')->nullable();
                $table->string('uploaded_by_name')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contract_notes')) {
            Schema::create('contract_notes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
                $table->unsignedBigInteger('parent_id')->nullable()->index();
                $table->string('note_type', 120)->nullable();
                $table->text('body');
                $table->string('visibility', 20)->default('team'); // team | private
                $table->json('attachments')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('author_name')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contract_contacts')) {
            Schema::create('contract_contacts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
                $table->date('contacted_on');
                $table->string('method', 120);
                $table->string('contact_person')->nullable();   // who was spoken to
                $table->string('contacted_by')->nullable();     // admin who made the contact
                $table->text('notes')->nullable();
                $table->date('next_follow_up')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('contract_activities')) {
            Schema::create('contract_activities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('contract_id')->constrained('contracts')->cascadeOnDelete();
                $table->string('category', 30)->index();   // contract | payment | milestone | amendment | note | document
                $table->string('action', 60);
                $table->string('title');
                $table->text('description')->nullable();
                $table->boolean('system')->default(false); // true: done by the system, not a person
                $table->json('meta')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->timestamp('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['contract_activities', 'contract_contacts', 'contract_notes', 'contract_documents', 'contract_amendments', 'contract_milestones', 'contract_payments', 'contracts'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
