<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fund_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('fund_id')->constrained('funds')->restrictOnDelete();
            $table->foreignId('fund_allocation_id')->constrained('fund_allocations')->restrictOnDelete();
            $table->date('entry_date');
            $table->string('event_type', 40);
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('bank_account_id')->nullable()->constrained('bank_accounts')->restrictOnDelete();
            $table->foreignId('counterparty_id')->nullable()->constrained('counterparties')->restrictOnDelete();
            $table->decimal('credit_amount', 18, 2)->default(0.00);
            $table->decimal('debit_amount', 18, 2)->default(0.00);
            $table->decimal('commitment_delta', 18, 2)->default(0.00);
            $table->decimal('running_gl_balance', 18, 2);
            $table->decimal('running_available_balance', 18, 2);
            $table->string('description', 300);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'fund_id', 'entry_date', 'id'], 'idx_fle_org_fund_date_id');
            $table->index(['organization_id', 'fund_allocation_id', 'id'], 'idx_fle_org_alloc_id');
            $table->index(['organization_id', 'bank_account_id', 'fund_id'], 'idx_fle_org_bank_fund');
            $table->index(['organization_id', 'journal_entry_id'], 'idx_fle_org_je');
            $table->index(['source_type', 'source_id'], 'idx_fle_source');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fund_ledger_entries ADD CONSTRAINT chk_fle_amounts_non_neg CHECK (credit_amount >= 0.00 AND debit_amount >= 0.00)');
            DB::statement('ALTER TABLE fund_ledger_entries ADD CONSTRAINT chk_fle_not_both_sides CHECK (NOT (credit_amount > 0.00 AND debit_amount > 0.00))');
            DB::statement('ALTER TABLE fund_ledger_entries ADD CONSTRAINT chk_fle_non_empty_mutation CHECK (credit_amount > 0.00 OR debit_amount > 0.00 OR commitment_delta != 0.00)');
            DB::statement('ALTER TABLE fund_ledger_entries ADD CONSTRAINT chk_fle_gl_balance_non_neg CHECK (running_gl_balance >= 0.00)');
            DB::statement('ALTER TABLE fund_ledger_entries ADD CONSTRAINT chk_fle_available_non_neg CHECK (running_available_balance >= 0.00)');
            DB::statement("ALTER TABLE fund_ledger_entries ADD CONSTRAINT chk_fle_event_type CHECK (event_type IN ('ALLOCATION_POSTED', 'ALLOCATION_REVERSED', 'COMMITMENT_ACTIVATED', 'COMMITMENT_RELEASED', 'REALIZATION_POSTED', 'REALIZATION_REVERSED', 'RETURN_POSTED', 'RETURN_REVERSED', 'CLOSURE_REALLOCATED'))");
            DB::statement("ALTER TABLE fund_ledger_entries ADD CONSTRAINT chk_fle_gl_events_require_je CHECK (event_type IN ('COMMITMENT_ACTIVATED', 'COMMITMENT_RELEASED') OR journal_entry_id IS NOT NULL)");

            // Enforce append-only immutability at PostgreSQL engine level (RSK-F17)
            DB::unprepared(<<<'SQL'
                CREATE OR REPLACE FUNCTION prevent_fund_ledger_entries_mutation()
                RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'fund_ledger_entries is strictly append-only and immutable (operation % rejected).', TG_OP
                        USING ERRCODE = 'P0001';
                END;
                $$ LANGUAGE plpgsql;

                CREATE TRIGGER trg_fund_ledger_entries_immutable
                BEFORE UPDATE OR DELETE ON fund_ledger_entries
                FOR EACH ROW
                EXECUTE FUNCTION prevent_fund_ledger_entries_mutation();
            SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS trg_fund_ledger_entries_immutable ON fund_ledger_entries');
            DB::unprepared('DROP FUNCTION IF EXISTS prevent_fund_ledger_entries_mutation()');
        }

        Schema::dropIfExists('fund_ledger_entries');
    }
};
