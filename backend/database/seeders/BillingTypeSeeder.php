<?php

namespace Database\Seeders;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Receivable\Enums\AffiliationStatus;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\RevenueRecognitionMode;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\TariffStatus;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\TariffVersion;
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
                    // Accounting Owner DEC-P22-006 Option A: Penagihan ke 4100; alokasi 2120 melalui AllocationPolicyEngine pasca lunas.
                    'target_account_id' => $accRevenueIuran->id,
                    'receivable_account_id' => $accReceivable->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL,
                    'description' => 'Sumbangan wajib semesteran penyelenggaraan Asesmen Sumatif Akhir Semester',
                ],
                [
                    'code' => 'IURAN_SISWA',
                    'name' => 'Iuran Siswa Madrasah / Sekolah (BRIVA)',
                    'category' => BillingCategory::TUITION,
                    'billing_cycle' => BillingCycle::MONTHLY,
                    'target_account_id' => $accRevenueIuran->id,
                    'receivable_account_id' => $accReceivable->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL,
                    'description' => 'Iuran kelembagaan bulanan per siswa madrasah/sekolah (Murni/Afiliasi) melalui BRI Smart Billing',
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

            $iuranSiswaType = BillingType::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', 'IURAN_SISWA')
                ->first();

            if ($iuranSiswaType) {
                $tariffMatrix = [
                    [SchoolLevel::MI, AffiliationStatus::MURNI, '500.00', 'Tarif Iuran Siswa MI Murni Rp 500/siswa/bulan'],
                    [SchoolLevel::MI, AffiliationStatus::AFILIASI, '250.00', 'Tarif Iuran Siswa MI Afiliasi Rp 250/siswa/bulan'],
                    [SchoolLevel::SD, AffiliationStatus::MURNI, '500.00', 'Tarif Iuran Siswa SD Murni Rp 500/siswa/bulan'],
                    [SchoolLevel::SD, AffiliationStatus::AFILIASI, '250.00', 'Tarif Iuran Siswa SD Afiliasi Rp 250/siswa/bulan'],
                    [SchoolLevel::MTS, AffiliationStatus::MURNI, '700.00', 'Tarif Iuran Siswa MTs Murni Rp 700/siswa/bulan'],
                    [SchoolLevel::MTS, AffiliationStatus::AFILIASI, '350.00', 'Tarif Iuran Siswa MTs Afiliasi Rp 350/siswa/bulan'],
                    [SchoolLevel::SMP, AffiliationStatus::MURNI, '700.00', 'Tarif Iuran Siswa SMP Murni Rp 700/siswa/bulan'],
                    [SchoolLevel::SMP, AffiliationStatus::AFILIASI, '350.00', 'Tarif Iuran Siswa SMP Afiliasi Rp 350/siswa/bulan'],
                    [SchoolLevel::MA, AffiliationStatus::MURNI, '1000.00', 'Tarif Iuran Siswa MA Murni Rp 1.000/siswa/bulan'],
                    [SchoolLevel::MA, AffiliationStatus::AFILIASI, '500.00', 'Tarif Iuran Siswa MA Afiliasi Rp 500/siswa/bulan'],
                    [SchoolLevel::SMA, AffiliationStatus::MURNI, '1000.00', 'Tarif Iuran Siswa SMA Murni Rp 1.000/siswa/bulan'],
                    [SchoolLevel::SMA, AffiliationStatus::AFILIASI, '500.00', 'Tarif Iuran Siswa SMA Afiliasi Rp 500/siswa/bulan'],
                    [SchoolLevel::SMK, AffiliationStatus::MURNI, '1000.00', 'Tarif Iuran Siswa SMK Murni Rp 1.000/siswa/bulan'],
                    [SchoolLevel::SMK, AffiliationStatus::AFILIASI, '500.00', 'Tarif Iuran Siswa SMK Afiliasi Rp 500/siswa/bulan'],
                ];

                foreach ($tariffMatrix as [$level, $affiliation, $amount, $desc]) {
                    TariffVersion::withoutGlobalScopes()->firstOrCreate(
                        [
                            'organization_id' => $orgId,
                            'billing_type_id' => $iuranSiswaType->id,
                            'school_level' => $level->value,
                            'affiliation_status' => $affiliation->value,
                            'version' => 1,
                        ],
                        [
                            'amount' => $amount,
                            'effective_from' => '2024-07-01',
                            'effective_to' => null,
                            'status' => TariffStatus::ACTIVE->value,
                            'sk_reference' => 'SEED-P17-IURAN-SISWA',
                            'description' => $desc,
                        ]
                    );
                }
            }
        });
    }
}
