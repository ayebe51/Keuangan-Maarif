<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tariff_versions', function (Blueprint $table) {
            $table->string('affiliation_status', 20)->default('ALL')->after('school_level');
        });

        Schema::table('tariff_versions', function (Blueprint $table) {
            $table->dropUnique('uk_tariff_org_bt_sl_version');
            $table->unique(
                ['organization_id', 'billing_type_id', 'school_level', 'affiliation_status', 'version'],
                'uk_tariff_org_bt_sl_aff_version'
            );
            $table->index(
                ['organization_id', 'billing_type_id', 'school_level', 'affiliation_status', 'status', 'effective_from'],
                'idx_tariff_lookup_aff'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_school_level');
            DB::statement("ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_school_level CHECK (school_level IN ('ALL', 'RA', 'MI', 'SD', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'))");
            DB::statement("ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_affiliation_status CHECK (affiliation_status IN ('ALL', 'murni', 'afiliasi'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_affiliation_status');
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_school_level');
            DB::statement("ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_school_level CHECK (school_level IN ('ALL', 'RA', 'MI', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'))");
        }

        Schema::table('tariff_versions', function (Blueprint $table) {
            $table->dropIndex('idx_tariff_lookup_aff');
            $table->dropUnique('uk_tariff_org_bt_sl_aff_version');
            $table->unique(['organization_id', 'billing_type_id', 'school_level', 'version'], 'uk_tariff_org_bt_sl_version');
            $table->dropColumn('affiliation_status');
        });
    }
};
