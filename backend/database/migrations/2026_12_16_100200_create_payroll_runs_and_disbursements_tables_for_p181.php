<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('run_number', 50);
            $table->foreignId('attendance_period_id')->constrained('attendance_periods')->restrictOnDelete();
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->date('accrual_date');
            $table->string('description', 255);
            $table->integer('staff_count')->default(0);
            $table->decimal('total_gross_amount', 18, 2)->default(0.00);
            $table->decimal('total_penalty_amount', 18, 2)->default(0.00);
            $table->decimal('total_recognized_expense', 18, 2)->default(0.00);
            $table->decimal('total_withholding_amount', 18, 2)->default(0.00);
            $table->decimal('total_net_payable', 18, 2)->default(0.00);
            $table->decimal('total_disbursed_amount', 18, 2)->default(0.00);
            $table->string('status', 30)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'run_number'], 'uk_payroll_runs_org_number');
            $table->index(['organization_id', 'status', 'accrual_date'], 'idx_payroll_runs_org_status');
        });

        DB::statement("CREATE UNIQUE INDEX uk_payroll_runs_org_att_active ON payroll_runs (organization_id, attendance_period_id) WHERE status <> 'cancelled'");
        DB::statement('CREATE UNIQUE INDEX uk_payroll_runs_org_idemp ON payroll_runs (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        Schema::create('payroll_run_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
            $table->foreignId('staff_profile_id')->constrained('staff_profiles')->restrictOnDelete();
            $table->foreignId('staff_honor_assignment_id')->nullable()->constrained('staff_honor_assignments')->nullOnDelete();
            $table->string('slip_number', 50);
            $table->integer('days_hadir')->default(0);
            $table->integer('days_terlambat')->default(0);
            $table->integer('total_late_minutes')->default(0);
            $table->integer('days_izin')->default(0);
            $table->integer('days_sakit')->default(0);
            $table->integer('days_cuti')->default(0);
            $table->integer('days_alpa')->default(0);
            $table->integer('days_tugas_luar')->default(0);
            $table->decimal('total_overtime_hours', 8, 2)->default(0.00);
            $table->decimal('effective_attendance_days', 8, 2)->default(0.00);
            $table->decimal('gross_earning_amount', 18, 2)->default(0.00);
            $table->decimal('attendance_penalty_amount', 18, 2)->default(0.00);
            $table->decimal('recognized_expense_amount', 18, 2)->default(0.00);
            $table->decimal('withholding_amount', 18, 2)->default(0.00);
            $table->decimal('net_payable_amount', 18, 2)->default(0.00);
            $table->decimal('disbursed_amount', 18, 2)->default(0.00);
            $table->string('payment_status', 20)->default('unpaid');
            $table->timestamps();

            $table->unique(['payroll_run_id', 'staff_profile_id'], 'uk_payroll_run_items_run_staff');
            $table->unique(['organization_id', 'slip_number'], 'uk_payroll_run_items_org_slip');
            $table->index(['organization_id', 'payment_status'], 'idx_payroll_run_items_pay_status');
        });

        Schema::create('payroll_run_item_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('payroll_run_item_id')->constrained('payroll_run_items')->cascadeOnDelete();
            $table->foreignId('honor_component_id')->constrained('honor_components')->restrictOnDelete();
            $table->string('component_code', 40);
            $table->string('component_name', 150);
            $table->string('component_type', 20);
            $table->string('deduction_category', 30)->nullable();
            $table->string('calculation_mode', 30);
            $table->decimal('quantity', 10, 2)->default(0.00);
            $table->decimal('unit_rate', 18, 2)->default(0.00);
            $table->decimal('line_amount', 18, 2)->default(0.00);
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'payroll_run_item_id'], 'idx_payroll_item_lines_item');
        });

        Schema::create('payroll_disbursements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('disbursement_number', 50);
            $table->foreignId('payroll_run_id')->constrained('payroll_runs')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->date('disbursement_date');
            $table->string('payment_method', 30)->default('bank_transfer');
            $table->decimal('total_amount', 18, 2);
            $table->string('reference_no', 100)->nullable();
            $table->text('notes')->nullable();
            $table->string('status', 30)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('matched_business_transaction_id')->nullable()->constrained('business_transactions')->nullOnDelete();
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'disbursement_number'], 'uk_payroll_disb_org_number');
            $table->index(['organization_id', 'payroll_run_id', 'status'], 'idx_payroll_disb_org_run_status');
        });

        DB::statement('CREATE UNIQUE INDEX uk_payroll_disb_org_idemp ON payroll_disbursements (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX uk_payroll_disb_matched_bt ON payroll_disbursements (organization_id, matched_business_transaction_id) WHERE matched_business_transaction_id IS NOT NULL');

        Schema::create('payroll_disbursement_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('payroll_disbursement_id')->constrained('payroll_disbursements')->cascadeOnDelete();
            $table->foreignId('payroll_run_item_id')->constrained('payroll_run_items')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->timestamps();

            $table->unique(['payroll_disbursement_id', 'payroll_run_item_id'], 'uk_payroll_disb_items_unique');
            $table->index(['organization_id', 'payroll_run_item_id'], 'idx_payroll_disb_items_run_item');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE payroll_runs ADD CONSTRAINT chk_payroll_runs_status CHECK (status IN ('draft', 'pending_approval', 'approved', 'partially_disbursed', 'disbursed', 'cancelled'))");
            DB::statement('ALTER TABLE payroll_runs ADD CONSTRAINT chk_payroll_runs_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by)');
            DB::statement('ALTER TABLE payroll_runs ADD CONSTRAINT chk_payroll_runs_amounts_non_neg CHECK (total_gross_amount >= 0 AND total_penalty_amount >= 0 AND total_recognized_expense >= 0 AND total_withholding_amount >= 0 AND total_net_payable >= 0)');
            DB::statement('ALTER TABLE payroll_runs ADD CONSTRAINT chk_payroll_runs_disbursed_bounds CHECK (total_disbursed_amount >= 0 AND total_disbursed_amount <= total_net_payable)');

            DB::statement("ALTER TABLE payroll_run_items ADD CONSTRAINT chk_payroll_run_items_pay_status CHECK (payment_status IN ('unpaid', 'partial', 'paid'))");
            DB::statement('ALTER TABLE payroll_run_items ADD CONSTRAINT chk_payroll_run_items_amounts CHECK (gross_earning_amount >= 0 AND attendance_penalty_amount >= 0 AND recognized_expense_amount >= 0 AND withholding_amount >= 0 AND net_payable_amount >= 0 AND disbursed_amount >= 0 AND disbursed_amount <= net_payable_amount)');

            DB::statement("ALTER TABLE payroll_run_item_lines ADD CONSTRAINT chk_payroll_item_lines_type CHECK (component_type IN ('earning', 'deduction'))");
            DB::statement('ALTER TABLE payroll_run_item_lines ADD CONSTRAINT chk_payroll_item_lines_amounts CHECK (quantity >= 0 AND unit_rate >= 0 AND line_amount >= 0)');

            DB::statement("ALTER TABLE payroll_disbursements ADD CONSTRAINT chk_payroll_disb_method CHECK (payment_method IN ('bank_transfer', 'cash'))");
            DB::statement("ALTER TABLE payroll_disbursements ADD CONSTRAINT chk_payroll_disb_status CHECK (status IN ('draft', 'pending_approval', 'posted', 'cancelled'))");
            DB::statement('ALTER TABLE payroll_disbursements ADD CONSTRAINT chk_payroll_disb_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by)');
            DB::statement('ALTER TABLE payroll_disbursements ADD CONSTRAINT chk_payroll_disb_amount_pos CHECK (total_amount > 0)');

            DB::statement('ALTER TABLE payroll_disbursement_items ADD CONSTRAINT chk_payroll_disb_items_pos CHECK (amount > 0)');

            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver', 'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure', 'reconciliation_adjustment', 'payroll_run', 'payroll_disbursement'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable', 'receivable_allocation', 'payment_receipt', 'credit_balance', 'credit_application', 'receivable_waiver', 'fund_allocation', 'fund_realization', 'fund_return', 'fund_closure', 'reconciliation_adjustment'))");

            DB::statement('ALTER TABLE payroll_disbursement_items DROP CONSTRAINT IF EXISTS chk_payroll_disb_items_pos');
            DB::statement('ALTER TABLE payroll_disbursements DROP CONSTRAINT IF EXISTS chk_payroll_disb_amount_pos');
            DB::statement('ALTER TABLE payroll_disbursements DROP CONSTRAINT IF EXISTS chk_payroll_disb_maker_checker');
            DB::statement('ALTER TABLE payroll_disbursements DROP CONSTRAINT IF EXISTS chk_payroll_disb_status');
            DB::statement('ALTER TABLE payroll_disbursements DROP CONSTRAINT IF EXISTS chk_payroll_disb_method');

            DB::statement('ALTER TABLE payroll_run_item_lines DROP CONSTRAINT IF EXISTS chk_payroll_item_lines_amounts');
            DB::statement('ALTER TABLE payroll_run_item_lines DROP CONSTRAINT IF EXISTS chk_payroll_item_lines_type');

            DB::statement('ALTER TABLE payroll_run_items DROP CONSTRAINT IF EXISTS chk_payroll_run_items_amounts');
            DB::statement('ALTER TABLE payroll_run_items DROP CONSTRAINT IF EXISTS chk_payroll_run_items_pay_status');

            DB::statement('ALTER TABLE payroll_runs DROP CONSTRAINT IF EXISTS chk_payroll_runs_disbursed_bounds');
            DB::statement('ALTER TABLE payroll_runs DROP CONSTRAINT IF EXISTS chk_payroll_runs_amounts_non_neg');
            DB::statement('ALTER TABLE payroll_runs DROP CONSTRAINT IF EXISTS chk_payroll_runs_maker_checker');
            DB::statement('ALTER TABLE payroll_runs DROP CONSTRAINT IF EXISTS chk_payroll_runs_status');
        }

        Schema::dropIfExists('payroll_disbursement_items');
        DB::statement('DROP INDEX IF EXISTS uk_payroll_disb_matched_bt');
        DB::statement('DROP INDEX IF EXISTS uk_payroll_disb_org_idemp');
        Schema::dropIfExists('payroll_disbursements');
        Schema::dropIfExists('payroll_run_item_lines');
        Schema::dropIfExists('payroll_run_items');
        DB::statement('DROP INDEX IF EXISTS uk_payroll_runs_org_idemp');
        DB::statement('DROP INDEX IF EXISTS uk_payroll_runs_org_att_active');
        Schema::dropIfExists('payroll_runs');
    }
};
