<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_transaction_splits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('bank_transaction_id')->constrained('bank_transactions')->cascadeOnDelete();
            $table->unsignedSmallInteger('split_sequence');
            $table->decimal('amount', 18, 2);
            $table->foreignId('counterparty_id')->nullable()->constrained('counterparties')->nullOnDelete();
            $table->foreignId('target_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->foreignId('receivable_id')->nullable()->constrained('receivables')->nullOnDelete();
            $table->string('classification_type', 40);
            $table->string('description', 255);
            $table->string('status', 24)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['bank_transaction_id', 'split_sequence'], 'uq_bt_splits_tx_seq');
            $table->index(['organization_id', 'status'], 'idx_bt_splits_org_status');
            $table->index(['organization_id', 'bank_transaction_id'], 'idx_bt_splits_org_tx');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE bank_transaction_splits ADD CONSTRAINT chk_bt_splits_amount_pos CHECK (amount > 0)');
            DB::statement('ALTER TABLE bank_transaction_splits ADD CONSTRAINT chk_bt_splits_sod CHECK (approved_by IS NULL OR approved_by <> created_by)');
            DB::statement("ALTER TABLE bank_transaction_splits ADD CONSTRAINT chk_bt_splits_status CHECK (status IN ('draft', 'posted', 'cancelled'))");

            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver', 'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure', 'reconciliation_adjustment', 'payroll_run', 'payroll_disbursement', 'bank_transaction_split'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver', 'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure', 'reconciliation_adjustment', 'payroll_run', 'payroll_disbursement'))");

            DB::statement('ALTER TABLE bank_transaction_splits DROP CONSTRAINT IF EXISTS chk_bt_splits_status');
            DB::statement('ALTER TABLE bank_transaction_splits DROP CONSTRAINT IF EXISTS chk_bt_splits_sod');
            DB::statement('ALTER TABLE bank_transaction_splits DROP CONSTRAINT IF EXISTS chk_bt_splits_amount_pos');
        }

        Schema::dropIfExists('bank_transaction_splits');
    }
};
