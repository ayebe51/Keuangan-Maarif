<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('allocation_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('policy_code', 50);
            $table->string('name', 160);
            $table->string('academic_year', 20);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->string('source_type', 40);
            $table->string('allocation_model', 40);
            $table->string('calculation_basis', 40);
            $table->boolean('requires_full_settlement')->default(true);
            $table->boolean('allow_supplier_advance')->default(true);
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'policy_code'], 'uk_alloc_policies_org_code');
            $table->index(['organization_id', 'academic_year', 'source_type', 'status'], 'idx_alloc_policies_lookup');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE allocation_policies ADD CONSTRAINT chk_alloc_policies_maker_checker CHECK (approved_by IS NULL OR created_by IS NULL OR approved_by <> created_by)');
        }

        Schema::create('allocation_policy_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('allocation_policy_id')->constrained('allocation_policies')->cascadeOnDelete();
            $table->unsignedTinyInteger('layer_level')->default(1);
            $table->string('grade_band', 20)->default('ALL');
            $table->string('recipient_code', 40);
            $table->string('recipient_name', 120);
            $table->boolean('is_supplier_advance_eligible')->default(false);
            $table->string('rate_mode', 20);
            $table->decimal('rate_value', 18, 4);
            $table->foreignId('target_fund_id')->nullable()->constrained('funds')->nullOnDelete();
            $table->foreignId('target_account_id')->constrained('accounts');
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['allocation_policy_id', 'layer_level', 'grade_band'], 'idx_alloc_rules_policy_layer');
        });

        Schema::create('allocation_entitlements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('allocation_policy_id')->constrained('allocation_policies');
            $table->foreignId('allocation_policy_rule_id')->constrained('allocation_policy_rules');
            $table->foreignId('receivable_id')->nullable()->constrained('receivables')->nullOnDelete();
            $table->foreignId('fund_allocation_id')->nullable()->constrained('fund_allocations')->nullOnDelete();
            $table->foreignId('counterparty_id')->nullable()->constrained('counterparties')->nullOnDelete();
            $table->string('recipient_code', 40);
            $table->string('grade_band', 20)->default('ALL');
            $table->unsignedInteger('units_count')->default(0);
            $table->decimal('base_amount', 18, 2);
            $table->decimal('entitled_amount', 18, 2);
            $table->decimal('disbursed_amount', 18, 2)->default('0.00');
            $table->boolean('is_supplier_advance_eligible')->default(false);
            $table->string('settlement_gate_status', 30)->default('WAITING_SETTLEMENT');
            $table->string('idempotency_key', 120)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'receivable_id', 'settlement_gate_status'], 'idx_alloc_entitlements_gate');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE UNIQUE INDEX uk_alloc_entitlements_org_idem ON allocation_entitlements (organization_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
        } else {
            Schema::table('allocation_entitlements', function (Blueprint $table) {
                $table->unique(['organization_id', 'idempotency_key'], 'uk_alloc_entitlements_org_idem');
            });
        }

        Schema::table('fund_realizations', function (Blueprint $table) {
            $table->foreignId('allocation_entitlement_id')->nullable()->after('fund_commitment_id')->constrained('allocation_entitlements')->nullOnDelete();
            $table->text('gate_override_reason')->nullable()->after('reference_document');
        });
    }

    public function down(): void
    {
        Schema::table('fund_realizations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('allocation_entitlement_id');
            $table->dropColumn('gate_override_reason');
        });

        Schema::dropIfExists('allocation_entitlements');
        Schema::dropIfExists('allocation_policy_rules');
        Schema::dropIfExists('allocation_policies');
    }
};
