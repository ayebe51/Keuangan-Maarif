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
            $table->foreignId('matched_receivable_id')
                ->nullable()
                ->after('paired_business_transaction_id')
                ->constrained('receivables')
                ->nullOnDelete();
            $table->string('receivable_match_status', 40)
                ->nullable()
                ->after('matched_receivable_id');
            $table->jsonb('receivable_match_evidence')
                ->nullable()
                ->after('receivable_match_status');

            $table->index(
                ['organization_id', 'receivable_match_status', 'matched_receivable_id'],
                'idx_biz_tx_org_rcv_match'
            );
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE business_transactions ADD CONSTRAINT chk_biz_tx_rcv_match_status CHECK (receivable_match_status IS NULL OR receivable_match_status IN ('EXACT_MATCH', 'AMBIGUOUS', 'PARTIAL_REQUIRES_REVIEW', 'OVERPAYMENT_REQUIRES_REVIEW', 'UNMATCHED', 'AUTO_ALLOCATED'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE business_transactions DROP CONSTRAINT IF EXISTS chk_biz_tx_rcv_match_status');
        }

        Schema::table('business_transactions', function (Blueprint $table) {
            $table->dropIndex('idx_biz_tx_org_rcv_match');
            $table->dropForeign(['matched_receivable_id']);
            $table->dropColumn([
                'matched_receivable_id',
                'receivable_match_status',
                'receivable_match_evidence',
            ]);
        });
    }
};
