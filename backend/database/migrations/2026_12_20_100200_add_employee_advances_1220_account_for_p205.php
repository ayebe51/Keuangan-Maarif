<?php

use App\Domain\Accounting\Models\Account;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $parents = DB::table('accounts')
            ->where('code', '1200')
            ->get(['id', 'organization_id']);

        foreach ($parents as $parent) {
            $exists = DB::table('accounts')
                ->where('organization_id', $parent->organization_id)
                ->where('code', '1220')
                ->exists();

            if (! $exists) {
                DB::table('accounts')->insert([
                    'organization_id' => $parent->organization_id,
                    'parent_id' => $parent->id,
                    'account_type' => Account::TYPE_ASSET,
                    'normal_balance' => Account::BALANCE_DEBIT,
                    'code' => '1220',
                    'name' => 'Piutang Karyawan / Kasbon',
                    'is_postable' => true,
                    'sort_order' => 32,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('accounts')
            ->where('code', '1220')
            ->where('name', 'Piutang Karyawan / Kasbon')
            ->delete();
    }
};
