<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('counterparty_credit_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('counterparty_id')->constrained('counterparties')->restrictOnDelete();
            $table->string('credit_number', 50);
            $table->string('credit_type', 30)->default('overpayment_credit'); // overpayment_credit, unapplied_credit
            $table->foreignId('source_payment_receipt_id')->nullable()->constrained('payment_receipts')->restrictOnDelete();
            $table->foreignId('source_bank_transaction_id')->nullable()->constrained('bank_transactions')->restrictOnDelete();
            $table->foreignId('source_business_transaction_id')->nullable()->constrained('business_transactions')->restrictOnDelete();
            $table->foreignId('source_receivable_id')->nullable()->constrained('receivables')->restrictOnDelete();
            $table->foreignId('source_allocation_id')->nullable()->constrained('receivable_allocations')->restrictOnDelete();
            $table->foreignId('source_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('currency', 3)->default('IDR');
            $table->decimal('original_amount', 18, 2);
            $table->decimal('applied_amount', 18, 2)->default(0.00);
            $table->decimal('reversed_amount', 18, 2)->default(0.00);
            $table->decimal('available_amount', 18, 2);
            $table->decimal('refundable_amount', 18, 2)->default(0.00);
            $table->string('status', 30)->default('available'); // available, partially_applied, fully_applied, reversed
            $table->date('credit_date');
            $table->text('notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'credit_number'], 'uk_ccb_org_number');
            $table->index(['organization_id', 'counterparty_id', 'status'], 'idx_ccb_org_cp_status');
            $table->index(['organization_id', 'source_payment_receipt_id'], 'idx_ccb_org_receipt');
            $table->index(['organization_id', 'credit_date'], 'idx_ccb_org_date');
        });

        Schema::create('credit_balance_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('credit_balance_id')->constrained('counterparty_credit_balances')->restrictOnDelete();
            $table->foreignId('counterparty_id')->constrained('counterparties')->restrictOnDelete();
            $table->foreignId('payment_receipt_id')->nullable()->constrained('payment_receipts')->restrictOnDelete();
            $table->foreignId('bank_transaction_id')->nullable()->constrained('bank_transactions')->restrictOnDelete();
            $table->foreignId('receivable_id')->nullable()->constrained('receivables')->restrictOnDelete();
            $table->foreignId('receivable_allocation_id')->nullable()->constrained('receivable_allocations')->restrictOnDelete();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->date('entry_date');
            $table->string('event_type', 40); // OVERPAYMENT_CREATED, UNAPPLIED_CREDIT_CREATED, CREDIT_APPLIED, CREDIT_APPLICATION_REVERSED, CREDIT_REVERSED
            $table->decimal('credit_amount', 18, 2)->default(0.00);
            $table->decimal('debit_amount', 18, 2)->default(0.00);
            $table->decimal('running_balance', 18, 2);
            $table->string('currency', 3)->default('IDR');
            $table->string('idempotency_key', 100)->nullable();
            $table->text('notes')->nullable();
            $table->jsonb('metadata')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'counterparty_id', 'entry_date'], 'idx_cble_org_cp_date');
            $table->index(['organization_id', 'credit_balance_id', 'id'], 'idx_cble_org_cb_id');
            $table->index(['organization_id', 'journal_entry_id'], 'idx_cble_org_je');
        });

        if (DB::getDriverName() === 'pgsql') {
            // Constraints for counterparty_credit_balances
            DB::statement('ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_original_positive CHECK (original_amount > 0.00)');
            DB::statement('ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_applied_non_negative CHECK (applied_amount >= 0.00)');
            DB::statement('ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_reversed_non_negative CHECK (reversed_amount >= 0.00)');
            DB::statement('ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_available_non_negative CHECK (available_amount >= 0.00)');
            DB::statement('ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_refundable_non_negative CHECK (refundable_amount >= 0.00)');
            DB::statement('ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_refundable_le_available CHECK (refundable_amount <= available_amount)');
            DB::statement('ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_balance_formula CHECK (original_amount = available_amount + applied_amount + reversed_amount)');
            DB::statement("ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_status CHECK (status IN ('available', 'partially_applied', 'fully_applied', 'reversed'))");
            DB::statement("ALTER TABLE counterparty_credit_balances ADD CONSTRAINT chk_ccb_credit_type CHECK (credit_type IN ('overpayment_credit', 'unapplied_credit'))");
            DB::statement('CREATE UNIQUE INDEX uk_ccb_org_source_alloc ON counterparty_credit_balances (organization_id, source_allocation_id) WHERE source_allocation_id IS NOT NULL');

            // Constraints for credit_balance_ledger_entries (append-only)
            DB::statement('ALTER TABLE credit_balance_ledger_entries ADD CONSTRAINT chk_cble_credit_non_negative CHECK (credit_amount >= 0.00)');
            DB::statement('ALTER TABLE credit_balance_ledger_entries ADD CONSTRAINT chk_cble_debit_non_negative CHECK (debit_amount >= 0.00)');
            DB::statement('ALTER TABLE credit_balance_ledger_entries ADD CONSTRAINT chk_cble_exactly_one_side CHECK ((credit_amount > 0.00 AND debit_amount = 0.00) OR (debit_amount > 0.00 AND credit_amount = 0.00))');
            DB::statement('ALTER TABLE credit_balance_ledger_entries ADD CONSTRAINT chk_cble_running_balance_non_negative CHECK (running_balance >= 0.00)');
            DB::statement("ALTER TABLE credit_balance_ledger_entries ADD CONSTRAINT chk_cble_event_type CHECK (event_type IN ('OVERPAYMENT_CREATED', 'UNAPPLIED_CREDIT_CREATED', 'CREDIT_APPLIED', 'CREDIT_APPLICATION_REVERSED', 'CREDIT_REVERSED'))");
            DB::statement('CREATE UNIQUE INDEX uk_cble_org_idempotency ON credit_balance_ledger_entries (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS uk_cble_org_idempotency');
            DB::statement('ALTER TABLE credit_balance_ledger_entries DROP CONSTRAINT IF EXISTS chk_cble_credit_non_negative');
            DB::statement('ALTER TABLE credit_balance_ledger_entries DROP CONSTRAINT IF EXISTS chk_cble_debit_non_negative');
            DB::statement('ALTER TABLE credit_balance_ledger_entries DROP CONSTRAINT IF EXISTS chk_cble_exactly_one_side');
            DB::statement('ALTER TABLE credit_balance_ledger_entries DROP CONSTRAINT IF EXISTS chk_cble_running_balance_non_negative');
            DB::statement('ALTER TABLE credit_balance_ledger_entries DROP CONSTRAINT IF EXISTS chk_cble_event_type');

            DB::statement('DROP INDEX IF EXISTS uk_ccb_org_source_alloc');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_original_positive');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_applied_non_negative');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_reversed_non_negative');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_available_non_negative');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_refundable_non_negative');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_refundable_le_available');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_balance_formula');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_status');
            DB::statement('ALTER TABLE counterparty_credit_balances DROP CONSTRAINT IF EXISTS chk_ccb_credit_type');
        }

        Schema::dropIfExists('credit_balance_ledger_entries');
        Schema::dropIfExists('counterparty_credit_balances');
    }
};
