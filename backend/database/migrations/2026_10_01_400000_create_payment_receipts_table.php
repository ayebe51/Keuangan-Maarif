<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('receipt_number', 50);
            $table->foreignId('bank_transaction_id')->nullable()->constrained('bank_transactions')->restrictOnDelete();
            $table->foreignId('business_transaction_id')->nullable()->constrained('business_transactions')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('bank_accounts')->restrictOnDelete();
            $table->foreignId('counterparty_id')->nullable()->constrained('counterparties')->restrictOnDelete();
            $table->date('receipt_date');
            $table->decimal('amount', 18, 2);
            $table->decimal('unallocated_amount', 18, 2);
            $table->string('currency', 3)->default('IDR');
            $table->string('payment_method', 30)->default('bank_transfer'); // bank_transfer, cash, other
            $table->string('status', 30)->default('received'); // received, identified, allocated, requires_review, rejected
            $table->string('reference_number', 100)->nullable();
            $table->string('payer_name', 150)->nullable();
            $table->string('payer_account', 50)->nullable();
            $table->text('description')->nullable();
            $table->string('review_reason', 100)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'receipt_number'], 'uk_pr_org_receipt_number');
            $table->index(['organization_id', 'bank_account_id'], 'idx_pr_org_bank_account');
            $table->index(['organization_id', 'counterparty_id'], 'idx_pr_org_counterparty');
            $table->index(['organization_id', 'status'], 'idx_pr_org_status');
            $table->index(['organization_id', 'receipt_date'], 'idx_pr_org_date');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_amount_positive CHECK (amount > 0.00)');
            DB::statement('ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_unallocated_non_negative CHECK (unallocated_amount >= 0.00)');
            DB::statement('ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_unallocated_le_amount CHECK (unallocated_amount <= amount)');
            DB::statement("ALTER TABLE payment_receipts ADD CONSTRAINT chk_pr_status CHECK (status IN ('received', 'identified', 'allocated', 'requires_review', 'rejected'))");

            // Unique bank_transaction_id per organization when present (prevent duplicate payment receipt from same bank transaction)
            DB::statement('CREATE UNIQUE INDEX uk_pr_org_bank_tx ON payment_receipts (organization_id, bank_transaction_id) WHERE bank_transaction_id IS NOT NULL');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS uk_pr_org_bank_tx');
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_amount_positive');
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_unallocated_non_negative');
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_unallocated_le_amount');
            DB::statement('ALTER TABLE payment_receipts DROP CONSTRAINT IF EXISTS chk_pr_status');
        }

        Schema::dropIfExists('payment_receipts');
    }
};
