<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receivable_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('receivable_id')->constrained('receivables')->cascadeOnDelete();
            $table->foreignId('counterparty_id')->constrained('counterparties');
            $table->date('entry_date');
            $table->string('entry_type', 30); // INVOICE_ISSUED, PAYMENT_ALLOCATED, ADJUSTMENT, WAIVER, CANCELLATION, REVERSAL
            $table->decimal('debit_amount', 18, 2)->default(0.00);
            $table->decimal('credit_amount', 18, 2)->default(0.00);
            $table->decimal('running_balance', 18, 2);
            $table->string('reference_type', 50); // receivables, receivable_allocations, receivable_waivers
            $table->unsignedBigInteger('reference_id');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['organization_id', 'counterparty_id', 'entry_date'], 'idx_rle_org_cp_date');
            $table->index(['organization_id', 'receivable_id'], 'idx_rle_org_rcv');
            $table->index(['organization_id', 'journal_entry_id'], 'idx_rle_org_je');
            $table->index(['reference_type', 'reference_id'], 'idx_rle_ref');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE receivable_ledger_entries ADD CONSTRAINT chk_rle_debit_non_negative CHECK (debit_amount >= 0.00)');
            DB::statement('ALTER TABLE receivable_ledger_entries ADD CONSTRAINT chk_rle_credit_non_negative CHECK (credit_amount >= 0.00)');
            DB::statement('ALTER TABLE receivable_ledger_entries ADD CONSTRAINT chk_rle_exactly_one_side CHECK ((debit_amount > 0.00 AND credit_amount = 0.00) OR (debit_amount = 0.00 AND credit_amount > 0.00))');
            DB::statement('ALTER TABLE receivable_ledger_entries ADD CONSTRAINT chk_rle_running_balance_non_negative CHECK (running_balance >= 0.00)');
            DB::statement("ALTER TABLE receivable_ledger_entries ADD CONSTRAINT chk_rle_entry_type CHECK (entry_type IN ('INVOICE_ISSUED', 'PAYMENT_ALLOCATED', 'ADJUSTMENT', 'WAIVER', 'CANCELLATION', 'REVERSAL'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE receivable_ledger_entries DROP CONSTRAINT IF EXISTS chk_rle_debit_non_negative');
            DB::statement('ALTER TABLE receivable_ledger_entries DROP CONSTRAINT IF EXISTS chk_rle_credit_non_negative');
            DB::statement('ALTER TABLE receivable_ledger_entries DROP CONSTRAINT IF EXISTS chk_rle_exactly_one_side');
            DB::statement('ALTER TABLE receivable_ledger_entries DROP CONSTRAINT IF EXISTS chk_rle_running_balance_non_negative');
            DB::statement('ALTER TABLE receivable_ledger_entries DROP CONSTRAINT IF EXISTS chk_rle_entry_type');
        }

        Schema::dropIfExists('receivable_ledger_entries');
    }
};
