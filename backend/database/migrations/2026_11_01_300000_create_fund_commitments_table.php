<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fund_commitments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('fund_id')->constrained('funds')->restrictOnDelete();
            $table->foreignId('fund_allocation_id')->constrained('fund_allocations')->restrictOnDelete();
            $table->string('commitment_number', 50);
            $table->date('commitment_date');
            $table->date('expires_at')->nullable();
            $table->foreignId('counterparty_id')->nullable()->constrained('counterparties')->restrictOnDelete();
            $table->string('description', 300);
            $table->string('reference_document', 150)->nullable();
            $table->decimal('committed_amount', 18, 2);
            $table->decimal('realized_amount', 18, 2)->default(0.00);
            $table->decimal('released_amount', 18, 2)->default(0.00);
            $table->string('status', 30)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('release_reason')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'commitment_number'], 'uk_fcm_org_number');
            $table->unique(['organization_id', 'idempotency_key'], 'uk_fcm_org_idem');
            $table->index(['organization_id', 'fund_id', 'status'], 'idx_fcm_org_fund_status');
            $table->index(['organization_id', 'fund_allocation_id', 'status'], 'idx_fcm_org_alloc_status');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fund_commitments ADD CONSTRAINT chk_fcm_amounts_valid CHECK (committed_amount > 0.00 AND realized_amount >= 0.00 AND released_amount >= 0.00 AND (realized_amount + released_amount) <= committed_amount)');
            DB::statement("ALTER TABLE fund_commitments ADD CONSTRAINT chk_fcm_status CHECK (status IN ('draft', 'active', 'partially_realized', 'realized', 'released', 'cancelled'))");
            DB::statement('ALTER TABLE fund_commitments ADD CONSTRAINT chk_fcm_maker_checker CHECK (approved_by IS NULL OR created_by != approved_by)');
            DB::statement('ALTER TABLE fund_commitments ADD CONSTRAINT chk_fcm_expiry_range CHECK (expires_at IS NULL OR expires_at >= commitment_date)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fund_commitments DROP CONSTRAINT IF EXISTS chk_fcm_expiry_range');
            DB::statement('ALTER TABLE fund_commitments DROP CONSTRAINT IF EXISTS chk_fcm_maker_checker');
            DB::statement('ALTER TABLE fund_commitments DROP CONSTRAINT IF EXISTS chk_fcm_status');
            DB::statement('ALTER TABLE fund_commitments DROP CONSTRAINT IF EXISTS chk_fcm_amounts_valid');
        }

        Schema::dropIfExists('fund_commitments');
    }
};
