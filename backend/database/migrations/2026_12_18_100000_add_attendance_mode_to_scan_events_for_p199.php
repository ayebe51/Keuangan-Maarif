<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_scan_events', function (Blueprint $table) {
            $table->string('attendance_mode', 20)->default('office')->after('attendance_device_id');
            $table->text('external_duty_reason')->nullable()->after('attendance_mode');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_loc_flag');
            DB::statement("ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_loc_flag CHECK (location_flag IN ('inside_radius', 'outside_radius', 'field_duty_outside', 'accuracy_rejected', 'not_provided'))");
            DB::statement("ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_mode CHECK (attendance_mode IN ('office', 'field_duty'))");
            DB::statement("ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_field_duty_reason CHECK (attendance_mode <> 'field_duty' OR verification_status = 'rejected' OR external_duty_reason IS NOT NULL)");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_field_duty_reason');
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_mode');
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_loc_flag');
            DB::statement("ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_loc_flag CHECK (location_flag IN ('inside_radius', 'outside_radius', 'accuracy_rejected', 'not_provided'))");
        }

        Schema::table('attendance_scan_events', function (Blueprint $table) {
            $table->dropColumn(['external_duty_reason', 'attendance_mode']);
        });
    }
};
