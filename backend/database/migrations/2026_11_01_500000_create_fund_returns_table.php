<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fund_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('fund_id')->constrained('funds')->restrictOnDelete();
            $table->foreignId('fund_allocation_id')->constrained('fund_allocations')->restrictOnDelete();
            $table->foreignId('fund_realization_id')->constrained('fund_realizations')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->string('return_number', 50);
            $table->date('return_date');
            $table->foreignId('counterparty_id')->nullable()->constrained('counterparties')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->foreignId('business_transaction_id')->nullable()->constrained('business_transactions')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->text('reason');
            $table->string('reference_document', 150)->nullable();
            $table->string('status', 30)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('posted_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'return_number'], 'uk_frt_org_number');
            $table->unique(['organization_id', 'idempotency_key'], 'uk_frt_org_idem');
            $table->index(['organization_id', 'fund_id', 'status'], 'idx_frt_org_fund_status');
            $table->index(['organization_id', 'fund_allocation_id', 'status'], 'idx_frt_org_alloc_status');
            $table->index(['organization_id', 'fund_realization_id', 'status'], 'idx_frt_org_frl_status');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fund_returns ADD CONSTRAINT chk_frt_amount_positive CHECK (amount > 0.00)');
            DB::statement("ALTER TABLE fund_returns ADD CONSTRAINT chk_frt_status CHECK (status IN ('draft', 'pending_approval', 'posted', 'reversed', 'rejected', 'cancelled'))");
            DB::statement('ALTER TABLE fund_returns ADD CONSTRAINT chk_frt_maker_checker CHECK (approved_by IS NULL OR created_by != approved_by)');
            DB::statement("CREATE UNIQUE INDEX uk_frt_org_bt_posted ON fund_returns (organization_id, business_transaction_id) WHERE business_transaction_id IS NOT NULL AND status = 'posted'");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS uk_frt_org_bt_posted');
            DB::statement('ALTER TABLE fund_returns DROP CONSTRAINT IF EXISTS chk_frt_maker_checker');
            DB::statement('ALTER TABLE fund_returns DROP CONSTRAINT IF EXISTS chk_frt_status');
            DB::statement('ALTER TABLE fund_returns DROP CONSTRAINT IF EXISTS chk_frt_amount_positive');
        }

        Schema::dropIfExists('fund_returns');
    }
};
