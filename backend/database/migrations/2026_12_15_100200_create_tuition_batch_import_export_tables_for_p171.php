<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tuition_billing_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('batch_number', 60);
            $table->foreignId('academic_year_id')->constrained('academic_years')->restrictOnDelete();
            $table->smallInteger('semester');
            $table->string('billing_period', 20);
            $table->string('school_level_filter', 20)->default('ALL');
            $table->date('issue_date');
            $table->date('due_date');
            $table->foreignId('fiscal_period_id')->constrained('fiscal_periods')->restrictOnDelete();
            $table->integer('total_schools')->default(0);
            $table->integer('total_students')->default(0);
            $table->decimal('total_amount', 18, 2)->default(0.00);
            $table->string('status', 30)->default('draft');
            $table->text('cancellation_reason')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'batch_number'], 'uk_tbb_org_batch_number');
            $table->index(['organization_id', 'billing_period', 'status'], 'idx_tbb_org_period_status');
            $table->index(['organization_id', 'academic_year_id', 'semester'], 'idx_tbb_org_ay_sem');
        });

        Schema::create('tuition_billing_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained('tuition_billing_batches')->cascadeOnDelete();
            $table->foreignId('counterparty_id')->constrained('counterparties')->restrictOnDelete();
            $table->foreignId('enrollment_id')->constrained('school_student_enrollments')->restrictOnDelete();
            $table->foreignId('tariff_version_id')->nullable()->constrained('tariff_versions')->restrictOnDelete();
            $table->foreignId('receivable_id')->nullable()->constrained('receivables')->nullOnDelete();
            $table->integer('student_count')->default(0);
            $table->decimal('unit_tariff', 18, 2)->default(0.00);
            $table->decimal('computed_amount', 18, 2)->default(0.00);
            $table->string('status', 30)->default('pending');
            $table->string('skip_reason', 50)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'batch_id', 'counterparty_id'], 'uk_tbbi_org_batch_cp');
            $table->index(['organization_id', 'receivable_id'], 'idx_tbbi_org_receivable');
        });

        Schema::create('tuition_import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('import_type', 40);
            $table->string('filename', 255);
            $table->string('file_hash_sha256', 64);
            $table->foreignId('academic_year_id')->nullable()->constrained('academic_years')->nullOnDelete();
            $table->smallInteger('semester')->nullable();
            $table->integer('total_rows')->default(0);
            $table->integer('valid_rows')->default(0);
            $table->integer('warning_rows')->default(0);
            $table->integer('error_rows')->default(0);
            $table->string('status', 30)->default('preview');
            $table->json('summary')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('committed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('committed_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'import_type', 'status'], 'idx_tib_org_type_status');
            $table->index(['organization_id', 'file_hash_sha256'], 'idx_tib_org_hash');
        });

        Schema::create('tuition_import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained('tuition_import_batches')->cascadeOnDelete();
            $table->integer('row_number');
            $table->json('raw_payload');
            $table->json('normalized_payload');
            $table->foreignId('matched_counterparty_id')->nullable()->constrained('counterparties')->nullOnDelete();
            $table->string('validation_status', 20);
            $table->json('validation_messages')->nullable();
            $table->string('action', 20);
            $table->timestamps();

            $table->index(['organization_id', 'import_batch_id', 'validation_status'], 'idx_tir_batch_status');
        });

        Schema::create('briva_export_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('export_type', 30);
            $table->foreignId('batch_id')->nullable()->constrained('tuition_billing_batches')->nullOnDelete();
            $table->string('billing_period', 20)->nullable();
            $table->string('briva_billtype_id', 50)->nullable();
            $table->string('briva_billtype_label', 150)->nullable();
            $table->date('due_date')->nullable();
            $table->integer('row_count')->default(0);
            $table->decimal('total_amount', 18, 2)->default(0.00);
            $table->string('file_format', 10)->default('xls');
            $table->string('file_checksum_sha256', 64);
            $table->foreignId('exported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('exported_at');
            $table->timestamps();

            $table->index(['organization_id', 'export_type', 'billing_period'], 'idx_beb_org_type_period');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tuition_billing_batches ADD CONSTRAINT chk_tbb_semester CHECK (semester IN (1, 2))');
            DB::statement('ALTER TABLE tuition_billing_batches ADD CONSTRAINT chk_tbb_date_range CHECK (due_date >= issue_date)');
            DB::statement('ALTER TABLE tuition_billing_batches ADD CONSTRAINT chk_tbb_counts_non_neg CHECK (total_schools >= 0 AND total_students >= 0 AND total_amount >= 0.00)');
            DB::statement("ALTER TABLE tuition_billing_batches ADD CONSTRAINT chk_tbb_status CHECK (status IN ('draft', 'pending_approval', 'issued', 'cancelled'))");
            DB::statement("ALTER TABLE tuition_billing_batches ADD CONSTRAINT chk_tbb_school_level CHECK (school_level_filter IN ('ALL', 'RA', 'MI', 'SD', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'))");
            DB::statement('ALTER TABLE tuition_billing_batches ADD CONSTRAINT chk_tbb_maker_checker CHECK (created_by IS NULL OR approved_by IS NULL OR created_by <> approved_by)');

            DB::statement('ALTER TABLE tuition_billing_batch_items ADD CONSTRAINT chk_tbbi_student_non_neg CHECK (student_count >= 0)');
            DB::statement('ALTER TABLE tuition_billing_batch_items ADD CONSTRAINT chk_tbbi_tariff_non_neg CHECK (unit_tariff >= 0.00)');
            DB::statement('ALTER TABLE tuition_billing_batch_items ADD CONSTRAINT chk_tbbi_amount_formula CHECK (computed_amount = student_count * unit_tariff)');
            DB::statement("ALTER TABLE tuition_billing_batch_items ADD CONSTRAINT chk_tbbi_status CHECK (status IN ('pending', 'drafted', 'issued', 'skipped'))");

            DB::statement("ALTER TABLE tuition_import_batches ADD CONSTRAINT chk_tib_type CHECK (import_type IN ('briva_customers', 'school_enrollments'))");
            DB::statement("ALTER TABLE tuition_import_batches ADD CONSTRAINT chk_tib_status CHECK (status IN ('preview', 'committed', 'failed', 'cancelled'))");
            DB::statement('ALTER TABLE tuition_import_batches ADD CONSTRAINT chk_tib_semester CHECK (semester IS NULL OR semester IN (1, 2))');

            DB::statement("ALTER TABLE tuition_import_rows ADD CONSTRAINT chk_tir_val_status CHECK (validation_status IN ('valid', 'warning', 'error'))");
            DB::statement("ALTER TABLE tuition_import_rows ADD CONSTRAINT chk_tir_action CHECK (action IN ('create', 'update', 'skip', 'reject'))");

            DB::statement("ALTER TABLE briva_export_batches ADD CONSTRAINT chk_beb_type CHECK (export_type IN ('invoice_upload', 'customer_upload'))");
            DB::statement("ALTER TABLE briva_export_batches ADD CONSTRAINT chk_beb_format CHECK (file_format IN ('xls', 'xlsx', 'csv'))");
            DB::statement('ALTER TABLE briva_export_batches ADD CONSTRAINT chk_beb_counts CHECK (row_count >= 0 AND total_amount >= 0.00)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE briva_export_batches DROP CONSTRAINT IF EXISTS chk_beb_counts');
            DB::statement('ALTER TABLE briva_export_batches DROP CONSTRAINT IF EXISTS chk_beb_format');
            DB::statement('ALTER TABLE briva_export_batches DROP CONSTRAINT IF EXISTS chk_beb_type');

            DB::statement('ALTER TABLE tuition_import_rows DROP CONSTRAINT IF EXISTS chk_tir_action');
            DB::statement('ALTER TABLE tuition_import_rows DROP CONSTRAINT IF EXISTS chk_tir_val_status');

            DB::statement('ALTER TABLE tuition_import_batches DROP CONSTRAINT IF EXISTS chk_tib_semester');
            DB::statement('ALTER TABLE tuition_import_batches DROP CONSTRAINT IF EXISTS chk_tib_status');
            DB::statement('ALTER TABLE tuition_import_batches DROP CONSTRAINT IF EXISTS chk_tib_type');

            DB::statement('ALTER TABLE tuition_billing_batch_items DROP CONSTRAINT IF EXISTS chk_tbbi_status');
            DB::statement('ALTER TABLE tuition_billing_batch_items DROP CONSTRAINT IF EXISTS chk_tbbi_amount_formula');
            DB::statement('ALTER TABLE tuition_billing_batch_items DROP CONSTRAINT IF EXISTS chk_tbbi_tariff_non_neg');
            DB::statement('ALTER TABLE tuition_billing_batch_items DROP CONSTRAINT IF EXISTS chk_tbbi_student_non_neg');

            DB::statement('ALTER TABLE tuition_billing_batches DROP CONSTRAINT IF EXISTS chk_tbb_maker_checker');
            DB::statement('ALTER TABLE tuition_billing_batches DROP CONSTRAINT IF EXISTS chk_tbb_school_level');
            DB::statement('ALTER TABLE tuition_billing_batches DROP CONSTRAINT IF EXISTS chk_tbb_status');
            DB::statement('ALTER TABLE tuition_billing_batches DROP CONSTRAINT IF EXISTS chk_tbb_counts_non_neg');
            DB::statement('ALTER TABLE tuition_billing_batches DROP CONSTRAINT IF EXISTS chk_tbb_date_range');
            DB::statement('ALTER TABLE tuition_billing_batches DROP CONSTRAINT IF EXISTS chk_tbb_semester');
        }

        Schema::dropIfExists('briva_export_batches');
        Schema::dropIfExists('tuition_import_rows');
        Schema::dropIfExists('tuition_import_batches');
        Schema::dropIfExists('tuition_billing_batch_items');
        Schema::dropIfExists('tuition_billing_batches');
    }
};
