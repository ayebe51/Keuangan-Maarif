<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fund_realizations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('fund_id')->constrained('funds')->restrictOnDelete();
            $table->foreignId('fund_allocation_id')->constrained('fund_allocations')->restrictOnDelete();
            $table->foreignId('fund_commitment_id')->nullable()->constrained('fund_commitments')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->string('realization_number', 50);
            $table->date('realization_date');
            $table->foreignId('counterparty_id')->nullable()->constrained('counterparties')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->foreignId('business_transaction_id')->nullable()->constrained('business_transactions')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->decimal('returned_amount', 18, 2)->default(0.00);
            $table->boolean('from_committed')->default(false);
            $table->string('description', 300);
            $table->string('reference_document', 150)->nullable();
            $table->string('status', 30)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('posted_by_rule_id')->nullable()->constrained('classification_rules')->restrictOnDelete();
            $table->foreignId('posted_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'realization_number'], 'uk_frl_org_number');
            $table->unique(['organization_id', 'idempotency_key'], 'uk_frl_org_idem');
            $table->index(['organization_id', 'fund_id', 'status'], 'idx_frl_org_fund_status');
            $table->index(['organization_id', 'fund_allocation_id', 'status'], 'idx_frl_org_alloc_status');
            $table->index(['organization_id', 'business_transaction_id'], 'idx_frl_org_bt');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fund_realizations ADD CONSTRAINT chk_frl_amount_positive CHECK (amount > 0.00)');
            DB::statement('ALTER TABLE fund_realizations ADD CONSTRAINT chk_frl_returned_bounds CHECK (returned_amount >= 0.00 AND returned_amount <= amount)');
            DB::statement('ALTER TABLE fund_realizations ADD CONSTRAINT chk_frl_from_committed_link CHECK (from_committed = false OR fund_commitment_id IS NOT NULL)');
            DB::statement("ALTER TABLE fund_realizations ADD CONSTRAINT chk_frl_status CHECK (status IN ('draft', 'pending_approval', 'posted', 'reversed', 'rejected', 'cancelled'))");
            DB::statement('ALTER TABLE fund_realizations ADD CONSTRAINT chk_frl_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR created_by != approved_by)');
            DB::statement('ALTER TABLE fund_realizations ADD CONSTRAINT chk_frl_zero_spoofing CHECK (NOT (approved_by IS NOT NULL AND posted_by_rule_id IS NOT NULL))');

            // Partial unique index: one bank OUT business_transaction can have at most one POSTED realization (RSK-F15)
            DB::statement("CREATE UNIQUE INDEX uk_frl_org_bt_posted ON fund_realizations (organization_id, business_transaction_id) WHERE business_transaction_id IS NOT NULL AND status = 'posted'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS uk_frl_org_bt_posted');
            DB::statement('ALTER TABLE fund_realizations DROP CONSTRAINT IF EXISTS chk_frl_zero_spoofing');
            DB::statement('ALTER TABLE fund_realizations DROP CONSTRAINT IF EXISTS chk_frl_maker_checker');
            DB::statement('ALTER TABLE fund_realizations DROP CONSTRAINT IF EXISTS chk_frl_status');
            DB::statement('ALTER TABLE fund_realizations DROP CONSTRAINT IF EXISTS chk_frl_from_committed_link');
            DB::statement('ALTER TABLE fund_realizations DROP CONSTRAINT IF EXISTS chk_frl_returned_bounds');
            DB::statement('ALTER TABLE fund_realizations DROP CONSTRAINT IF EXISTS chk_frl_amount_positive');
        }

        Schema::dropIfExists('fund_realizations');
    }
};
