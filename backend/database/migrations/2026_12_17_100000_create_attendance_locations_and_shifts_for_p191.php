<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 150);
            $table->string('address', 255)->nullable();
            $table->decimal('latitude', 10, 7);
            $table->decimal('longitude', 10, 7);
            $table->integer('radius_meters')->default(100);
            $table->integer('max_gps_accuracy_meters')->default(150);
            $table->boolean('require_strict_geofence')->default(true);
            $table->boolean('is_default')->default(false);
            $table->string('status', 30)->default('draft');
            $table->text('rejection_reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_att_locations_org_code');
            $table->index(['organization_id', 'status'], 'idx_att_locations_org_status');
        });

        DB::statement("CREATE UNIQUE INDEX uk_att_locations_org_default ON attendance_locations (organization_id) WHERE is_default = true AND status = 'active'");

        Schema::create('attendance_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->string('timezone', 50)->default('Asia/Jakarta');
            $table->string('work_start_time', 8);
            $table->string('work_end_time', 8);
            $table->smallInteger('late_grace_minutes')->default(10);
            $table->smallInteger('scan_cooldown_minutes')->default(5);
            $table->smallInteger('min_checkout_minutes_after_checkin')->default(30);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_att_shifts_org_code');
            $table->index(['organization_id', 'is_active'], 'idx_att_shifts_org_active');
        });

        DB::statement('CREATE UNIQUE INDEX uk_att_shifts_org_default ON attendance_shifts (organization_id) WHERE is_default = true AND is_active = true');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_locations ADD CONSTRAINT chk_att_locations_lat CHECK (latitude BETWEEN -90 AND 90)');
            DB::statement('ALTER TABLE attendance_locations ADD CONSTRAINT chk_att_locations_lng CHECK (longitude BETWEEN -180 AND 180)');
            DB::statement('ALTER TABLE attendance_locations ADD CONSTRAINT chk_att_locations_radius CHECK (radius_meters BETWEEN 10 AND 5000)');
            DB::statement('ALTER TABLE attendance_locations ADD CONSTRAINT chk_att_locations_accuracy CHECK (max_gps_accuracy_meters BETWEEN 10 AND 1000)');
            DB::statement("ALTER TABLE attendance_locations ADD CONSTRAINT chk_att_locations_status CHECK (status IN ('draft', 'pending_approval', 'active', 'inactive'))");
            DB::statement('ALTER TABLE attendance_locations ADD CONSTRAINT chk_att_locations_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by)');

            DB::statement('ALTER TABLE attendance_shifts ADD CONSTRAINT chk_att_shifts_grace CHECK (late_grace_minutes BETWEEN 0 AND 180)');
            DB::statement('ALTER TABLE attendance_shifts ADD CONSTRAINT chk_att_shifts_cooldown CHECK (scan_cooldown_minutes BETWEEN 1 AND 120)');
            DB::statement('ALTER TABLE attendance_shifts ADD CONSTRAINT chk_att_shifts_min_checkout CHECK (min_checkout_minutes_after_checkin BETWEEN 5 AND 720)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_shifts DROP CONSTRAINT IF EXISTS chk_att_shifts_min_checkout');
            DB::statement('ALTER TABLE attendance_shifts DROP CONSTRAINT IF EXISTS chk_att_shifts_cooldown');
            DB::statement('ALTER TABLE attendance_shifts DROP CONSTRAINT IF EXISTS chk_att_shifts_grace');

            DB::statement('ALTER TABLE attendance_locations DROP CONSTRAINT IF EXISTS chk_att_locations_maker_checker');
            DB::statement('ALTER TABLE attendance_locations DROP CONSTRAINT IF EXISTS chk_att_locations_status');
            DB::statement('ALTER TABLE attendance_locations DROP CONSTRAINT IF EXISTS chk_att_locations_accuracy');
            DB::statement('ALTER TABLE attendance_locations DROP CONSTRAINT IF EXISTS chk_att_locations_radius');
            DB::statement('ALTER TABLE attendance_locations DROP CONSTRAINT IF EXISTS chk_att_locations_lng');
            DB::statement('ALTER TABLE attendance_locations DROP CONSTRAINT IF EXISTS chk_att_locations_lat');
        }

        DB::statement('DROP INDEX IF EXISTS uk_att_shifts_org_default');
        Schema::dropIfExists('attendance_shifts');

        DB::statement('DROP INDEX IF EXISTS uk_att_locations_org_default');
        Schema::dropIfExists('attendance_locations');
    }
};
