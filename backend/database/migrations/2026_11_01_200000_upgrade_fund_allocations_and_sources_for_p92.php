<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fund_allocations', function (Blueprint $table) {
            $table->string('allocation_number', 50)->nullable()->after('fiscal_period_id');
            $table->date('allocation_date')->nullable()->after('allocation_number');
            $table->string('source_type', 30)->default('internal_earmark')->after('allocation_date');
            $table->foreignId('source_account_id')
                ->nullable()
                ->after('source_type')
                ->constrained('accounts')
                ->restrictOnDelete();
            $table->foreignId('bank_account_id')
                ->nullable()
                ->after('source_account_id')
                ->constrained('bank_accounts')
                ->restrictOnDelete();
            $table->foreignId('business_transaction_id')
                ->nullable()
                ->after('bank_account_id')
                ->constrained('business_transactions')
                ->restrictOnDelete();
            $table->string('reference_document', 150)->nullable()->after('description');
            $table->foreignId('created_by')
                ->nullable()
                ->after('status')
                ->constrained('users')
                ->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable()->after('created_by');
            $table->foreignId('approved_by')
                ->nullable()
                ->after('submitted_at')
                ->constrained('users')
                ->restrictOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->foreignId('rejected_by')
                ->nullable()
                ->after('approved_at')
                ->constrained('users')
                ->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            $table->text('rejection_reason')->nullable()->after('rejected_at');
            $table->foreignId('posted_journal_entry_id')
                ->nullable()
                ->after('rejection_reason')
                ->constrained('journal_entries')
                ->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')
                ->nullable()
                ->after('posted_journal_entry_id')
                ->constrained('journal_entries')
                ->restrictOnDelete();
            $table->string('idempotency_key', 100)->nullable()->after('reversal_journal_entry_id');

            $table->unique(['organization_id', 'allocation_number'], 'uk_fund_alloc_org_number');
            $table->unique(['organization_id', 'idempotency_key'], 'uk_fund_alloc_org_idem');
            $table->index(['organization_id', 'status'], 'idx_fund_alloc_org_status');
            $table->index(['organization_id', 'allocation_date'], 'idx_fund_alloc_org_date');
            $table->index(['organization_id', 'posted_journal_entry_id'], 'idx_fund_alloc_org_posted_je');
        });

        if (DB::getDriverName() === 'pgsql') {
            // Remediate legacy Phase 3 CHECK constraints (GAP-06, RSK-F03, RSK-F04)
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_amounts_non_neg');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_disbursed_lte_allocated');

            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_amounts_non_neg CHECK (allocated_amount >= 0.00 AND committed_amount >= 0.00 AND disbursed_amount >= 0.00 AND returned_amount >= 0.00)');
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_allocated_positive CHECK (allocated_amount > 0.00)');
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_returned_lte_disbursed CHECK (returned_amount <= disbursed_amount)');
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_available_non_neg CHECK ((allocated_amount - committed_amount - disbursed_amount + returned_amount) >= 0.00)');
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_net_disbursed_lte_allocated CHECK ((disbursed_amount - returned_amount) <= allocated_amount)');
            DB::statement("ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_status CHECK (status IN ('draft', 'pending_approval', 'active', 'completed', 'cancelled', 'rejected', 'reversed'))");
            DB::statement("ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_source_type CHECK (source_type IN ('cash_receipt', 'internal_earmark', 'opening_balance', 'reallocation'))");
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR created_by != approved_by)');

            // Extend canonical journal_entry_sources types for Phase 9 Fund Subledger
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver', 'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver'))");

            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_maker_checker');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_source_type');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_status');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_net_disbursed_lte_allocated');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_available_non_neg');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_returned_lte_disbursed');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_allocated_positive');
            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS chk_fund_alloc_amounts_non_neg');

            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_amounts_non_neg CHECK (allocated_amount >= 0 AND disbursed_amount >= 0 AND returned_amount >= 0)');
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT chk_fund_alloc_disbursed_lte_allocated CHECK (disbursed_amount <= allocated_amount)');
        }

        Schema::table('fund_allocations', function (Blueprint $table) {
            $table->dropIndex('idx_fund_alloc_org_posted_je');
            $table->dropIndex('idx_fund_alloc_org_date');
            $table->dropIndex('idx_fund_alloc_org_status');
            $table->dropUnique('uk_fund_alloc_org_idem');
            $table->dropUnique('uk_fund_alloc_org_number');
            $table->dropForeign(['reversal_journal_entry_id']);
            $table->dropForeign(['posted_journal_entry_id']);
            $table->dropForeign(['rejected_by']);
            $table->dropForeign(['approved_by']);
            $table->dropForeign(['created_by']);
            $table->dropForeign(['business_transaction_id']);
            $table->dropForeign(['bank_account_id']);
            $table->dropForeign(['source_account_id']);
            $table->dropColumn([
                'allocation_number',
                'allocation_date',
                'source_type',
                'source_account_id',
                'bank_account_id',
                'business_transaction_id',
                'reference_document',
                'created_by',
                'submitted_at',
                'approved_by',
                'approved_at',
                'rejected_by',
                'rejected_at',
                'rejection_reason',
                'posted_journal_entry_id',
                'reversal_journal_entry_id',
                'idempotency_key',
            ]);
        });
    }
};
