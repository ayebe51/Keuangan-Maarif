<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tariff_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('billing_type_id')->constrained('billing_types')->cascadeOnDelete();
            $table->string('school_level', 20)->default('ALL');
            $table->decimal('amount', 18, 2);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->string('status', 30)->default('draft');
            $table->string('sk_reference', 100)->nullable();
            $table->text('description')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'billing_type_id', 'school_level', 'version'], 'uk_tariff_org_bt_sl_version');
            $table->index(['organization_id', 'billing_type_id', 'school_level', 'status', 'effective_from'], 'idx_tariff_lookup');
            $table->index(['organization_id', 'status', 'effective_from', 'effective_to'], 'idx_tariff_date_range');
            $table->index(['organization_id', 'billing_type_id', 'status'], 'idx_tariff_org_bt_status');
        });

        // PostgreSQL specific check constraints
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_amount_positive CHECK (amount >= 0.00)');
            DB::statement('ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_effective_range CHECK (effective_to IS NULL OR effective_to >= effective_from)');
            DB::statement('ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_maker_checker CHECK (created_by IS NULL OR approved_by IS NULL OR created_by != approved_by)');
            DB::statement("ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_school_level CHECK (school_level IN ('ALL', 'RA', 'MI', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'))");
            DB::statement("ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_status CHECK (status IN ('draft', 'pending_approval', 'approved', 'active', 'expired', 'cancelled'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_amount_positive');
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_effective_range');
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_maker_checker');
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_school_level');
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_status');
        }

        Schema::dropIfExists('tariff_versions');
    }
};
