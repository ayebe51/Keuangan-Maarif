<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION prevent_attendance_scan_events_mutation()
            RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'attendance_scan_events row #% is append-only and immutable (operation % rejected).', OLD.id, TG_OP
                    USING ERRCODE = 'P0001';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER trg_attendance_scan_events_immutable
            BEFORE UPDATE OR DELETE ON attendance_scan_events
            FOR EACH ROW
            EXECUTE FUNCTION prevent_attendance_scan_events_mutation();
        SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_attendance_scan_events_immutable ON attendance_scan_events;
            DROP FUNCTION IF EXISTS prevent_attendance_scan_events_mutation();
        SQL);
    }
};
