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
        Schema::table('academic_years', function (Blueprint $table): void {
            $table->boolean('is_closed')->default(false)->after('is_active');
            $table->timestamp('closed_at')->nullable()->after('is_closed');
            $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();

            $table->index(['organization_id', 'is_closed'], 'idx_academic_years_org_closed');
        });

        // Normalize any legacy multiple-active academic_years per organization before adding unique partial index.
        $orgIds = DB::table('academic_years')
            ->where('is_active', true)
            ->distinct()
            ->pluck('organization_id');

        foreach ($orgIds as $orgId) {
            $activeIds = DB::table('academic_years')
                ->where('organization_id', $orgId)
                ->where('is_active', true)
                ->orderByDesc('start_date')
                ->orderByDesc('id')
                ->pluck('id');

            if ($activeIds->count() > 1) {
                $keepId = $activeIds->first();
                DB::table('academic_years')
                    ->where('organization_id', $orgId)
                    ->where('is_active', true)
                    ->where('id', '!=', $keepId)
                    ->update(['is_active' => false]);
            }
        }

        // GAP-P221-04: Align phone column widths with controller max:50 validation (prevents PG SQLSTATE 22001 truncation).
        Schema::table('counterparties', function (Blueprint $table): void {
            $table->string('phone', 50)->nullable()->change();
        });

        Schema::table('school_profiles', function (Blueprint $table): void {
            $table->string('headmaster_phone', 50)->nullable()->change();
        });

        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX uk_academic_years_org_single_active ON academic_years (organization_id) WHERE is_active = true');
            DB::statement('ALTER TABLE academic_years ADD CONSTRAINT chk_academic_years_close_audit CHECK (is_closed = false OR closed_at IS NOT NULL)');
            DB::statement('ALTER TABLE academic_years ADD CONSTRAINT chk_academic_years_not_active_when_closed CHECK (NOT (is_active = true AND is_closed = true))');
        } elseif ($driver === 'sqlite') {
            DB::statement('CREATE UNIQUE INDEX uk_academic_years_org_single_active ON academic_years (organization_id) WHERE is_active = 1');
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE academic_years DROP CONSTRAINT IF EXISTS chk_academic_years_not_active_when_closed');
            DB::statement('ALTER TABLE academic_years DROP CONSTRAINT IF EXISTS chk_academic_years_close_audit');
            DB::statement('DROP INDEX IF EXISTS uk_academic_years_org_single_active');
        } elseif ($driver === 'sqlite') {
            DB::statement('DROP INDEX IF EXISTS uk_academic_years_org_single_active');
        }

        Schema::table('academic_years', function (Blueprint $table): void {
            $table->dropIndex('idx_academic_years_org_closed');
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['is_closed', 'closed_at']);
        });
    }
};
