<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 15 (P15.1 / GAP-P15-01): Composite performance indexes aligned
     * with tenant-scoped operational pagination and reporting query patterns.
     */
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->index(['organization_id', 'occurred_at', 'id'], 'idx_audit_logs_org_occurred_id');
        });

        Schema::table('business_transactions', function (Blueprint $table) {
            $table->index(['organization_id', 'status', 'transaction_date', 'id'], 'idx_biz_tx_org_status_date_id');
            $table->index(['organization_id', 'transaction_date', 'id'], 'idx_biz_tx_org_date_id');
        });

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->index(['organization_id', 'transaction_date', 'id'], 'idx_btx_org_date_id');
            $table->index(['organization_id', 'direction', 'transaction_date'], 'idx_btx_org_dir_date');
        });

        Schema::table('bank_imports', function (Blueprint $table) {
            $table->index(['organization_id', 'id'], 'idx_bank_imports_org_id');
            $table->index(['organization_id', 'created_at', 'id'], 'idx_bank_imports_org_created_id');
        });

        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->index(['organization_id', 'status', 'receipt_date'], 'idx_pr_org_status_date');
        });
    }

    public function down(): void
    {
        Schema::table('payment_receipts', function (Blueprint $table) {
            $table->dropIndex('idx_pr_org_status_date');
        });

        Schema::table('bank_imports', function (Blueprint $table) {
            $table->dropIndex('idx_bank_imports_org_created_id');
            $table->dropIndex('idx_bank_imports_org_id');
        });

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropIndex('idx_btx_org_dir_date');
            $table->dropIndex('idx_btx_org_date_id');
        });

        Schema::table('business_transactions', function (Blueprint $table) {
            $table->dropIndex('idx_biz_tx_org_date_id');
            $table->dropIndex('idx_biz_tx_org_status_date_id');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex('idx_audit_logs_org_occurred_id');
        });
    }
};
