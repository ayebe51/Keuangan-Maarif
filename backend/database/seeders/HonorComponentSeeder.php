<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Payroll\Enums\DeductionCategory;
use App\Domain\Payroll\Enums\HonorCalculationMode;
use App\Domain\Payroll\Enums\HonorComponentType;
use App\Domain\Payroll\Models\HonorComponent;
use Illuminate\Database\Seeder;

class HonorComponentSeeder extends Seeder
{
    /**
     * @var list<array{
     *     code: string,
     *     name: string,
     *     component_type: HonorComponentType,
     *     deduction_category: ?DeductionCategory,
     *     calculation_mode: HonorCalculationMode,
     *     default_amount: string,
     *     account_code: string,
     *     is_taxable: bool,
     *     sort_order: int
     * }>
     */
    public const DEFAULT_COMPONENTS = [
        [
            'code' => 'HP-POKOK',
            'name' => 'Honor Pokok Bulanan',
            'component_type' => HonorComponentType::EARNING,
            'deduction_category' => null,
            'calculation_mode' => HonorCalculationMode::FIXED_MONTHLY,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => true,
            'sort_order' => 10,
        ],
        [
            'code' => 'TJ-JABATAN',
            'name' => 'Tunjangan Jabatan',
            'component_type' => HonorComponentType::EARNING,
            'deduction_category' => null,
            'calculation_mode' => HonorCalculationMode::FIXED_MONTHLY,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => true,
            'sort_order' => 20,
        ],
        [
            'code' => 'TJ-HADIR',
            'name' => 'Uang Kehadiran / Makan Harian',
            'component_type' => HonorComponentType::EARNING,
            'deduction_category' => null,
            'calculation_mode' => HonorCalculationMode::PER_ATTENDANCE_DAY,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => false,
            'sort_order' => 30,
        ],
        [
            'code' => 'TJ-TRANSPORT',
            'name' => 'Uang Transport Harian',
            'component_type' => HonorComponentType::EARNING,
            'deduction_category' => null,
            'calculation_mode' => HonorCalculationMode::PER_ATTENDANCE_DAY,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => false,
            'sort_order' => 40,
        ],
        [
            'code' => 'TL-TUGAS_LUAR',
            'name' => 'Insentif Tugas Luar',
            'component_type' => HonorComponentType::EARNING,
            'deduction_category' => null,
            'calculation_mode' => HonorCalculationMode::PER_TUGAS_LUAR_DAY,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => false,
            'sort_order' => 50,
        ],
        [
            'code' => 'LB-LEMBUR',
            'name' => 'Honor Lembur per Jam',
            'component_type' => HonorComponentType::EARNING,
            'deduction_category' => null,
            'calculation_mode' => HonorCalculationMode::PER_OVERTIME_HOUR,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => true,
            'sort_order' => 60,
        ],
        [
            'code' => 'POT-TERLAMBAT',
            'name' => 'Potongan Keterlambatan',
            'component_type' => HonorComponentType::DEDUCTION,
            'deduction_category' => DeductionCategory::ATTENDANCE_PENALTY,
            'calculation_mode' => HonorCalculationMode::PER_LATE_OCCURRENCE,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => false,
            'sort_order' => 70,
        ],
        [
            'code' => 'POT-ALPA',
            'name' => 'Potongan Alpa / Tanpa Keterangan',
            'component_type' => HonorComponentType::DEDUCTION,
            'deduction_category' => DeductionCategory::ATTENDANCE_PENALTY,
            'calculation_mode' => HonorCalculationMode::PER_ALPA_DAY,
            'default_amount' => '0.00',
            'account_code' => '5110',
            'is_taxable' => false,
            'sort_order' => 80,
        ],
        [
            'code' => 'POT-PAJAK',
            'name' => 'Potongan PPh 21',
            'component_type' => HonorComponentType::DEDUCTION,
            'deduction_category' => DeductionCategory::TAX_WITHHOLDING,
            'calculation_mode' => HonorCalculationMode::MANUAL_ADJUSTMENT,
            'default_amount' => '0.00',
            'account_code' => '2310',
            'is_taxable' => false,
            'sort_order' => 90,
        ],
        [
            'code' => 'POT-LAIN',
            'name' => 'Potongan Titipan / Lainnya',
            'component_type' => HonorComponentType::DEDUCTION,
            'deduction_category' => DeductionCategory::THIRD_PARTY_WITHHOLDING,
            'calculation_mode' => HonorCalculationMode::MANUAL_ADJUSTMENT,
            'default_amount' => '0.00',
            'account_code' => '2310',
            'is_taxable' => false,
            'sort_order' => 100,
        ],
    ];

    public function run(): void
    {
        foreach (Organization::all() as $org) {
            $this->seedForOrganization($org);
        }
    }

    public function seedForOrganization(Organization $org): void
    {
        $accounts = Account::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->whereIn('code', ['5110', '2310'])
            ->get()
            ->keyBy('code');

        if (! $accounts->has('5110') || ! $accounts->has('2310')) {
            app(CoaSeeder::class)->seedCoaForOrganization($org);
            $accounts = Account::withoutGlobalScopes()
                ->where('organization_id', $org->id)
                ->whereIn('code', ['5110', '2310'])
                ->get()
                ->keyBy('code');
        }

        $expense5110 = $accounts->get('5110');
        $withholding2310 = $accounts->get('2310');

        if (! $expense5110 || ! $withholding2310) {
            return;
        }

        foreach (self::DEFAULT_COMPONENTS as $item) {
            $targetAccount = $item['account_code'] === '2310' ? $withholding2310 : $expense5110;

            HonorComponent::withoutGlobalScopes()->firstOrCreate(
                [
                    'organization_id' => $org->id,
                    'code' => $item['code'],
                ],
                [
                    'name' => $item['name'],
                    'component_type' => $item['component_type'],
                    'deduction_category' => $item['deduction_category'],
                    'calculation_mode' => $item['calculation_mode'],
                    'default_amount' => $item['default_amount'],
                    'expense_account_id' => $targetAccount->id,
                    'is_taxable' => $item['is_taxable'],
                    'sort_order' => $item['sort_order'],
                    'is_active' => true,
                ]
            );
        }
    }
}
