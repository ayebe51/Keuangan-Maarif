<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->smallInteger('period_year');
            $table->smallInteger('period_month');
            $table->date('start_date');
            $table->date('end_date');
            $table->foreignId('fiscal_period_id')->nullable()->constrained('fiscal_periods')->nullOnDelete();
            $table->smallInteger('standard_working_days')->default(22);
            $table->string('status', 30)->default('open');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_att_periods_org_code');
            $table->unique(['organization_id', 'period_year', 'period_month'], 'uk_att_periods_org_ym');
            $table->index(['organization_id', 'status'], 'idx_att_periods_org_status');
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('attendance_period_id')->constrained('attendance_periods')->cascadeOnDelete();
            $table->foreignId('staff_profile_id')->constrained('staff_profiles')->restrictOnDelete();
            $table->date('attendance_date');
            $table->string('status', 30);
            $table->timestamp('check_in_at')->nullable();
            $table->timestamp('check_out_at')->nullable();
            $table->integer('late_minutes')->default(0);
            $table->decimal('overtime_hours', 6, 2)->default(0.00);
            $table->boolean('is_half_day')->default(false);
            $table->text('notes')->nullable();
            $table->string('evidence_path', 255)->nullable();
            $table->string('import_source', 30)->default('manual');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'attendance_period_id', 'staff_profile_id', 'attendance_date'], 'uk_att_records_unique_day');
            $table->index(['organization_id', 'attendance_period_id', 'staff_profile_id'], 'idx_att_records_period_staff');
            $table->index(['organization_id', 'attendance_date'], 'idx_att_records_org_date');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_periods ADD CONSTRAINT chk_att_periods_month CHECK (period_month BETWEEN 1 AND 12)');
            DB::statement('ALTER TABLE attendance_periods ADD CONSTRAINT chk_att_periods_dates CHECK (end_date >= start_date)');
            DB::statement('ALTER TABLE attendance_periods ADD CONSTRAINT chk_att_periods_work_days CHECK (standard_working_days BETWEEN 1 AND 31)');
            DB::statement("ALTER TABLE attendance_periods ADD CONSTRAINT chk_att_periods_status CHECK (status IN ('open', 'submitted', 'approved', 'locked'))");
            DB::statement('ALTER TABLE attendance_periods ADD CONSTRAINT chk_att_periods_maker_checker CHECK (approved_by IS NULL OR ((created_by IS NULL OR approved_by <> created_by) AND (submitted_by IS NULL OR approved_by <> submitted_by)))');

            DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT chk_att_records_status CHECK (status IN ('hadir', 'terlambat', 'izin', 'sakit', 'cuti', 'alpa', 'tugas_luar', 'libur'))");
            DB::statement('ALTER TABLE attendance_records ADD CONSTRAINT chk_att_records_late_min CHECK (late_minutes >= 0 AND late_minutes <= 1440)');
            DB::statement('ALTER TABLE attendance_records ADD CONSTRAINT chk_att_records_overtime CHECK (overtime_hours >= 0 AND overtime_hours <= 24)');
            DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT chk_att_records_source CHECK (import_source IN ('manual', 'import_csv', 'import_xlsx', 'machine_sync'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS chk_att_records_source');
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS chk_att_records_overtime');
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS chk_att_records_late_min');
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS chk_att_records_status');

            DB::statement('ALTER TABLE attendance_periods DROP CONSTRAINT IF EXISTS chk_att_periods_maker_checker');
            DB::statement('ALTER TABLE attendance_periods DROP CONSTRAINT IF EXISTS chk_att_periods_status');
            DB::statement('ALTER TABLE attendance_periods DROP CONSTRAINT IF EXISTS chk_att_periods_work_days');
            DB::statement('ALTER TABLE attendance_periods DROP CONSTRAINT IF EXISTS chk_att_periods_dates');
            DB::statement('ALTER TABLE attendance_periods DROP CONSTRAINT IF EXISTS chk_att_periods_month');
        }

        Schema::dropIfExists('attendance_records');
        Schema::dropIfExists('attendance_periods');
    }
};
