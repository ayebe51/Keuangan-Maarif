<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receivables', function (Blueprint $table) {
            $table->string('status', 30)->default('draft')->change();
            $table->decimal('subtotal_amount', 18, 2)->default(0.00)->after('due_date');
            $table->decimal('discount_amount', 18, 2)->default(0.00)->after('subtotal_amount');
            $table->decimal('paid_amount', 18, 2)->default(0.00)->after('original_amount');
            $table->foreignId('posted_journal_entry_id')->nullable()->after('status')
                ->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->after('posted_journal_entry_id')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->string('billing_period', 20)->nullable()->after('receivable_type');

            $table->index(['organization_id', 'posted_journal_entry_id'], 'idx_rcv_org_posted_je');
            $table->index(['organization_id', 'billing_period'], 'idx_rcv_org_billing_period');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE receivables ADD CONSTRAINT chk_receivables_paid_non_negative CHECK (paid_amount >= 0.00)');
            DB::statement("ALTER TABLE receivables ADD CONSTRAINT chk_receivables_balance_formula CHECK (status IN ('draft', 'cancelled') OR original_amount = outstanding_amount + paid_amount)");
            DB::statement('ALTER TABLE receivables ADD CONSTRAINT chk_receivables_maker_checker CHECK (created_by IS NULL OR approved_by IS NULL OR created_by != approved_by)');
            DB::statement("ALTER TABLE receivables ADD CONSTRAINT chk_receivables_status CHECK (status IN ('draft', 'pending_approval', 'approved', 'issued', 'partially_paid', 'paid', 'overdue', 'cancelled', 'reversed', 'outstanding'))");

            // Allow 'receivable' in journal_entry_sources canonical linkage
            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal', 'receivable'))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS chk_receivables_paid_non_negative');
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS chk_receivables_balance_formula');
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS chk_receivables_maker_checker');
            DB::statement('ALTER TABLE receivables DROP CONSTRAINT IF EXISTS chk_receivables_status');

            DB::statement('ALTER TABLE journal_entry_sources DROP CONSTRAINT IF EXISTS chk_je_sources_type');
            DB::statement("ALTER TABLE journal_entry_sources ADD CONSTRAINT chk_je_sources_type CHECK (source_type IN ('business_transaction', 'reversal'))");
        }

        Schema::table('receivables', function (Blueprint $table) {
            $table->dropIndex('idx_rcv_org_posted_je');
            $table->dropIndex('idx_rcv_org_billing_period');
            $table->dropForeign(['posted_journal_entry_id']);
            $table->dropForeign(['approved_by']);
            $table->dropColumn([
                'subtotal_amount',
                'discount_amount',
                'paid_amount',
                'posted_journal_entry_id',
                'approved_by',
                'approved_at',
                'billing_period',
            ]);
        });
    }
};
