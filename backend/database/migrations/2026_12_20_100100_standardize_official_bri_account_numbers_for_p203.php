<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LEGACY_TO_OFFICIAL = [
        '0106-01-000308-30-8' => '010601003863308',
        '0106-01-000304-30-0' => '010601002332304',
        '0106-01-000538-53-8' => '010601006013538',
    ];

    public function up(): void
    {
        foreach (self::LEGACY_TO_OFFICIAL as $legacy => $official) {
            DB::table('bank_accounts')
                ->where('account_number', $legacy)
                ->update([
                    'account_number' => $official,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        foreach (self::LEGACY_TO_OFFICIAL as $legacy => $official) {
            DB::table('bank_accounts')
                ->where('account_number', $official)
                ->update([
                    'account_number' => $legacy,
                    'updated_at' => now(),
                ]);
        }
    }
};
