<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 50); // IURAN_RUTIN, SYAHRIYAH, SWL_ASAS, etc.
            $table->string('name', 150);
            $table->string('category', 50)->default('routine'); // routine, tuition, mandatory_contribution, incidental
            $table->string('billing_cycle', 30)->default('monthly'); // monthly, semester, annual, one_time
            $table->foreignId('target_account_id')->constrained('accounts'); // Credit Account (e.g. 4100 Revenue)
            $table->foreignId('receivable_account_id')->constrained('accounts'); // Debit Account (e.g. 1210 Receivable)
            $table->string('revenue_recognition_mode', 50)->default('full_accrual'); // AD-01 Option A: full_accrual
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'code'], 'uk_billing_types_org_code');
            $table->index(['organization_id', 'is_active'], 'idx_billing_types_org_active');
            $table->index(['organization_id', 'category'], 'idx_billing_types_org_category');
            $table->index(['organization_id', 'target_account_id'], 'idx_billing_types_target_account');
            $table->index(['organization_id', 'receivable_account_id'], 'idx_billing_types_receivable_account');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_types');
    }
};
