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
        Schema::create('catalog_products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('billing_type_id')->constrained('billing_types')->restrictOnDelete();
            $table->foreignId('default_program_id')->nullable()->constrained('programs')->nullOnDelete();
            $table->string('code', 50);
            $table->string('name', 150);
            $table->string('unit_measure', 30)->default('per_eksemplar');
            $table->string('school_level_scope', 20)->default('ALL');
            $table->string('product_group', 30)->default('group_1');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_catalog_products_org_code');
            $table->index(['organization_id', 'is_active'], 'idx_catalog_products_org_active');
            $table->index(['organization_id', 'billing_type_id'], 'idx_catalog_products_org_bt');
        });

        Schema::table('billing_types', function (Blueprint $table): void {
            $table->foreignId('default_program_id')
                ->nullable()
                ->after('receivable_account_id')
                ->constrained('programs')
                ->nullOnDelete();
        });

        Schema::table('receivables', function (Blueprint $table): void {
            $table->foreignId('program_id')
                ->nullable()
                ->after('bank_account_id')
                ->constrained('programs')
                ->nullOnDelete();

            $table->index(['organization_id', 'program_id'], 'idx_receivables_org_program');
        });

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->foreignId('catalog_product_id')
                ->nullable()
                ->after('tariff_version_id')
                ->constrained('catalog_products')
                ->nullOnDelete();
            $table->foreignId('program_id')
                ->nullable()
                ->after('catalog_product_id')
                ->constrained('programs')
                ->nullOnDelete();

            $table->index(['organization_id', 'program_id'], 'idx_invoice_items_org_program');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE catalog_products ADD CONSTRAINT chk_catalog_unit_measure CHECK (unit_measure IN ('per_siswa', 'per_eksemplar', 'per_dokumen', 'flat_per_madrasah'))");
            DB::statement("ALTER TABLE catalog_products ADD CONSTRAINT chk_catalog_school_level CHECK (school_level_scope IN ('ALL', 'RA', 'MI', 'SD', 'MTS', 'SMP', 'MA', 'SMA', 'SMK'))");
            DB::statement("ALTER TABLE catalog_products ADD CONSTRAINT chk_catalog_product_group CHECK (product_group IN ('group_1', 'group_2'))");
        }

        // Accounting Owner Decision (DEC-P22-006 Option A): Move SWL_ASAS target_account from control liability 2120 to revenue 4100.
        $swlRows = DB::table('billing_types')
            ->join('accounts as tgt', 'tgt.id', '=', 'billing_types.target_account_id')
            ->where('billing_types.code', 'SWL_ASAS')
            ->where('tgt.code', '2120')
            ->select(['billing_types.id as bt_id', 'billing_types.organization_id as org_id'])
            ->get();

        foreach ($swlRows as $row) {
            $acc4100Id = DB::table('accounts')
                ->where('organization_id', $row->org_id)
                ->where('code', '4100')
                ->value('id');

            if ($acc4100Id) {
                DB::table('billing_types')
                    ->where('id', $row->bt_id)
                    ->update(['target_account_id' => $acc4100Id, 'updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE catalog_products DROP CONSTRAINT IF EXISTS chk_catalog_product_group');
            DB::statement('ALTER TABLE catalog_products DROP CONSTRAINT IF EXISTS chk_catalog_school_level');
            DB::statement('ALTER TABLE catalog_products DROP CONSTRAINT IF EXISTS chk_catalog_unit_measure');
        }

        Schema::table('invoice_items', function (Blueprint $table): void {
            $table->dropIndex('idx_invoice_items_org_program');
            $table->dropConstrainedForeignId('program_id');
            $table->dropConstrainedForeignId('catalog_product_id');
        });

        Schema::table('receivables', function (Blueprint $table): void {
            $table->dropIndex('idx_receivables_org_program');
            $table->dropConstrainedForeignId('program_id');
        });

        Schema::table('billing_types', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('default_program_id');
        });

        Schema::dropIfExists('catalog_products');
    }
};
