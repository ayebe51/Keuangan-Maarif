<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('funds', function (Blueprint $table) {
            $table->foreignId('program_id')
                ->nullable()
                ->after('account_id')
                ->constrained('programs')
                ->restrictOnDelete();
            $table->string('academic_year', 20)->nullable()->after('program_id');
            $table->string('legacy_code', 20)->nullable()->after('academic_year');
            $table->boolean('allow_deficit')->default(false)->after('budget_amount');
            $table->timestamp('closed_at')->nullable()->after('is_active');
            $table->foreignId('closed_by')
                ->nullable()
                ->after('closed_at')
                ->constrained('users')
                ->restrictOnDelete();

            $table->index(['organization_id', 'program_id'], 'idx_funds_org_program');
            $table->index(['organization_id', 'legacy_code'], 'idx_funds_org_legacy_code');
        });

        if (DB::getDriverName() === 'pgsql') {
            // Harden foreign keys: prevent accidental cascade/nullification of financial references
            DB::statement('ALTER TABLE funds DROP CONSTRAINT IF EXISTS funds_account_id_foreign');
            DB::statement('ALTER TABLE funds ADD CONSTRAINT funds_account_id_foreign FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE RESTRICT');

            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS fund_allocations_fund_id_foreign');
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT fund_allocations_fund_id_foreign FOREIGN KEY (fund_id) REFERENCES funds(id) ON DELETE RESTRICT');

            // Database-enforced CHECK invariants for master funds
            DB::statement("ALTER TABLE funds ADD CONSTRAINT chk_funds_type CHECK (fund_type IN ('restricted', 'unrestricted', 'temporarily_restricted'))");
            DB::statement("ALTER TABLE funds ADD CONSTRAINT chk_funds_status CHECK (status IN ('active', 'completed', 'cancelled'))");
            DB::statement('ALTER TABLE funds ADD CONSTRAINT chk_funds_budget_non_neg CHECK (budget_amount >= 0.00)');
            DB::statement('ALTER TABLE funds ADD CONSTRAINT chk_funds_date_range CHECK (start_date IS NULL OR end_date IS NULL OR end_date >= start_date)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE funds DROP CONSTRAINT IF EXISTS chk_funds_date_range');
            DB::statement('ALTER TABLE funds DROP CONSTRAINT IF EXISTS chk_funds_budget_non_neg');
            DB::statement('ALTER TABLE funds DROP CONSTRAINT IF EXISTS chk_funds_status');
            DB::statement('ALTER TABLE funds DROP CONSTRAINT IF EXISTS chk_funds_type');

            DB::statement('ALTER TABLE fund_allocations DROP CONSTRAINT IF EXISTS fund_allocations_fund_id_foreign');
            DB::statement('ALTER TABLE fund_allocations ADD CONSTRAINT fund_allocations_fund_id_foreign FOREIGN KEY (fund_id) REFERENCES funds(id) ON DELETE CASCADE');

            DB::statement('ALTER TABLE funds DROP CONSTRAINT IF EXISTS funds_account_id_foreign');
            DB::statement('ALTER TABLE funds ADD CONSTRAINT funds_account_id_foreign FOREIGN KEY (account_id) REFERENCES accounts(id) ON DELETE SET NULL');
        }

        Schema::table('funds', function (Blueprint $table) {
            $table->dropIndex('idx_funds_org_legacy_code');
            $table->dropIndex('idx_funds_org_program');
            $table->dropForeign(['closed_by']);
            $table->dropForeign(['program_id']);
            $table->dropColumn([
                'program_id',
                'academic_year',
                'legacy_code',
                'allow_deficit',
                'closed_at',
                'closed_by',
            ]);
        });
    }
};
