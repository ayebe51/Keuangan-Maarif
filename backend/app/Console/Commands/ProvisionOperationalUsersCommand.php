<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditService;
use App\Domain\Organization\Models\Organization;
use App\Models\User;
use Database\Seeders\OperationalUsersSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class ProvisionOperationalUsersCommand extends Command
{
    protected $signature = 'maarif:users:provision-operational
        {--org=LP-MAARIF-CLP : Kode organisasi target}
        {--password= : Kata sandi awal untuk akun baru (opsional: memperbarui sandi akun yang belum ada atau saat --reset-passwords)}
        {--reset-passwords : Reset kata sandi 3 akun operasional menggunakan --password}
        {--deactivate-legacy : Nonaktifkan 5 akun demo lama (is_active=false + cabut token) tanpa menghapus riwayat FK/audit}
        {--deactivate-superadmin : Ikut nonaktifkan akun break-glass superadmin@maarif.org}
        {--json : Cetak hasil ringkasan dalam format JSON}';

    protected $description = 'Provisi 3 akun operasional LP Ma\'arif (Ketua, Sekretaris, Staff Keuangan) secara idempotent & opsional nonaktifkan akun demo lama.';

    public function handle(): int
    {
        $orgCode = trim((string) $this->option('org'));
        $passwordOption = $this->option('password');
        $resetPasswords = (bool) $this->option('reset-passwords');
        $deactivateLegacy = (bool) $this->option('deactivate-legacy');
        $deactivateSuperAdmin = (bool) $this->option('deactivate-superadmin');
        $asJson = (bool) $this->option('json');

        if ($resetPasswords && (empty($passwordOption) || strlen((string) $passwordOption) < 8)) {
            $this->error('Opsi --reset-passwords memerlukan --password dengan panjang minimal 8 karakter.');

            return self::FAILURE;
        }

        if ($passwordOption !== null && $passwordOption !== '' && strlen((string) $passwordOption) < 8) {
            $this->error('Nilai --password harus minimal 8 karakter.');

            return self::FAILURE;
        }

        $effectivePassword = ($passwordOption !== null && $passwordOption !== '')
            ? (string) $passwordOption
            : (string) env('OPERATIONAL_INITIAL_PASSWORD', 'password123');

        $summary = DB::transaction(function () use (
            $orgCode,
            $effectivePassword,
            $resetPasswords,
            $deactivateLegacy,
            $deactivateSuperAdmin
        ): array {
            // 1. Ensure canonical roles & permissions exist
            (new RbacSeeder)->run();

            // 2. Resolve organization
            $org = Organization::where('code', $orgCode)->first();
            if (! $org) {
                $org = Organization::create([
                    'code' => $orgCode,
                    'name' => 'LP Ma\'arif NU PCNU Cilacap',
                    'type' => 'lp_maarif',
                    'is_active' => true,
                ]);
            }

            // 3. Provision / activate 3 operational accounts
            $provisioned = [];
            foreach (OperationalUsersSeeder::OPERATIONAL_ACCOUNTS as $account) {
                $user = User::where('email', $account['email'])->first();
                $action = 'updated';

                if (! $user) {
                    $user = User::create([
                        'organization_id' => $org->id,
                        'name' => $account['name'],
                        'email' => $account['email'],
                        'password' => Hash::make($effectivePassword),
                        'is_active' => true,
                    ]);
                    $action = 'created';
                } else {
                    $user->organization_id = $org->id;
                    $user->name = $account['name'];
                    $user->is_active = true;
                    if ($resetPasswords) {
                        $user->password = Hash::make($effectivePassword);
                        $user->tokens()->delete();
                    }
                    $user->save();
                }

                $user->syncRoles([$account['role']]);

                AuditService::log(
                    action: 'USER_PROVISIONED_OPERATIONAL',
                    modelType: User::class,
                    modelId: $user->id,
                    newValues: [
                        'email' => $user->email,
                        'role' => $account['role'],
                        'is_active' => true,
                        'operation' => $action,
                    ],
                    notes: 'Provisi akun operasional '.$account['role'].': '.$user->email,
                    organizationId: $org->id
                );

                $provisioned[] = [
                    'id' => $user->id,
                    'email' => $user->email,
                    'name' => $user->name,
                    'role' => $account['role'],
                    'is_active' => (bool) $user->is_active,
                    'action' => $action,
                ];
            }

            // 4. Optional soft-deactivation of legacy demo accounts (zero hard DELETE)
            $deactivated = [];
            if ($deactivateLegacy) {
                $legacyEmails = OperationalUsersSeeder::LEGACY_DEMO_EMAILS;
                if ($deactivateSuperAdmin) {
                    $legacyEmails[] = 'superadmin@maarif.org';
                }

                $legacyUsers = User::whereIn('email', $legacyEmails)->get();
                foreach ($legacyUsers as $legacyUser) {
                    $wasActive = (bool) $legacyUser->is_active;
                    $legacyUser->is_active = false;
                    $legacyUser->save();
                    $revokedTokens = $legacyUser->tokens()->delete();

                    if ($wasActive || $revokedTokens > 0) {
                        AuditService::log(
                            action: 'USER_DEACTIVATED_LEGACY_TRANSITION',
                            modelType: User::class,
                            modelId: $legacyUser->id,
                            oldValues: ['is_active' => $wasActive],
                            newValues: ['is_active' => false, 'revoked_tokens' => $revokedTokens],
                            notes: 'Penonaktifan akun demo lama (tanpa hard delete) untuk transisi 3 pengguna operasional: '.$legacyUser->email,
                            organizationId: $legacyUser->organization_id
                        );
                    }

                    $deactivated[] = [
                        'id' => $legacyUser->id,
                        'email' => $legacyUser->email,
                        'was_active' => $wasActive,
                        'is_active' => false,
                        'revoked_tokens' => $revokedTokens,
                    ];
                }
            }

            $weakDefaultPasswordWarning = in_array($effectivePassword, ['password123', 'password', '12345678'], true);

            return [
                'organization' => [
                    'id' => $org->id,
                    'code' => $org->code,
                    'name' => $org->name,
                ],
                'provisioned' => $provisioned,
                'deactivated_legacy' => $deactivated,
                'weak_default_password_warning' => $weakDefaultPasswordWarning,
            ];
        });

        if ($asJson) {
            $this->line((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info("Provisi 3 akun operasional selesai untuk organisasi {$summary['organization']['code']}:");
            foreach ($summary['provisioned'] as $item) {
                $this->line(" - [{$item['action']}] {$item['email']} ({$item['role']}) -> AKTIF");
            }
            if (! empty($summary['deactivated_legacy'])) {
                $this->info('Akun demo lama dinonaktifkan (riwayat FK & audit tetap utuh):');
                foreach ($summary['deactivated_legacy'] as $item) {
                    $this->line(" - {$item['email']} -> NONAKTIF (token dicabut: {$item['revoked_tokens']})");
                }
            }
            if ($summary['weak_default_password_warning']) {
                $this->warn('PERINGATAN: Kata sandi awal masih memakai nilai bawaan/lemah. Wajib ubah kata sandi melalui menu Pengaturan -> Profil sebelum go-live produksi.');
            }
        }

        return self::SUCCESS;
    }
}
