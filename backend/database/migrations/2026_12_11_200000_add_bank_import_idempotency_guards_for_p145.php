<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bank_imports', function (Blueprint $table) {
            $table->boolean('allow_duplicate_override')->default(false)->after('has_discrepancies');
        });

        $driver = DB::getDriverName();
        if ($driver === 'pgsql') {
            DB::statement(
                "CREATE UNIQUE INDEX uk_bank_imports_org_acc_hash_active
                 ON bank_imports (organization_id, bank_account_id, file_hash)
                 WHERE file_hash IS NOT NULL
                   AND status <> 'failed'
                   AND allow_duplicate_override = false"
            );
        } elseif ($driver === 'sqlite') {
            DB::statement(
                "CREATE UNIQUE INDEX uk_bank_imports_org_acc_hash_active
                 ON bank_imports (organization_id, bank_account_id, file_hash)
                 WHERE file_hash IS NOT NULL
                   AND status <> 'failed'
                   AND allow_duplicate_override = 0"
            );
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS uk_bank_imports_org_acc_hash_active');
        }

        Schema::table('bank_imports', function (Blueprint $table) {
            $table->dropColumn('allow_duplicate_override');
        });
    }
};
