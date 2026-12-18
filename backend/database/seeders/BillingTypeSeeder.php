<?php

namespace Database\Seeders;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\RevenueRecognitionMode;
use App\Domain\Receivable\Models\BillingType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BillingTypeSeeder extends Seeder
{
    public function run(): void
    {
        $organizations = Organization::all();

        foreach ($organizations as $org) {
            $this->seedBillingTypesForOrganization($org);
        }
    }

    public function seedBillingTypesForOrganization(Organization $org): void
    {
        DB::transaction(function () use ($org) {
            $orgId = $org->id;

            $accReceivable = Account::where('organization_id', $orgId)->where('code', '1210')->first();
            $accRevenueIuran = Account::where('organization_id', $orgId)->where('code', '4100')->first();
            $accAsas = Account::where('organization_id', $orgId)->where('code', '2120')->first();

            if (! $accReceivable || ! $accRevenueIuran) {
                return;
            }

            $types = [
                [
                    'code' => 'IURAN_RUTIN',
                    'name' => 'Iuran Rutin Bulanan Madrasah',
                    'category' => BillingCategory::ROUTINE,
                    'billing_cycle' => BillingCycle::MONTHLY,
                    'target_account_id' => $accRevenueIuran->id,
                    'receivable_account_id' => $accReceivable->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL,
                    'description' => 'Iuran rutin bulanan madrasah/sekolah binaan LP Ma\'arif NU PCNU Cilacap',
                ],
                [
                    'code' => 'SYAHRIYAH',
                    'name' => 'Syahriyah Pendidikan Kelembagaan',
                    'category' => BillingCategory::TUITION,
                    'billing_cycle' => BillingCycle::MONTHLY,
                    'target_account_id' => $accRevenueIuran->id,
                    'receivable_account_id' => $accReceivable->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL,
                    'description' => 'Kontribusi syahriyah bulanan madrasah untuk penguatan kurikulum Aswaja',
                ],
                [
                    'code' => 'SWL_ASAS',
                    'name' => 'Sumbangan Wajib Lembaga - Modul ASAS',
                    'category' => BillingCategory::MANDATORY_CONTRIBUTION,
                    'billing_cycle' => BillingCycle::SEMESTER,
                    'target_account_id' => $accAsas ? $accAsas->id : $accRevenueIuran->id,
                    'receivable_account_id' => $accReceivable->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL,
                    'description' => 'Sumbangan wajib semesteran penyelenggaraan Asesmen Sumatif Akhir Semester',
                ],
            ];

            foreach ($types as $t) {
                BillingType::firstOrCreate(
                    [
                        'organization_id' => $orgId,
                        'code' => $t['code'],
                    ],
                    [
                        'name' => $t['name'],
                        'category' => $t['category'],
                        'billing_cycle' => $t['billing_cycle'],
                        'target_account_id' => $t['target_account_id'],
                        'receivable_account_id' => $t['receivable_account_id'],
                        'revenue_recognition_mode' => $t['revenue_recognition_mode'],
                        'description' => $t['description'],
                        'is_active' => true,
                    ]
                );
            }
        });
    }
}
