<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Accounting\Models\Account;
use App\Domain\Organization\Models\Organization;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\RevenueRecognitionMode;
use App\Domain\Receivable\Enums\SchoolLevel;
use App\Domain\Receivable\Enums\UnitMeasure;
use App\Domain\Receivable\Models\BillingType;
use App\Domain\Receivable\Models\CatalogProduct;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds Wave 1 Kelompok 1 commercial / single-COA products idempotently per organization.
 * Kelley / Kelompok 2 products (Modul MI, Naskah PAS/PAT, Seni PJOK, SK Guru) remain excluded
 * from initial automated seeding per Accounting Owner DEC-P22-005 / DEC-P22-006 confirmation.
 */
class CatalogProductSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Organization::all() as $org) {
            $this->seedForOrganization($org);
        }
    }

    public function seedForOrganization(Organization $org): void
    {
        DB::transaction(function () use ($org): void {
            $orgId = (int) $org->id;
            $acc1210 = Account::where('organization_id', $orgId)->where('code', '1210')->first();
            $acc4120 = Account::where('organization_id', $orgId)->where('code', '4120')->first();
            $acc4130 = Account::where('organization_id', $orgId)->where('code', '4130')->first() ?? $acc4120;

            if (! $acc1210 || ! $acc4120) {
                return;
            }

            $progKurikulum = Program::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', 'PROG-KURIKULUM')
                ->first();

            $btPengadaan = BillingType::withoutGlobalScopes()->firstOrCreate(
                ['organization_id' => $orgId, 'code' => 'PENGADAAN_BUKU'],
                [
                    'name' => 'Pengadaan Buku & LKS Ke-NU-an',
                    'category' => BillingCategory::INCIDENTAL->value,
                    'billing_cycle' => BillingCycle::ONE_TIME->value,
                    'target_account_id' => $acc4120->id,
                    'receivable_account_id' => $acc1210->id,
                    'default_program_id' => $progKurikulum?->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL->value,
                    'description' => 'Penjualan buku cetak Ke-NU-an, LKS Ke-NU-an, dan Buku Ramadhan (COA 4120)',
                    'is_active' => true,
                ]
            );

            $btKegiatan = BillingType::withoutGlobalScopes()->firstOrCreate(
                ['organization_id' => $orgId, 'code' => 'KEGIATAN_MOPDIK'],
                [
                    'name' => 'Kegiatan, Majalah MOPDIK & SAKOMA',
                    'category' => BillingCategory::INCIDENTAL->value,
                    'billing_cycle' => BillingCycle::ONE_TIME->value,
                    'target_account_id' => $acc4130->id,
                    'receivable_account_id' => $acc1210->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL->value,
                    'description' => 'Pengadaan majalah MOPDIK dan atribut kegiatan SAKOMA (COA 4130)',
                    'is_active' => true,
                ]
            );

            $products = [
                [
                    'code' => 'MOPDIK',
                    'name' => 'Majalah MOPDIK',
                    'billing_type_id' => $btKegiatan->id,
                    'default_program_id' => null,
                    'unit_measure' => UnitMeasure::PER_EKSEMPLAR->value,
                    'school_level_scope' => SchoolLevel::ALL->value,
                    'product_group' => CatalogProduct::GROUP_1,
                    'description' => 'Majalah MOPDIK (single-COA 4130, kelompok 1 Wave 1)',
                ],
                [
                    'code' => 'BUKU_KENUAN',
                    'name' => 'Buku Cetak Ke-NU-an',
                    'billing_type_id' => $btPengadaan->id,
                    'default_program_id' => $progKurikulum?->id,
                    'unit_measure' => UnitMeasure::PER_EKSEMPLAR->value,
                    'school_level_scope' => SchoolLevel::ALL->value,
                    'product_group' => CatalogProduct::GROUP_1,
                    'description' => 'Buku cetak Ke-NU-an madrasah/sekolah (COA 4120, kelompok 1 Wave 1)',
                ],
                [
                    'code' => 'LKS_KENUAN',
                    'name' => 'LKS Ke-NU-an',
                    'billing_type_id' => $btPengadaan->id,
                    'default_program_id' => $progKurikulum?->id,
                    'unit_measure' => UnitMeasure::PER_EKSEMPLAR->value,
                    'school_level_scope' => SchoolLevel::MTS->value,
                    'product_group' => CatalogProduct::GROUP_1,
                    'description' => 'LKS Ke-NU-an MTs/madrasah (COA 4120, kelompok 1 Wave 1)',
                ],
                [
                    'code' => 'BUKU_RAMADHAN',
                    'name' => 'Buku Ramadhan 1447 H',
                    'billing_type_id' => $btPengadaan->id,
                    'default_program_id' => null,
                    'unit_measure' => UnitMeasure::PER_EKSEMPLAR->value,
                    'school_level_scope' => SchoolLevel::ALL->value,
                    'product_group' => CatalogProduct::GROUP_1,
                    'description' => 'Buku kegiatan Ramadhan siswa (COA 4120, kelompok 1 Wave 1)',
                ],
                [
                    'code' => 'SAKOMA',
                    'name' => 'Bendera & Atribut SAKOMA',
                    'billing_type_id' => $btKegiatan->id,
                    'default_program_id' => null,
                    'unit_measure' => UnitMeasure::PER_EKSEMPLAR->value,
                    'school_level_scope' => SchoolLevel::ALL->value,
                    'product_group' => CatalogProduct::GROUP_1,
                    'description' => 'Pengadaan atribut SAKOMA (single-COA 4130, kelompok 1 Wave 1)',
                ],
            ];

            foreach ($products as $item) {
                CatalogProduct::withoutGlobalScopes()->firstOrCreate(
                    ['organization_id' => $orgId, 'code' => $item['code']],
                    [
                        'billing_type_id' => $item['billing_type_id'],
                        'default_program_id' => $item['default_program_id'],
                        'name' => $item['name'],
                        'unit_measure' => $item['unit_measure'],
                        'school_level_scope' => $item['school_level_scope'],
                        'product_group' => $item['product_group'],
                        'description' => $item['description'],
                        'is_active' => true,
                    ]
                );
            }
        });
    }
}
