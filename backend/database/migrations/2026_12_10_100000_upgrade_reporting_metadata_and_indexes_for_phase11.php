<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->string('cash_flow_section', 40)->nullable()->after('sort_order');
            $table->string('report_group', 60)->nullable()->after('cash_flow_section');
        });

        Schema::table('transaction_categories', function (Blueprint $table) {
            $table->string('cash_flow_section', 40)->nullable()->after('direction');
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->index(['organization_id', 'status', 'entry_date', 'id'], 'idx_je_org_status_date_id');
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->index(['organization_id', 'account_id', 'journal_entry_id'], 'idx_jl_org_account_entry');
            $table->index(['organization_id', 'bank_account_id', 'journal_entry_id'], 'idx_jl_org_bank_entry');
        });

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->index(['organization_id', 'bank_account_id', 'transaction_date', 'id'], 'idx_btx_org_bank_date_id');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement("ALTER TABLE accounts ADD CONSTRAINT chk_accounts_cash_flow_section CHECK (cash_flow_section IS NULL OR cash_flow_section IN ('operating_in', 'operating_out', 'restricted_fund', 'transfer', 'non_cash'))");
            DB::statement("ALTER TABLE transaction_categories ADD CONSTRAINT chk_tx_cat_cash_flow_section CHECK (cash_flow_section IS NULL OR cash_flow_section IN ('operating_in', 'operating_out', 'restricted_fund', 'transfer', 'non_cash'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE transaction_categories DROP CONSTRAINT IF EXISTS chk_tx_cat_cash_flow_section');
            DB::statement('ALTER TABLE accounts DROP CONSTRAINT IF EXISTS chk_accounts_cash_flow_section');
        }

        Schema::table('bank_transactions', function (Blueprint $table) {
            $table->dropIndex('idx_btx_org_bank_date_id');
        });

        Schema::table('journal_lines', function (Blueprint $table) {
            $table->dropIndex('idx_jl_org_bank_entry');
            $table->dropIndex('idx_jl_org_account_entry');
        });

        Schema::table('journal_entries', function (Blueprint $table) {
            $table->dropIndex('idx_je_org_status_date_id');
        });

        Schema::table('transaction_categories', function (Blueprint $table) {
            $table->dropColumn('cash_flow_section');
        });

        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['cash_flow_section', 'report_group']);
        });
    }
};
