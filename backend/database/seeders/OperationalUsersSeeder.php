<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Seeds the 3 canonical operational accounts for LP Ma'arif NU PCNU Cilacap
 * (Ketua, Sekretaris, Staff Keuangan) without modifying or deleting legacy
 * accounts referenced by historical journals, audit logs, and test suites.
 */
class OperationalUsersSeeder extends Seeder
{
    /**
     * @var list<array{email: string, name: string, role: string}>
     */
    public const OPERATIONAL_ACCOUNTS = [
        [
            'email' => 'ketua@maarif-cilacap.org',
            'name' => 'Ketua LP Ma\'arif NU Cilacap',
            'role' => Role::KETUA,
        ],
        [
            'email' => 'sekretaris@maarif-cilacap.org',
            'name' => 'Sekretaris LP Ma\'arif NU Cilacap',
            'role' => Role::SEKRETARIS,
        ],
        [
            'email' => 'keuangan@maarif-cilacap.org',
            'name' => 'Staff Keuangan LP Ma\'arif NU Cilacap',
            'role' => Role::STAFF_KEUANGAN,
        ],
    ];

    /**
     * Legacy demo operational accounts created by OrganizationSeeder.
     *
     * @var list<string>
     */
    public const LEGACY_DEMO_EMAILS = [
        'admin@maarif-cilacap.org',
        'operator@maarif-cilacap.org',
        'reconciler@maarif-cilacap.org',
        'approver@maarif-cilacap.org',
        'auditor@maarif-cilacap.org',
    ];

    public function run(): void
    {
        $this->call(RbacSeeder::class);

        $org = Organization::firstOrCreate(
            ['code' => 'LP-MAARIF-CLP'],
            [
                'name' => 'LP Ma\'arif NU PCNU Cilacap',
                'type' => 'lp_maarif',
                'address' => 'Jl. Kemerdekaan Barat No. 12, Cilacap',
                'phone' => '0282-534123',
                'email' => 'sekretariat@maarif-cilacap.org',
                'is_active' => true,
            ]
        );

        $initialPassword = (string) env('OPERATIONAL_INITIAL_PASSWORD', 'password123');

        foreach (self::OPERATIONAL_ACCOUNTS as $account) {
            $user = User::firstOrCreate(
                ['email' => $account['email']],
                [
                    'organization_id' => $org->id,
                    'name' => $account['name'],
                    'password' => Hash::make($initialPassword),
                    'is_active' => true,
                ]
            );

            if (! $user->is_active || (int) $user->organization_id !== (int) $org->id) {
                $user->organization_id = $org->id;
                $user->is_active = true;
                $user->save();
            }

            $user->syncRoles([$account['role']]);
        }
    }
}
