<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receivable_allocations', function (Blueprint $table) {
            $table->foreignId('payment_receipt_id')->nullable()->after('receivable_id')
                ->constrained('payment_receipts')->restrictOnDelete();
            $table->foreignId('business_transaction_id')->nullable()->after('payment_receipt_id')
                ->constrained('business_transactions')->restrictOnDelete();
            $table->string('allocation_number', 50)->nullable()->after('business_transaction_id');
            $table->string('status', 30)->default('allocated')->after('allocation_type'); // allocated, reversed
            $table->foreignId('reversal_journal_entry_id')->nullable()->after('status')
                ->constrained('journal_entries')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable()->after('reversal_journal_entry_id');
            $table->foreignId('reversed_by')->nullable()->after('reversed_at')
                ->constrained('users')->nullOnDelete();

            $table->index(['organization_id', 'payment_receipt_id'], 'idx_ra_payment_receipt');
            $table->index(['organization_id', 'business_transaction_id'], 'idx_ra_business_transaction');
            $table->index(['organization_id', 'status'], 'idx_ra_status');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE receivable_allocations ADD CONSTRAINT chk_alloc_amount_positive CHECK (amount > 0.00)');
            DB::statement("ALTER TABLE receivable_allocations ADD CONSTRAINT chk_alloc_status CHECK (status IN ('allocated', 'reversed'))");

            // Expand journal_entry_sources allowed types to include receivable_allocation and payment_receipt
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE receivable_allocations DROP CONSTRAINT IF EXISTS chk_alloc_amount_positive');
            DB::statement('ALTER TABLE receivable_allocations DROP CONSTRAINT IF EXISTS chk_alloc_status');

            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable'))");
        }

        Schema::table('receivable_allocations', function (Blueprint $table) {
            $table->dropIndex('idx_ra_payment_receipt');
            $table->dropIndex('idx_ra_business_transaction');
            $table->dropIndex('idx_ra_status');
            $table->dropForeign(['payment_receipt_id']);
            $table->dropForeign(['business_transaction_id']);
            $table->dropForeign(['reversal_journal_entry_id']);
            $table->dropForeign(['reversed_by']);
            $table->dropColumn([
                'payment_receipt_id',
                'business_transaction_id',
                'allocation_number',
                'status',
                'reversal_journal_entry_id',
                'reversed_at',
                'reversed_by',
            ]);
        });
    }
};
