<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_badges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('staff_profile_id')->constrained('staff_profiles')->cascadeOnDelete();
            $table->string('badge_uid', 40);
            $table->smallInteger('badge_version')->default(1);
            $table->string('hmac_digest', 64);
            $table->string('status', 20)->default('active');
            $table->timestamp('issued_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('revocation_reason', 255)->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'badge_uid'], 'uk_staff_badges_org_uid');
            $table->index(['organization_id', 'staff_profile_id', 'status'], 'idx_staff_badges_org_staff_status');
        });

        DB::statement("CREATE UNIQUE INDEX uk_staff_badges_one_active ON staff_badges (organization_id, staff_profile_id) WHERE status = 'active'");

        Schema::create('attendance_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('device_code', 40);
            $table->string('device_name', 120);
            $table->string('device_type', 20)->default('personal_pwa');
            $table->foreignId('bound_staff_profile_id')->nullable()->constrained('staff_profiles')->nullOnDelete();
            $table->foreignId('attendance_location_id')->nullable()->constrained('attendance_locations')->nullOnDelete();
            $table->string('device_token_hash', 64)->nullable();
            $table->boolean('require_selfie')->default(true);
            $table->string('status', 30)->default('pending_approval');
            $table->text('rejection_reason')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'device_code'], 'uk_att_devices_org_code');
            $table->index(['organization_id', 'status'], 'idx_att_devices_org_status');
        });

        DB::statement('CREATE UNIQUE INDEX uk_att_devices_token_hash ON attendance_devices (device_token_hash) WHERE device_token_hash IS NOT NULL');

        Schema::create('attendance_scan_challenges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('attendance_device_id')->constrained('attendance_devices')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nonce_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'nonce_hash'], 'uk_att_scan_challenges_org_nonce');
            $table->index(['attendance_device_id', 'expires_at'], 'idx_att_scan_challenges_dev_exp');
        });

        Schema::create('attendance_scan_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('attendance_period_id')->nullable()->constrained('attendance_periods')->nullOnDelete();
            $table->foreignId('attendance_record_id')->nullable()->constrained('attendance_records')->nullOnDelete();
            $table->foreignId('attendance_location_id')->nullable()->constrained('attendance_locations')->nullOnDelete();
            $table->foreignId('staff_profile_id')->nullable()->constrained('staff_profiles')->nullOnDelete();
            $table->foreignId('staff_badge_id')->nullable()->constrained('staff_badges')->nullOnDelete();
            $table->foreignId('attendance_device_id')->nullable()->constrained('attendance_devices')->nullOnDelete();
            $table->string('scan_action', 20);
            $table->string('verification_status', 20);
            $table->string('rejection_reason', 255)->nullable();
            $table->timestamp('scanned_at');
            $table->string('computed_status', 20)->nullable();
            $table->integer('computed_late_minutes')->default(0);
            $table->string('snapshot_path', 255)->nullable();
            $table->string('snapshot_sha256', 64)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->decimal('gps_accuracy_meters', 8, 2)->nullable();
            $table->decimal('distance_meters', 10, 2)->nullable();
            $table->string('location_flag', 30);
            $table->string('ip_address', 45)->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'scanned_at'], 'idx_att_scan_events_org_scanned');
            $table->index(['organization_id', 'staff_profile_id', 'snapshot_sha256'], 'idx_att_scan_events_org_staff_snap');
        });

        DB::statement('CREATE UNIQUE INDEX uk_att_scan_events_idempotency ON attendance_scan_events (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE staff_badges ADD CONSTRAINT chk_staff_badges_version CHECK (badge_version >= 1)');
            DB::statement("ALTER TABLE staff_badges ADD CONSTRAINT chk_staff_badges_status CHECK (status IN ('active', 'revoked', 'lost'))");

            DB::statement("ALTER TABLE attendance_devices ADD CONSTRAINT chk_att_devices_type CHECK (device_type IN ('personal_pwa', 'office_kiosk'))");
            DB::statement("ALTER TABLE attendance_devices ADD CONSTRAINT chk_att_devices_personal_bound CHECK (device_type <> 'personal_pwa' OR bound_staff_profile_id IS NOT NULL)");
            DB::statement("ALTER TABLE attendance_devices ADD CONSTRAINT chk_att_devices_status CHECK (status IN ('pending_approval', 'active', 'revoked'))");
            DB::statement('ALTER TABLE attendance_devices ADD CONSTRAINT chk_att_devices_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by)');

            DB::statement("ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_action CHECK (scan_action IN ('check_in', 'check_out', 'rejected'))");
            DB::statement("ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_verif CHECK (verification_status IN ('accepted', 'rejected'))");
            DB::statement("ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_loc_flag CHECK (location_flag IN ('inside_radius', 'outside_radius', 'accuracy_rejected', 'not_provided'))");
            DB::statement('ALTER TABLE attendance_scan_events ADD CONSTRAINT chk_att_scan_events_late_min CHECK (computed_late_minutes >= 0 AND computed_late_minutes <= 1440)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_late_min');
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_loc_flag');
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_verif');
            DB::statement('ALTER TABLE attendance_scan_events DROP CONSTRAINT IF EXISTS chk_att_scan_events_action');

            DB::statement('ALTER TABLE attendance_devices DROP CONSTRAINT IF EXISTS chk_att_devices_maker_checker');
            DB::statement('ALTER TABLE attendance_devices DROP CONSTRAINT IF EXISTS chk_att_devices_status');
            DB::statement('ALTER TABLE attendance_devices DROP CONSTRAINT IF EXISTS chk_att_devices_personal_bound');
            DB::statement('ALTER TABLE attendance_devices DROP CONSTRAINT IF EXISTS chk_att_devices_type');

            DB::statement('ALTER TABLE staff_badges DROP CONSTRAINT IF EXISTS chk_staff_badges_status');
            DB::statement('ALTER TABLE staff_badges DROP CONSTRAINT IF EXISTS chk_staff_badges_version');
        }

        DB::statement('DROP INDEX IF EXISTS uk_att_scan_events_idempotency');
        Schema::dropIfExists('attendance_scan_events');
        Schema::dropIfExists('attendance_scan_challenges');

        DB::statement('DROP INDEX IF EXISTS uk_att_devices_token_hash');
        Schema::dropIfExists('attendance_devices');

        DB::statement('DROP INDEX IF EXISTS uk_staff_badges_one_active');
        Schema::dropIfExists('staff_badges');
    }
};
