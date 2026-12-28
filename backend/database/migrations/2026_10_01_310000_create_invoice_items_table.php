<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->foreignId('receivable_id')->constrained('receivables')->cascadeOnDelete();
            $table->foreignId('billing_type_id')->constrained('billing_types')->cascadeOnDelete();
            $table->foreignId('tariff_version_id')->nullable()->constrained('tariff_versions')->nullOnDelete();
            $table->string('item_name', 150);
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 18, 2)->default(0.00);
            $table->decimal('amount', 18, 2)->default(0.00);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'receivable_id'], 'idx_inv_items_org_rcv');
            $table->index(['organization_id', 'billing_type_id'], 'idx_inv_items_org_bt');
            $table->index(['organization_id', 'tariff_version_id'], 'idx_inv_items_org_tv');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE invoice_items ADD CONSTRAINT chk_invoice_items_quantity_positive CHECK (quantity > 0)');
            DB::statement('ALTER TABLE invoice_items ADD CONSTRAINT chk_invoice_items_unit_price_non_negative CHECK (unit_price >= 0.00)');
            DB::statement('ALTER TABLE invoice_items ADD CONSTRAINT chk_invoice_items_amount_formula CHECK (amount = quantity * unit_price)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE invoice_items DROP CONSTRAINT IF EXISTS chk_invoice_items_quantity_positive');
            DB::statement('ALTER TABLE invoice_items DROP CONSTRAINT IF EXISTS chk_invoice_items_unit_price_non_negative');
            DB::statement('ALTER TABLE invoice_items DROP CONSTRAINT IF EXISTS chk_invoice_items_amount_formula');
        }

        Schema::dropIfExists('invoice_items');
    }
};
