<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tariff_versions', function (Blueprint $table): void {
            $table->foreignId('catalog_product_id')
                ->nullable()
                ->after('billing_type_id')
                ->constrained('catalog_products')
                ->cascadeOnDelete();
            $table->string('unit_measure', 30)->default('per_siswa')->after('catalog_product_id');
            $table->string('grade_band', 20)->default('ALL')->after('affiliation_status');
            $table->foreignId('counterparty_id')
                ->nullable()
                ->after('grade_band')
                ->constrained('counterparties')
                ->cascadeOnDelete();
            $table->foreignId('program_id')
                ->nullable()
                ->after('counterparty_id')
                ->constrained('programs')
                ->nullOnDelete();
            $table->string('scope_signature', 160)->nullable()->after('program_id');
        });

        // Deterministic backfill of scope_signature for existing tariff_versions rows across SQLite and PostgreSQL.
        $existing = DB::table('tariff_versions')
            ->select([
                'id',
                'billing_type_id',
                'catalog_product_id',
                'unit_measure',
                'school_level',
                'affiliation_status',
                'grade_band',
                'counterparty_id',
            ])
            ->get();

        foreach ($existing as $row) {
            $signature = sprintf(
                'bt:%d|cp:%d|um:%s|sl:%s|aff:%s|gb:%s|ov:%d',
                (int) $row->billing_type_id,
                (int) ($row->catalog_product_id ?? 0),
                $row->unit_measure ?: 'per_siswa',
                $row->school_level ?: 'ALL',
                $row->affiliation_status ?: 'ALL',
                $row->grade_band ?: 'ALL',
                (int) ($row->counterparty_id ?? 0)
            );

            DB::table('tariff_versions')
                ->where('id', $row->id)
                ->update(['scope_signature' => $signature]);
        }

        Schema::table('tariff_versions', function (Blueprint $table): void {
            $table->string('scope_signature', 160)->default('')->nullable(false)->change();
            $table->dropUnique('uk_tariff_org_bt_sl_aff_version');
            $table->unique(['organization_id', 'scope_signature', 'version'], 'uk_tariff_org_scope_version');
            $table->index(['organization_id', 'catalog_product_id', 'status', 'effective_from'], 'idx_tariff_product_lookup');
        });

        Schema::create('tariff_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('tariff_version_id')->constrained('tariff_versions')->cascadeOnDelete();
            $table->string('component_code', 50);
            $table->string('component_name', 150);
            $table->string('recipient_label', 120)->nullable();
            $table->string('layer_visibility', 30)->default('public_layer1');
            $table->decimal('amount', 18, 2);
            $table->unsignedInteger('sort_order')->default(1);
            $table->timestamps();

            $table->unique(['tariff_version_id', 'component_code'], 'uk_tc_tariff_code');
            $table->index(['organization_id', 'tariff_version_id', 'sort_order'], 'idx_tc_org_tariff_sort');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                CREATE OR REPLACE FUNCTION fn_tariff_versions_sync_scope_signature()
                RETURNS TRIGGER AS $$
                BEGIN
                    NEW.scope_signature := format(
                        'bt:%s|cp:%s|um:%s|sl:%s|aff:%s|gb:%s|ov:%s',
                        NEW.billing_type_id,
                        COALESCE(NEW.catalog_product_id, 0),
                        COALESCE(NULLIF(NEW.unit_measure, ''), 'per_siswa'),
                        COALESCE(NULLIF(NEW.school_level, ''), 'ALL'),
                        COALESCE(NULLIF(NEW.affiliation_status, ''), 'ALL'),
                        COALESCE(NULLIF(NEW.grade_band, ''), 'ALL'),
                        COALESCE(NEW.counterparty_id, 0)
                    );
                    RETURN NEW;
                END;
                $$ LANGUAGE plpgsql;
            SQL);
            DB::statement('DROP TRIGGER IF EXISTS trg_tariff_versions_sync_scope_signature ON tariff_versions');
            DB::statement('CREATE TRIGGER trg_tariff_versions_sync_scope_signature BEFORE INSERT OR UPDATE ON tariff_versions FOR EACH ROW EXECUTE FUNCTION fn_tariff_versions_sync_scope_signature()');
            DB::statement("ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_unit_measure CHECK (unit_measure IN ('per_siswa', 'per_eksemplar', 'per_dokumen', 'flat_per_madrasah'))");
            DB::statement("ALTER TABLE tariff_versions ADD CONSTRAINT chk_tariff_grade_band CHECK (grade_band IN ('ALL', 'I_III', 'IV_VI', 'IV_V', 'VI', 'IV', 'V', 'VII', 'VIII', 'IX', 'X', 'XI', 'XII'))");
            DB::statement('ALTER TABLE tariff_components ADD CONSTRAINT chk_tc_amount_non_negative CHECK (amount >= 0.00)');
            DB::statement("ALTER TABLE tariff_components ADD CONSTRAINT chk_tc_layer_visibility CHECK (layer_visibility IN ('public_layer1', 'internal_layer2'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS trg_tariff_versions_sync_scope_signature ON tariff_versions');
            DB::statement('DROP FUNCTION IF EXISTS fn_tariff_versions_sync_scope_signature()');
            DB::statement('ALTER TABLE tariff_components DROP CONSTRAINT IF EXISTS chk_tc_layer_visibility');
            DB::statement('ALTER TABLE tariff_components DROP CONSTRAINT IF EXISTS chk_tc_amount_non_negative');
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_grade_band');
            DB::statement('ALTER TABLE tariff_versions DROP CONSTRAINT IF EXISTS chk_tariff_unit_measure');
        }

        Schema::dropIfExists('tariff_components');

        Schema::table('tariff_versions', function (Blueprint $table): void {
            $table->dropIndex('idx_tariff_product_lookup');
            $table->dropUnique('uk_tariff_org_scope_version');
            $table->unique(
                ['organization_id', 'billing_type_id', 'school_level', 'affiliation_status', 'version'],
                'uk_tariff_org_bt_sl_aff_version'
            );
            $table->dropColumn('scope_signature');
            $table->dropConstrainedForeignId('program_id');
            $table->dropConstrainedForeignId('counterparty_id');
            $table->dropColumn(['grade_band', 'unit_measure']);
            $table->dropConstrainedForeignId('catalog_product_id');
        });
    }
};
