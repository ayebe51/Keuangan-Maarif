<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->decimal('allocated_amount', 18, 2)->default(0.00)->after('amount');
            $table->decimal('overpayment_amount', 18, 2)->default(0.00)->after('allocated_amount');
            $table->foreignId('gl_journal_entry_id')->nullable()->after('business_transaction_id')
                ->constrained('journal_entries')->nullOnDelete();
        });

        // Backfill allocated_amount for existing historical receipts safely
        DB::statement('UPDATE payment_receipts SET allocated_amount = amount - unallocated_amount WHERE allocated_amount = 0.00 AND unallocated_amount < amount');

        Schema::table('receivable_allocations', function (Blueprint $table) {
            $table->decimal('overpayment_amount', 18, 2)->default(0.00)->after('amount');
            $table->foreignId('credit_balance_id')->nullable()->after('payment_receipt_id')
                ->constrained('counterparty_credit_balances')->restrictOnDelete();
            $table->string('idempotency_key', 100)->nullable()->after('allocation_number');

            $table->index(['organization_id', 'credit_balance_id'], 'idx_ra_credit_balance');
            $table->index(['organization_id', 'receivable_id', 'allocation_date', 'status'], 'idx_ra_aging_lookup');
        });

        Schema::table('receivables', function (Blueprint $table) {
            $table->index(['organization_id', 'issue_date', 'status'], 'idx_rcv_aging_issue');
        });

        if (DB::getDriverName() === 'pgsql') {
            // Expand payment_receipts status constraint to support partial allocation
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_status');
            DB::statement("ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_status CHECK (status IN ('received', 'identified', 'partially_allocated', 'allocated', 'requires_review', 'rejected'))");
            DB::statement('ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_allocated_non_negative CHECK (allocated_amount >= 0.00)');
            DB::statement('ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_overpayment_non_negative CHECK (overpayment_amount >= 0.00)');
            DB::statement('ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_alloc_overpay_le_amount CHECK (allocated_amount + overpayment_amount <= amount)');

            // Constraints for receivable_allocations
            DB::statement('ALTER TABLE receivable_allocations ADD CONSTRAINT chk_alloc_overpayment_non_negative CHECK (overpayment_amount >= 0.00)');
            DB::statement('CREATE UNIQUE INDEX uk_alloc_org_idempotency ON receivable_allocations (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

            // Expand journal_entry_sources allowed types to include credit_balance and credit_application
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt'))");

            DB::statement('DROP INDEX IF EXISTS uk_alloc_org_idempotency');
            DB::statement('ALTER TABLE receivable_allocations DROP CONSTRAINT IF EXISTS chk_alloc_overpayment_non_negative');

            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_alloc_overpay_le_amount');
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_overpayment_non_negative');
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_allocated_non_negative');
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_status');
            DB::statement("ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_status CHECK (status IN ('received', 'identified', 'allocated', 'requires_review', 'rejected'))");
        }

        Schema::table('receivables', function (Blueprint $table) {
            $table->dropIndex('idx_rcv_aging_issue');
        });

        Schema::table('receivable_allocations', function (Blueprint $table) {
            $table->dropIndex('idx_ra_credit_balance');
            $table->dropIndex('idx_ra_aging_lookup');
            $table->dropForeign(['credit_balance_id']);
            $table->dropColumn([
                'overpayment_amount',
                'credit_balance_id',
                'idempotency_key',
            ]);
        });

        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->dropForeign(['gl_journal_entry_id']);
            $table->dropColumn([
                'allocated_amount',
                'overpayment_amount',
                'gl_journal_entry_id',
            ]);
        });
    }
};
