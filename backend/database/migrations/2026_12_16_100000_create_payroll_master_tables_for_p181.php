<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('counterparty_id')->constrained('counterparties')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('employee_code', 40);
            $table->string('nik', 30)->nullable();
            $table->string('full_name', 150);
            $table->string('position_title', 100);
            $table->string('unit_name', 100)->nullable();
            $table->string('employment_type', 30)->default('tetap');
            $table->date('join_date');
            $table->date('end_date')->nullable();
            $table->smallInteger('work_days_per_week')->default(5);
            $table->string('bank_name', 80)->nullable();
            $table->string('bank_account_number', 50)->nullable();
            $table->string('bank_account_holder', 150)->nullable();
            $table->string('npwp', 30)->nullable();
            $table->string('ptkp_status', 20)->default('TK/0');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'employee_code'], 'uk_staff_profiles_org_code');
            $table->unique(['organization_id', 'counterparty_id'], 'uk_staff_profiles_org_cp');
            $table->index(['organization_id', 'is_active'], 'idx_staff_profiles_org_active');
            $table->index(['organization_id', 'full_name'], 'idx_staff_profiles_org_name');
        });

        DB::statement('CREATE UNIQUE INDEX uk_staff_profiles_org_user ON staff_profiles (organization_id, user_id) WHERE user_id IS NOT NULL');

        Schema::create('honor_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 150);
            $table->string('component_type', 20);
            $table->string('deduction_category', 30)->nullable();
            $table->string('calculation_mode', 30);
            $table->decimal('default_amount', 18, 2)->default(0.00);
            $table->foreignId('expense_account_id')->constrained('accounts')->restrictOnDelete();
            $table->boolean('is_taxable')->default(false);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_honor_components_org_code');
            $table->index(['organization_id', 'component_type', 'is_active'], 'idx_honor_components_org_type');
        });

        Schema::create('honor_schemes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 40);
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('status', 30)->default('draft');
            $table->text('rejection_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_honor_schemes_org_code');
            $table->index(['organization_id', 'status'], 'idx_honor_schemes_org_status');
        });

        Schema::create('honor_scheme_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('honor_scheme_id')->constrained('honor_schemes')->cascadeOnDelete();
            $table->foreignId('honor_component_id')->constrained('honor_components')->restrictOnDelete();
            $table->decimal('amount', 18, 2)->default(0.00);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['honor_scheme_id', 'honor_component_id'], 'uk_honor_scheme_items_unique');
            $table->index(['organization_id', 'honor_scheme_id'], 'idx_honor_scheme_items_org_scheme');
        });

        Schema::create('staff_honor_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('staff_profile_id')->constrained('staff_profiles')->cascadeOnDelete();
            $table->foreignId('honor_scheme_id')->constrained('honor_schemes')->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->json('custom_overrides')->nullable();
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'staff_profile_id', 'status'], 'idx_staff_honor_assign_lookup');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE staff_profiles ADD CONSTRAINT chk_staff_profiles_emp_type CHECK (employment_type IN ('tetap', 'kontrak', 'honorer', 'magang'))");
            DB::statement('ALTER TABLE staff_profiles ADD CONSTRAINT chk_staff_profiles_work_days CHECK (work_days_per_week IN (5, 6))');
            DB::statement('ALTER TABLE staff_profiles ADD CONSTRAINT chk_staff_profiles_dates CHECK (end_date IS NULL OR end_date >= join_date)');

            DB::statement("ALTER TABLE honor_components ADD CONSTRAINT chk_honor_comp_type CHECK (component_type IN ('earning', 'deduction'))");
            DB::statement("ALTER TABLE honor_components ADD CONSTRAINT chk_honor_comp_deduct_cat CHECK (deduction_category IS NULL OR deduction_category IN ('attendance_penalty', 'tax_withholding', 'third_party_withholding', 'other_deduction'))");
            DB::statement("ALTER TABLE honor_components ADD CONSTRAINT chk_honor_comp_calc_mode CHECK (calculation_mode IN ('fixed_monthly', 'per_attendance_day', 'per_tugas_luar_day', 'per_overtime_hour', 'per_late_occurrence', 'per_late_minute', 'per_alpa_day', 'manual_adjustment'))");
            DB::statement('ALTER TABLE honor_components ADD CONSTRAINT chk_honor_comp_default_non_neg CHECK (default_amount >= 0)');

            DB::statement("ALTER TABLE honor_schemes ADD CONSTRAINT chk_honor_schemes_status CHECK (status IN ('draft', 'pending_approval', 'active', 'retired'))");
            DB::statement('ALTER TABLE honor_schemes ADD CONSTRAINT chk_honor_schemes_dates CHECK (effective_to IS NULL OR effective_to >= effective_from)');
            DB::statement('ALTER TABLE honor_schemes ADD CONSTRAINT chk_honor_schemes_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by)');

            DB::statement('ALTER TABLE honor_scheme_items ADD CONSTRAINT chk_honor_scheme_items_amount CHECK (amount >= 0)');

            DB::statement("ALTER TABLE staff_honor_assignments ADD CONSTRAINT chk_staff_assign_status CHECK (status IN ('draft', 'pending_approval', 'active', 'superseded'))");
            DB::statement('ALTER TABLE staff_honor_assignments ADD CONSTRAINT chk_staff_assign_dates CHECK (effective_to IS NULL OR effective_to >= effective_from)');
            DB::statement('ALTER TABLE staff_honor_assignments ADD CONSTRAINT chk_staff_assign_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE staff_honor_assignments DROP CONSTRAINT IF EXISTS chk_staff_assign_maker_checker');
            DB::statement('ALTER TABLE staff_honor_assignments DROP CONSTRAINT IF EXISTS chk_staff_assign_dates');
            DB::statement('ALTER TABLE staff_honor_assignments DROP CONSTRAINT IF EXISTS chk_staff_assign_status');

            DB::statement('ALTER TABLE honor_scheme_items DROP CONSTRAINT IF EXISTS chk_honor_scheme_items_amount');

            DB::statement('ALTER TABLE honor_schemes DROP CONSTRAINT IF EXISTS chk_honor_schemes_maker_checker');
            DB::statement('ALTER TABLE honor_schemes DROP CONSTRAINT IF EXISTS chk_honor_schemes_dates');
            DB::statement('ALTER TABLE honor_schemes DROP CONSTRAINT IF EXISTS chk_honor_schemes_status');

            DB::statement('ALTER TABLE honor_components DROP CONSTRAINT IF EXISTS chk_honor_comp_default_non_neg');
            DB::statement('ALTER TABLE honor_components DROP CONSTRAINT IF EXISTS chk_honor_comp_calc_mode');
            DB::statement('ALTER TABLE honor_components DROP CONSTRAINT IF EXISTS chk_honor_comp_deduct_cat');
            DB::statement('ALTER TABLE honor_components DROP CONSTRAINT IF EXISTS chk_honor_comp_type');

            DB::statement('ALTER TABLE staff_profiles DROP CONSTRAINT IF EXISTS chk_staff_profiles_dates');
            DB::statement('ALTER TABLE staff_profiles DROP CONSTRAINT IF EXISTS chk_staff_profiles_work_days');
            DB::statement('ALTER TABLE staff_profiles DROP CONSTRAINT IF EXISTS chk_staff_profiles_emp_type');
        }

        Schema::dropIfExists('staff_honor_assignments');
        Schema::dropIfExists('honor_scheme_items');
        Schema::dropIfExists('honor_schemes');
        Schema::dropIfExists('honor_components');
        DB::statement('DROP INDEX IF EXISTS uk_staff_profiles_org_user');
        Schema::dropIfExists('staff_profiles');
    }
};
