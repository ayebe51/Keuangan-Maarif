<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receivables', function (Blueprint $table) {
            $table->decimal('waived_amount', 18, 2)->default(0.00)->after('paid_amount');
        });

        Schema::create('receivable_waivers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('receivable_id')->constrained('receivables')->restrictOnDelete();
            $table->string('waiver_number', 50);
            $table->date('waiver_date');
            $table->decimal('waiver_amount', 18, 2);
            $table->text('waiver_reason');
            $table->string('legal_basis_document', 150)->nullable();
            $table->foreignId('expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('status', 20)->default('pending');
            $table->foreignId('proposed_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'waiver_number'], 'uk_rw_org_number');
            $table->index(['organization_id', 'receivable_id'], 'idx_rw_org_receivable');
            $table->index(['organization_id', 'status'], 'idx_rw_org_status');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE receivable_waivers ADD CONSTRAINT chk_rw_amount_positive CHECK (waiver_amount > 0.00)');
            DB::statement("ALTER TABLE receivable_waivers ADD CONSTRAINT chk_rw_status CHECK (status IN ('pending', 'approved', 'rejected'))");
            DB::statement('ALTER TABLE receivable_waivers ADD CONSTRAINT chk_rw_maker_checker CHECK (approved_by IS NULL OR proposed_by != approved_by)');

            DB::statement('ALTER TABLE receivables ADD CONSTRAINT chk_receivables_waived_non_negative CHECK (waived_amount >= 0.00)');
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS chk_receivables_balance_formula');
            DB::statement("ALTER TABLE receivables ADD CONSTRAINT chk_receivables_balance_formula CHECK (status IN ('draft', 'cancelled', 'reversed') OR original_amount = outstanding_amount + paid_amount + waived_amount)");

            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application'))");

            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS chk_receivables_balance_formula');
            DB::statement("ALTER TABLE receivables ADD CONSTRAINT chk_receivables_balance_formula CHECK (status IN ('draft', 'cancelled') OR original_amount = outstanding_amount + paid_amount)");
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS chk_receivables_waived_non_negative');

            DB::statement('ALTER TABLE receivable_waivers DROP CONSTRAINT IF EXISTS chk_rw_maker_checker');
            DB::statement('ALTER TABLE receivable_waivers DROP CONSTRAINT IF EXISTS chk_rw_status');
            DB::statement('ALTER TABLE receivable_waivers DROP CONSTRAINT IF EXISTS chk_rw_amount_positive');
        }

        Schema::dropIfExists('receivable_waivers');

        Schema::table('receivables', function (Blueprint $table) {
            $table->dropColumn('waived_amount');
        });
    }
};
