<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_transactions', function (Blueprint $table) {
            $table->foreignId('matched_fund_allocation_id')
                ->nullable()
                ->after('fund_id')
                ->constrained('fund_allocations')
                ->nullOnDelete();
            $table->string('fund_match_status', 40)
                ->nullable()
                ->after('matched_fund_allocation_id');
            $table->jsonb('fund_match_metadata')
                ->nullable()
                ->after('fund_match_status');

            $table->index(
                ['organization_id', 'fund_match_status', 'matched_fund_allocation_id'],
                'idx_biz_tx_org_fund_match'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE business_transactions ADD CONSTRAINT chk_biz_tx_fund_match_status CHECK (fund_match_status IS NULL OR fund_match_status IN ('EXACT_MATCH', 'INSUFFICIENT_BALANCE', 'AMBIGUOUS', 'UNMATCHED', 'MATCHED_MANUAL', 'AUTO_REALIZED'))");
        }

        if (! Schema::hasColumn('journal_lines', 'program_id')) {
            Schema::table('journal_lines', function (Blueprint $table) {
                $table->foreignId('program_id')
                    ->nullable()
                    ->after('fund_id')
                    ->constrained('programs')
                    ->restrictOnDelete();
                $table->index(['organization_id', 'program_id'], 'idx_journal_lines_org_program');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('journal_lines', 'program_id')) {
            Schema::table('journal_lines', function (Blueprint $table) {
                $table->dropIndex('idx_journal_lines_org_program');
                $table->dropForeign(['program_id']);
                $table->dropColumn('program_id');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE business_transactions DROP CONSTRAINT IF EXISTS chk_biz_tx_fund_match_status');
        }

        Schema::table('business_transactions', function (Blueprint $table) {
            $table->dropIndex('idx_biz_tx_org_fund_match');
            $table->dropForeign(['matched_fund_allocation_id']);
            $table->dropColumn([
                'matched_fund_allocation_id',
                'fund_match_status',
                'fund_match_metadata',
            ]);
        });
    }
};
