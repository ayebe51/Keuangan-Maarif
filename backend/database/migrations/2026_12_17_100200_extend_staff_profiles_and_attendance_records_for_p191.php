<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_profiles', function (Blueprint $table) {
            $table->foreignId('default_shift_id')
                ->nullable()
                ->after('work_days_per_week')
                ->constrained('attendance_shifts')
                ->nullOnDelete();

            $table->foreignId('assigned_location_id')
                ->nullable()
                ->after('default_shift_id')
                ->constrained('attendance_locations')
                ->nullOnDelete();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS chk_att_records_source');
            DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT chk_att_records_source CHECK (import_source IN ('manual', 'import_csv', 'import_xlsx', 'machine_sync', 'barcode_pwa'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_records DROP CONSTRAINT IF EXISTS chk_att_records_source');
            DB::statement("ALTER TABLE attendance_records ADD CONSTRAINT chk_att_records_source CHECK (import_source IN ('manual', 'import_csv', 'import_xlsx', 'machine_sync'))");
        }

        Schema::table('staff_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_location_id');
            $table->dropConstrainedForeignId('default_shift_id');
        });
    }
};
