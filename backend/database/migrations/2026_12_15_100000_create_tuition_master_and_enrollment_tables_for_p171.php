<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('counterparty_id')->constrained('counterparties')->cascadeOnDelete();
            $table->string('school_level', 20);
            $table->string('affiliation_status', 20)->default('murni');
            $table->string('district_name', 100)->nullable();
            $table->string('region_group', 50)->nullable();
            $table->string('headmaster_name', 150)->nullable();
            $table->string('headmaster_phone', 30)->nullable();
            $table->string('briva_customer_id', 50)->nullable();
            $table->string('briva_group_id', 20)->nullable();
            $table->string('briva_group_name', 50)->nullable();
            $table->string('briva_number', 30)->nullable();
            $table->string('briva_registration_no', 30)->nullable();
            $table->string('briva_email_status', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'counterparty_id'], 'uk_school_profiles_org_cp');
            $table->index(['organization_id', 'school_level', 'affiliation_status'], 'idx_sp_org_level_aff');
            $table->index(['organization_id', 'district_name'], 'idx_sp_org_district');
            $table->index(['organization_id', 'briva_number'], 'idx_sp_org_briva_no');
            $table->index(['organization_id', 'briva_customer_id'], 'idx_sp_org_briva_cust');
        });

        DB::statement('CREATE UNIQUE INDEX uk_sp_org_briva_cust_active ON school_profiles (organization_id, briva_customer_id) WHERE briva_customer_id IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX uk_sp_org_briva_no_active ON school_profiles (organization_id, briva_number) WHERE briva_number IS NOT NULL');

        Schema::create('academic_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('name', 100);
            $table->date('start_date');
            $table->date('end_date');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_academic_years_org_code');
            $table->index(['organization_id', 'is_active'], 'idx_academic_years_org_active');
        });

        Schema::create('school_student_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('counterparty_id')->constrained('counterparties')->cascadeOnDelete();
            $table->foreignId('academic_year_id')->constrained('academic_years')->cascadeOnDelete();
            $table->smallInteger('semester');
            $table->json('grade_counts');
            $table->integer('total_students')->default(0);
            $table->string('status', 30)->default('draft');
            $table->string('source_reference', 150)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'counterparty_id', 'academic_year_id', 'semester'], 'uk_enrollments_org_cp_ay_sem');
            $table->index(['organization_id', 'academic_year_id', 'semester', 'status'], 'idx_enrollments_lookup');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE school_profiles ADD CONSTRAINT chk_school_profiles_level CHECK (school_level IN ('RA', 'MI', 'SD', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'))");
            DB::statement("ALTER TABLE school_profiles ADD CONSTRAINT chk_school_profiles_affiliation CHECK (affiliation_status IN ('murni', 'afiliasi'))");

            DB::statement('ALTER TABLE academic_years ADD CONSTRAINT chk_academic_years_date_range CHECK (end_date > start_date)');

            DB::statement('ALTER TABLE school_student_enrollments ADD CONSTRAINT chk_enrollments_semester CHECK (semester IN (1, 2))');
            DB::statement('ALTER TABLE school_student_enrollments ADD CONSTRAINT chk_enrollments_total_non_neg CHECK (total_students >= 0)');
            DB::statement("ALTER TABLE school_student_enrollments ADD CONSTRAINT chk_enrollments_status CHECK (status IN ('draft', 'pending_approval', 'approved', 'locked'))");
            DB::statement('ALTER TABLE school_student_enrollments ADD CONSTRAINT chk_enrollments_maker_checker CHECK (created_by IS NULL OR approved_by IS NULL OR created_by <> approved_by)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE school_student_enrollments DROP CONSTRAINT IF EXISTS chk_enrollments_maker_checker');
            DB::statement('ALTER TABLE school_student_enrollments DROP CONSTRAINT IF EXISTS chk_enrollments_status');
            DB::statement('ALTER TABLE school_student_enrollments DROP CONSTRAINT IF EXISTS chk_enrollments_total_non_neg');
            DB::statement('ALTER TABLE school_student_enrollments DROP CONSTRAINT IF EXISTS chk_enrollments_semester');

            DB::statement('ALTER TABLE academic_years DROP CONSTRAINT IF EXISTS chk_academic_years_date_range');

            DB::statement('ALTER TABLE school_profiles DROP CONSTRAINT IF EXISTS chk_school_profiles_affiliation');
            DB::statement('ALTER TABLE school_profiles DROP CONSTRAINT IF EXISTS chk_school_profiles_level');
        }

        Schema::dropIfExists('school_student_enrollments');
        Schema::dropIfExists('academic_years');
        DB::statement('DROP INDEX IF EXISTS uk_sp_org_briva_no_active');
        DB::statement('DROP INDEX IF EXISTS uk_sp_org_briva_cust_active');
        Schema::dropIfExists('school_profiles');
    }
};
