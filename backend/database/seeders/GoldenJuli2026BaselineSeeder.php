<?php

namespace Database\Seeders;

use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\AccountMapping;
use App\Domain\Accounting\Models\FiscalPeriod;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Classification\Models\TransactionCategory;
use App\Domain\Counterparty\Models\Counterparty;
use App\Domain\Counterparty\Models\CounterpartyAlias;
use App\Domain\Fund\Models\Fund;
use App\Domain\Migration\Support\Juli2026GoldenWorkbookData;
use App\Domain\Organization\Models\Organization;
use App\Domain\Program\Models\Program;
use App\Domain\Receivable\Enums\BillingCategory;
use App\Domain\Receivable\Enums\BillingCycle;
use App\Domain\Receivable\Enums\RevenueRecognitionMode;
use App\Domain\Receivable\Models\BillingType;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seeds the canonical July 2026 (2026-07) Golden Migration baseline:
 * - Active FiscalPeriod 2026-07 (Juli 2026)
 * - BankAccount <-> COA canonical bindings (1110, 1120, 1130, 1140)
 * - Approved AccountMapping legacy_code catalog for all July 2026 workbook codes
 * - Counterparties & aliases from Giro 308, Giro 304, Tabungan 538 & Jurnal Kas
 * - Funds (strictly bound to 2110..2150, never 2200 or 1210)
 * - TransactionCategories & Receivable BillingTypes for July 2026
 */
class GoldenJuli2026BaselineSeeder extends Seeder
{
    public function run(): void
    {
        $organizations = Organization::all();

        foreach ($organizations as $org) {
            $this->seedForOrganization($org);
        }
    }

    public function seedForOrganization(Organization $org): void
    {
        (new CoaSeeder)->seedCoaForOrganization($org);
        (new MasterDataSeeder)->seedMasterDataForOrganization($org);
        (new BillingTypeSeeder)->seedBillingTypesForOrganization($org);

        DB::transaction(function () use ($org): void {
            $orgId = (int) $org->id;

            // 1. Promote 2026-07 (Juli 2026) as the active current period
            FiscalPeriod::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('code', '!=', Juli2026GoldenWorkbookData::PERIOD_CODE)
                ->update(['is_current' => false]);

            FiscalPeriod::withoutGlobalScopes()->updateOrCreate(
                [
                    'organization_id' => $orgId,
                    'code' => Juli2026GoldenWorkbookData::PERIOD_CODE,
                ],
                [
                    'name' => Juli2026GoldenWorkbookData::PERIOD_NAME,
                    'period_type' => 'monthly',
                    'start_date' => Juli2026GoldenWorkbookData::PERIOD_START,
                    'end_date' => Juli2026GoldenWorkbookData::PERIOD_END,
                    'status' => FiscalPeriod::STATUS_OPEN,
                    'is_current' => true,
                ]
            );

            // Resolve canonical COA accounts by code
            /** @var array<string, Account> $coaByCode */
            $coaByCode = Account::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->get()
                ->keyBy('code')
                ->all();

            // 2. Ensure canonical BankAccounts are linked to 1110, 1120, 1130, 1140
            $bankBindings = [
                'KAS-TUNAI-01' => '1110',
                '010601003863308' => '1120',
                '010601002332304' => '1130',
                '010601006013538' => '1140',
            ];

            foreach ($bankBindings as $accNum => $coaCode) {
                $bank = BankAccount::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where('account_number', $accNum)
                    ->first();
                $account = $coaByCode[$coaCode] ?? null;

                if (! $bank || ! $account) {
                    continue;
                }

                if ((int) $bank->account_id !== (int) $account->id) {
                    $bank->account_id = $account->id;
                    $bank->save();
                }

                AccountMapping::withoutGlobalScopes()->updateOrCreate(
                    [
                        'organization_id' => $orgId,
                        'mapping_type' => AccountMapping::TYPE_BANK_ACCOUNT,
                        'mapping_key' => (string) $bank->id,
                        'account_id' => $account->id,
                    ],
                    [
                        'mapping_value' => $bank->account_name,
                        'is_active' => true,
                    ]
                );
            }

            // 3. Seed legacy_code mappings for every code in the July 2026 workbook
            foreach (Juli2026GoldenWorkbookData::legacyCodeMappings() as $map) {
                $targetAccount = $coaByCode[$map['coa_code']] ?? null;
                if (! $targetAccount) {
                    continue;
                }

                AccountMapping::withoutGlobalScopes()->updateOrCreate(
                    [
                        'organization_id' => $orgId,
                        'mapping_type' => AccountMapping::TYPE_LEGACY_CODE,
                        'mapping_key' => $map['legacy_code'],
                        'account_id' => $targetAccount->id,
                    ],
                    [
                        'mapping_value' => $map['mapping_value'],
                        'is_active' => true,
                    ]
                );
            }

            // 4. Seed July 2026 Counterparties & Aliases
            $this->seedJuliCounterparties($orgId);

            // 5. Seed July 2026 Transaction Categories (with default COA accounts)
            $this->seedJuliTransactionCategories($orgId, $coaByCode);

            // 6. Seed July 2026 Fund Master Buckets (strictly 2110..2150)
            $this->seedJuliFunds($orgId, $coaByCode);

            // 7. Seed July 2026 Billing Types (strictly isolated to 1210 receivable)
            $this->seedJuliBillingTypes($orgId, $coaByCode);
        });
    }

    private function seedJuliCounterparties(int $orgId): void
    {
        // Add Bank BRI spaced-paren aliases matching workbook verbatim text
        $bankBri = Counterparty::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('code', 'BANK-BRI')
            ->first();

        if ($bankBri) {
            foreach ([
                'Bunga Rekening ( Bank )',
                'Pajak Bulanan ( Bank )',
            ] as $alias) {
                CounterpartyAlias::firstOrCreate(
                    [
                        'organization_id' => $orgId,
                        'counterparty_id' => $bankBri->id,
                        'alias_name' => $alias,
                    ],
                    ['source' => CounterpartyAlias::SOURCE_SYSTEM]
                );
            }
        }

        $counterparties = [
            // Aggregate School Cohort Subject for Historical / Lump-Sum Opening AR
            ['code' => 'SCH-COHORT-LPM', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "Kolektif Madrasah Binaan LP Ma'arif NU Cilacap", 'aliases' => ['Kolektif Madrasah Binaan LP Ma\'arif', 'Piutang Kolektif Madrasah']],

            // Vendors & Publishers
            ['code' => 'VND-DUTA-AKSARA', 'role' => Counterparty::ROLE_VENDOR, 'name' => 'CV. Duta Aksara', 'aliases' => ['CV. DUTA AKSARA', 'DUTA AKSARA']],
            ['code' => 'VND-PW-MAARIF-JTG', 'role' => Counterparty::ROLE_VENDOR, 'name' => 'PW LP Ma\'arif NU Jawa Tengah', 'aliases' => ['PW MAARIF JATENG']],
            ['code' => 'VND-KELUD-JAYA', 'role' => Counterparty::ROLE_VENDOR, 'name' => 'Percetakan Kelud Jaya', 'aliases' => ['Kelud Jaya']],
            ['code' => 'VND-BUMNU', 'role' => Counterparty::ROLE_VENDOR, 'name' => 'BUMNU Cilacap', 'aliases' => ['BUMNU']],

            // FK2MI / KKM / Pengawas / Bidmi Payees
            ['code' => 'PYE-FK2MI-MAOS', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'FK2MI Kecamatan Maos', 'aliases' => ['FK2MI Maos']],
            ['code' => 'PYE-FK2MI-KWG', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'FK2MI Kecamatan Kawunganten', 'aliases' => ['FK2MI Kawunganten']],
            ['code' => 'PYE-FK2MI-ADP', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'FK2MI Kecamatan Adipala', 'aliases' => ['FK2MI Adipala']],
            ['code' => 'PYE-FK2MI-SDR', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'FK2MI Kecamatan Sidareja', 'aliases' => ['FK2MI Sidareja']],
            ['code' => 'PYE-FK2MI-KPG', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'FK2MI Kecamatan Karangpucung', 'aliases' => ['FK2MI Karangpucung']],
            ['code' => 'PYE-FK2MI-GDM', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'FK2MI Kecamatan Gandrungmangu', 'aliases' => ['FK2MI Gandrungmangu']],
            ['code' => 'PYE-FK2MI-CPR', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'FK2MI Kecamatan Cipari', 'aliases' => ['FK2MI CIPARI', 'FK2MI Cipari']],
            ['code' => 'PYE-PGW-BARAT', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'Pengawas Cipari, Karangpucung, Cimanggu', 'aliases' => ['Alokasi Pengawas Cipari, Karangpucung, Cimanggu']],
            ['code' => 'PYE-PGW-BNG', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'Pengawas Binangun', 'aliases' => ['Pengawas Binangun']],
            ['code' => 'PYE-PGW-KSG', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'Pengawas Kesugihan', 'aliases' => ['Pengawas Kesugihan']],
            ['code' => 'PYE-BIDMI', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'BIDMI Kabupaten Cilacap', 'aliases' => ['BIDMI']],
            ['code' => 'PYE-KKM-KAB', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'KKM Kabupaten Cilacap', 'aliases' => ['KKM Kabupaten']],
            ['code' => 'PYE-PCNU-CLP', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'PCNU Kabupaten Cilacap', 'aliases' => ['Kontribusi Ma\'arif ke PCNU']],

            // Staff Payroll Recipients
            ['code' => 'STF-AYUB-NUMAN', 'role' => Counterparty::ROLE_PAYEE, 'name' => "Ayub Nu'man", 'aliases' => ["Ayub Nu'man"]],
            ['code' => 'STF-NOFA-PRIANTO', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'Nofa Prianto', 'aliases' => ['Nofa Prianto']],
            ['code' => 'STF-PAK-ARIS', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'Pak Aris', 'aliases' => ['Pak Aris']],
            ['code' => 'STF-RIFAATUL', 'role' => Counterparty::ROLE_PAYEE, 'name' => "Rifa'atul Mahmudah", 'aliases' => ["Rifa'atul Mahmudah"]],
            ['code' => 'STF-AMIN-MAKSUM', 'role' => Counterparty::ROLE_PAYEE, 'name' => 'Amin Maksum', 'aliases' => ['Amin Maksum']],
            ['code' => 'STF-FAOJAN', 'role' => Counterparty::ROLE_PAYER, 'name' => 'Faozan (Penyaluran Buku)', 'aliases' => ['Faozan Pelunasan Buku']],

            // Madrasah & Sekolah in July 2026 Bank Statements & Cash Journal
            ['code' => 'MI-PANISIHAN-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 01 Panisihan", 'aliases' => ["MI Ma'arif NU 01 Panisihan"]],
            ['code' => 'MI-SIDAURIP-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 01 Sidaurip", 'aliases' => ["MI Ma'arif NU 01 Sidaurip", "MI Ma'arif 01 Sidaurip"]],
            ['code' => 'MI-GLEMPANG-DRW', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Darwata Glempang', 'aliases' => ['MI Darwata Glempang']],
            ['code' => 'MI-WIDARAPAYUNG-W', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Al Kholidiyah Widarapayung Wetan', 'aliases' => ['MI Al Kholidiyah Widarapayung Wetan']],
            ['code' => 'MI-WIDARAPAYUNG-K02', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 02 Widarapayung Kulon", 'aliases' => ["MI Ma'arif NU 02 Widarapayung Kulon"]],
            ['code' => 'MI-KUN-ANTA', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Kun Anta Cilongkrang', 'aliases' => ['MI Kun Anta Cilongkrang']],
            ['code' => 'MI-WELAHAN-WT', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Ya Bakii Welahan Wetan', 'aliases' => ['MI Ya Bakii Welahan Wetan', 'MI Welahan']],
            ['code' => 'MI-MUJUR-LOR', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Darwata Mujur Lor', 'aliases' => ['MI Darwata Mujur Lor']],
            ['code' => 'MI-KUNCI-ISL', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Islamiyah Kunci', 'aliases' => ['MI Islamiyah Kunci']],
            ['code' => 'MI-CILOPADANG-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 01 Cilopadang", 'aliases' => ["MI Ma'arif 01 Cilopadang"]],
            ['code' => 'MI-CISUMUR', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif Cisumur", 'aliases' => ["MI Ma'arif Cisumur"]],
            ['code' => 'MI-BULAKSARI-ALF', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Al Falah Bulaksari', 'aliases' => ['MI Al Falah Bulaksari']],
            ['code' => 'MI-KROYA-ISL', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Islamiyah Kroya', 'aliases' => ['MI Islamiyah Kroya']],
            ['code' => 'MI-GENTASARI-04', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 04 Gentasari", 'aliases' => ["MI Ma'arif NU 04 Gentasari", "MI Ma'arif 04 Gentasari"]],
            ['code' => 'MI-GANDRUNGMANIS', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU Gandrungmanis", 'aliases' => ["MI Ma'arif NU Gandrungmanis"]],
            ['code' => 'MI-PADANGSARI-ELB', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI PP El Bayan Padangsari', 'aliases' => ['MI PP El Bayan Padangsari']],
            ['code' => 'MI-PADANGSARI-DRW', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Darwata Padangsari', 'aliases' => ['MI Darwata Padangsari']],
            ['code' => 'MI-PUCUNG-LOR-09', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 09 Pucung Lor", 'aliases' => ["MI Ma'arif 09 Pucung Lor"]],
            ['code' => 'MI-BANTARSARI-MFH', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Mafatihul Huda Bantarsari', 'aliases' => ['MI Mafatihul Huda Bantarsari']],
            ['code' => 'MI-CINYAWANG-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 01 Cinyawang", 'aliases' => ["MI Ma'arif 01 Cinyawang"]],
            ['code' => 'MI-KARANGREJA-PLS', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif Plus Karangreja", 'aliases' => ["MI Ma'arif Plus Karangreja"]],
            ['code' => 'MI-JERUKLEGI-WT02', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 02 Jeruklegi Wetan", 'aliases' => ["MI Ma'arif 02 Jeruklegi Wetan", "MI Ma'arif NU 02 Jeruklegi Wetan"]],
            ['code' => 'MI-RAWAAPU', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif Rawaapu", 'aliases' => ["MI Ma'arif Rawaapu"]],
            ['code' => 'MI-BOJONG-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 01 Bojong", 'aliases' => ["MI Ma'arif NU 01 Bojong"]],
            ['code' => 'MI-SALEBU-02', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 02 Salebu", 'aliases' => ["MI Ma'arif 02 Salebu"]],
            ['code' => 'MI-SALEBU-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 01 Salebu", 'aliases' => ["MI Ma'arif 01 Salebu"]],
            ['code' => 'MI-CIKLAPA-02', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 02 Ciklapa", 'aliases' => ["MI Ma'arif 02 Ciklapa"]],
            ['code' => 'MI-BAJINGKULON-02', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 02 Bajingkulon", 'aliases' => ["MI Ma'arif NU 02 Bajingkulon"]],
            ['code' => 'MI-PURWASARI', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif Purwasari", 'aliases' => ["MI Ma'arif Purwasari"]],
            ['code' => 'MI-LIMBANGAN-02', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 02 Limbangan", 'aliases' => ["MI Ma'arif NU 02 Limbangan"]],
            ['code' => 'MI-ADIMULYA-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif 01 Adimulya", 'aliases' => ["MI Ma'arif 01 Adimulya", "MI Ma'arif NU 01 Adimulya"]],
            ['code' => 'MI-KARANGSEMBUNG-03', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 03 Karangsembung", 'aliases' => ["MI Ma'arif NU 03 Karangsembung"]],
            ['code' => 'MI-MARGASARI-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Islamiyah Margasari 01', 'aliases' => ['MI Islamiyah Margarsari 01']],
            ['code' => 'MI-TARISI', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU Tarisi", 'aliases' => ["MI Ma'arif NU Tarisi"]],
            ['code' => 'MI-JATISARI-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Al Ma'arif Jatisari 01", 'aliases' => ["MI Al Ma'arif Jatisari 01"]],
            ['code' => 'MI-BANTAR-WNJ', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MI Bantar Wanareja', 'aliases' => ['MI Bantar Wanareja']],
            ['code' => 'MI-MUKTISARI', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif Muktisari", 'aliases' => ["MI Ma'arif Muktisari", 'MI Muktisari']],
            ['code' => 'MI-KALISABUK-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MI Ma'arif NU 01 Kalisabuk", 'aliases' => ["MI Ma'arif NU 01 Kalisabuk"]],

            // MTs / SMP / SMK / RA
            ['code' => 'MTS-MIFHUDA-KPG', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MTs Miftahul Huda Karangpucung', 'aliases' => ['MTs Miftahul Huda Karangpucung']],
            ['code' => 'MTS-NURULHUDA-KPG', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MTs Nurul Huda Karangpucung', 'aliases' => ['MTs Nurul Huda Karangpucung']],
            ['code' => 'MTS-PATIMUAN', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif Patimuan", 'aliases' => ["MTs Ma'arif Patimuan"]],
            ['code' => 'MTS-NH-PATIMUAN', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MTs Nurul Huda Patimuan', 'aliases' => ['MTs Nurul Huda Patimuan', 'NH Patimuan']],
            ['code' => 'MTS-MAFATIHUL-KPG', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MTs Mafatikhul Huda', 'aliases' => ['MTs Mafatikhul Huda', 'Mafatikhul Huda']],
            ['code' => 'MTS-CIMANGGU', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif NU Cimanggu", 'aliases' => ["MTs Ma'arif NU Cimanggu"]],
            ['code' => 'MTS-SIDAREJA', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif NU Sidareja", 'aliases' => ["MTs Ma'arif NU Sidareja"]],
            ['code' => 'MTS-GANDRUNG-02', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif 02 Gandrungmangu", 'aliases' => ["MTS Ma'arif 02 Gandrungmangu"]],
            ['code' => 'MTS-SIKAMPUH', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif Sikampuh Kroya", 'aliases' => ["MTs Ma'arif Sikampuh Kroya"]],
            ['code' => 'MTS-JERUKLEGI-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif NU 01 Jeruklegi", 'aliases' => ["MTs Ma'arif NU 01 Jeruklegi"]],
            ['code' => 'MTS-BANUMANGUN', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MTs Banumangun Kedungreja', 'aliases' => ['MTs Banumangun Kedungreja']],
            ['code' => 'MTS-PURWASARI-WNJ', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif Purwasari Wanareja", 'aliases' => ["MTs Ma'arif Purwasari Wanareja"]],
            ['code' => 'MTS-MUKAROMAH-SMP', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MTs Al Mukaromah Sampang', 'aliases' => ['MTs Al Mukaromah Sampang']],
            ['code' => 'MTS-GANDRUNG-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif NU 01 Gandrungmangu", 'aliases' => ["MTs Ma'arif NU 01 Gandrungmangu"]],
            ['code' => 'MTS-ALIKHSAN-WNJ', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'MTs Al Ikhsan Wanareja', 'aliases' => ['MTs Al Ikhsan Wanareja']],
            ['code' => 'MTS-KROYA-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "MTs Ma'arif NU 01 Kroya", 'aliases' => ["MTs Ma'arif NU 01 Kroya"]],
            ['code' => 'SMP-WANAREJA-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "SMP Ma'arif NU 01 Wanareja", 'aliases' => ["SMP Ma'arif NU 01 Wanareja"]],
            ['code' => 'SMP-DIPO-MAJENANG', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'SMP Diponegoro Majenang', 'aliases' => ['SMP Diponegoro Majenang']],
            ['code' => 'SMP-MAJENANG-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "SMP Ma'arif NU 01 Majenang", 'aliases' => ["SMP Ma'arif NU 01 Majenang"]],
            ['code' => 'SMK-TARBIYATUL-H', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'SMK Tarbiyatul Husna', 'aliases' => ['SMK Tarbiyatul Husna']],
            ['code' => 'SMK-MAKMUR-01', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'SMK Makmur 1 Cilacap', 'aliases' => ['SMK Makmur Cilacap', 'SMK Makmur 1 Cilacap']],
            ['code' => 'RA-TARBIYATUL-H', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'RA Tarbiyatul Husna', 'aliases' => ['RA Tarbiyatul Husna']],
            ['code' => 'RA-RADENFATAH-SDM', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'RA Raden Fatah Sidamulya', 'aliases' => ['RA Raden Fatah Sidamulya', "RA Ma'arif Raden Fatah Sidamulya"]],
            ['code' => 'RA-ALFALAH-SDM', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "RA Ma'arif Al Falah Sidamulya", 'aliases' => ["RA Ma'arif Al Falah Sidamulya"]],
            ['code' => 'RA-NURULHIKMAH', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'RA Nurul Hikmah Bantar Wanareja', 'aliases' => ['RA Nurul Hikmah Bantar Wanareja']],
            ['code' => 'RA-TARISI', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "RA Ma'arif Tarisi", 'aliases' => ["RA Ma'arif Tarisi"]],
            ['code' => 'RA-MERGAWATI', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'RA Mergawati Kroya', 'aliases' => ['RA Mergawati Kroya']],
            ['code' => 'RA-LIMBANGAN', 'role' => Counterparty::ROLE_SCHOOL, 'name' => "RA Ma'arif Limbangan", 'aliases' => ["RA Ma'arif Limbangan"]],
            ['code' => 'RA-MASITOH-10', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'RA Masitoh 10 Padangjaya', 'aliases' => ['RA Masitoh 10 Padangjaya']],
            ['code' => 'RA-MASITOH-GIN', 'role' => Counterparty::ROLE_SCHOOL, 'name' => 'RA Masitoh Gintungreja', 'aliases' => ['RA Masitoh Gintungreja']],
        ];

        foreach ($counterparties as $cpData) {
            $cp = Counterparty::withoutGlobalScopes()->firstOrCreate(
                ['organization_id' => $orgId, 'code' => $cpData['code']],
                [
                    'role' => $cpData['role'],
                    'name' => $cpData['name'],
                    'is_active' => true,
                ]
            );

            foreach ($cpData['aliases'] as $alias) {
                CounterpartyAlias::firstOrCreate(
                    [
                        'organization_id' => $orgId,
                        'counterparty_id' => $cp->id,
                        'alias_name' => $alias,
                    ],
                    ['source' => CounterpartyAlias::SOURCE_MANUAL]
                );
            }
        }
    }

    /**
     * @param  array<string, Account>  $coaByCode
     */
    private function seedJuliTransactionCategories(int $orgId, array $coaByCode): void
    {
        $categories = [
            ['code' => 'IN-SK-LEGALISIR', 'name' => 'Pendapatan Pembuatan & Legalisir SK', 'direction' => TransactionCategory::DIRECTION_IN, 'cash_flow_section' => 'operating_in', 'credit' => '4110', 'description' => 'Kode legacy 4101 & 4103'],
            ['code' => 'IN-BATIK', 'name' => 'Pendapatan Penjualan Batik Siswa & Guru', 'direction' => TransactionCategory::DIRECTION_IN, 'cash_flow_section' => 'operating_in', 'credit' => '4120', 'description' => 'Kode legacy 4104 & 4105'],
            ['code' => 'IN-BUKU', 'name' => 'Pendapatan Penjualan Buku ke-NU-an', 'direction' => TransactionCategory::DIRECTION_IN, 'cash_flow_section' => 'operating_in', 'credit' => '4120', 'description' => 'Kode legacy 4107'],
            ['code' => 'IN-MOPDIK', 'name' => 'Pendapatan MOPDIK 2026', 'direction' => TransactionCategory::DIRECTION_IN, 'cash_flow_section' => 'operating_in', 'credit' => '4130', 'description' => 'Kode legacy 4110'],
            ['code' => 'IN-LAIN-LAIN', 'name' => 'Pendapatan Lain-lain Non-Bunga', 'direction' => TransactionCategory::DIRECTION_IN, 'cash_flow_section' => 'operating_in', 'credit' => '4300', 'description' => 'Kode legacy 4116 (non-bunga, non-transfer)'],
            ['code' => 'OUT-GAJI', 'name' => 'Beban Gaji & BPJS Karyawan', 'direction' => TransactionCategory::DIRECTION_OUT, 'cash_flow_section' => 'operating_out', 'debit' => '5110', 'description' => 'Kode legacy 5102 & 5105'],
            ['code' => 'OUT-PENGADAAN', 'name' => 'Beban Pengadaan Barang (Batik & Buku)', 'direction' => TransactionCategory::DIRECTION_OUT, 'cash_flow_section' => 'operating_out', 'debit' => '5400', 'description' => 'Kode legacy 3110..3300'],
            ['code' => 'OUT-RAPAT-KEGIATAN', 'name' => 'Beban Rapat, Sosial & Kegiatan', 'direction' => TransactionCategory::DIRECTION_OUT, 'cash_flow_section' => 'operating_out', 'debit' => '5120', 'description' => 'Kode legacy 5114, 5157, 5159, 5167, 5174, 4126'],
            ['code' => 'OUT-KONTRIBUSI', 'name' => 'Beban Kontribusi Kelembagaan ke PCNU', 'direction' => TransactionCategory::DIRECTION_OUT, 'cash_flow_section' => 'operating_out', 'debit' => '5130', 'description' => 'Kode legacy 5172'],
            ['code' => 'OUT-ALOKASI-DANA', 'name' => 'Realisasi Penyaluran Dana Alokasi', 'direction' => TransactionCategory::DIRECTION_OUT, 'cash_flow_section' => 'restricted_fund', 'debit' => '2110', 'description' => 'Kode legacy 21xx/22xx ke Subledger Dana'],
        ];

        foreach ($categories as $c) {
            $debitId = isset($c['debit'], $coaByCode[$c['debit']]) ? $coaByCode[$c['debit']]->id : null;
            $creditId = isset($c['credit'], $coaByCode[$c['credit']]) ? $coaByCode[$c['credit']]->id : null;

            TransactionCategory::withoutGlobalScopes()->updateOrCreate(
                ['organization_id' => $orgId, 'code' => $c['code']],
                [
                    'name' => $c['name'],
                    'direction' => $c['direction'],
                    'cash_flow_section' => $c['cash_flow_section'],
                    'default_debit_account_id' => $debitId,
                    'default_credit_account_id' => $creditId,
                    'description' => $c['description'],
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * @param  array<string, Account>  $coaByCode
     */
    private function seedJuliFunds(int $orgId, array $coaByCode): void
    {
        $progKurikulum = Program::withoutGlobalScopes()
            ->where('organization_id', $orgId)
            ->where('code', 'PROG-KURIKULUM')
            ->first();

        $activeFunds = [
            ['code' => 'FND-2204-ASAS24', 'legacy_code' => '2204', 'name' => 'Alokasi Ops PAS ASAS MI 2024/2025', 'coa' => '2120', 'year' => '2024/2025', 'budget' => '54126786.20'],
            ['code' => 'FND-2206-MOD2-24', 'legacy_code' => '2206', 'name' => 'Alokasi Ops Modul II 2024/2025', 'coa' => '2110', 'year' => '2024/2025', 'budget' => '48068760.00'],
            ['code' => 'FND-2210-PAT-24', 'legacy_code' => '2210', 'name' => 'Alokasi Ops PAT MI 2024/2025', 'coa' => '2130', 'year' => '2024/2025', 'budget' => '44468470.00'],
            ['code' => 'FND-2211-MOD1-25', 'legacy_code' => '2211', 'name' => 'Alokasi Ops Modul I 2025/2026', 'coa' => '2110', 'year' => '2025/2026', 'budget' => '22566242.00'],
            ['code' => 'FND-2214-ASAS-25', 'legacy_code' => '2214', 'name' => 'Alokasi Ops ASAS MI 2025/2026', 'coa' => '2120', 'year' => '2025/2026', 'budget' => '200213118.00'],
            ['code' => 'FND-2215-SK-2025', 'legacy_code' => '2215', 'name' => 'Alokasi Ops SK 2025', 'coa' => '2150', 'year' => '2025/2026', 'budget' => '64862500.00'],
            ['code' => 'FND-2216-MOD2-25', 'legacy_code' => '2216', 'name' => 'Alokasi Ops Modul II 2025/2026', 'coa' => '2110', 'year' => '2025/2026', 'budget' => '443581250.00'],
            ['code' => 'FND-2217-LKS2-25', 'legacy_code' => '2217', 'name' => 'Alokasi Ops LKS Ke-NU-an II MTs 2025/2026', 'coa' => '2140', 'year' => '2025/2026', 'budget' => '9000000.00'],
            ['code' => 'FND-2218-PATUM-25', 'legacy_code' => '2218', 'name' => 'Alokasi Ops PAT & UM ke-NU-an MI 2025/2026', 'coa' => '2130', 'year' => '2025/2026', 'budget' => '17232412.00'],
            ['code' => 'FND-2220-PAT15-25', 'legacy_code' => '2220', 'name' => 'Alokasi Ops PAT MI kls 1-5 2025/2026', 'coa' => '2130', 'year' => '2025/2026', 'budget' => '233793700.00'],
            ['code' => 'FND-2221-SK-26', 'legacy_code' => '2221', 'name' => 'Alokasi Ops SK Guru 2026 (Porsi 50%)', 'coa' => '2150', 'year' => '2026/2027', 'budget' => '22550000.00'],
            ['code' => 'FND-SAKOMA', 'legacy_code' => '4126', 'name' => 'Dana Kegiatan SAKOMA PC LP Ma\'arif', 'coa' => '2150', 'year' => '2025/2026', 'budget' => '25502240.00'],
            ['code' => 'FND-HIST-BRIVA', 'legacy_code' => '21xx', 'name' => 'Akumulasi Alokasi Ops Historis (2016–2025)', 'coa' => '2150', 'year' => '2016/2025', 'budget' => '1022828693.80'],
        ];

        foreach ($activeFunds as $f) {
            $acc = $coaByCode[$f['coa']] ?? null;
            if (! $acc || in_array($acc->code, Fund::RESERVED_NON_FUND_ACCOUNT_CODES, true)) {
                continue;
            }

            Fund::withoutGlobalScopes()->updateOrCreate(
                ['organization_id' => $orgId, 'code' => $f['code']],
                [
                    'name' => $f['name'],
                    'fund_type' => Fund::TYPE_RESTRICTED,
                    'account_id' => $acc->id,
                    'program_id' => $progKurikulum?->id,
                    'academic_year' => $f['year'],
                    'legacy_code' => $f['legacy_code'],
                    'budget_amount' => $f['budget'],
                    'description' => "Golden baseline Juli 2026 (kode legacy {$f['legacy_code']})",
                    'status' => Fund::STATUS_ACTIVE,
                    'is_active' => true,
                ]
            );
        }
    }

    /**
     * @param  array<string, Account>  $coaByCode
     */
    private function seedJuliBillingTypes(int $orgId, array $coaByCode): void
    {
        $accReceivable = $coaByCode['1210'] ?? null;
        $accRevenueModul = $coaByCode['4120'] ?? ($coaByCode['4100'] ?? null);
        $accAsas = $coaByCode['2120'] ?? null;

        if (! $accReceivable || ! $accRevenueModul) {
            return;
        }

        $billingTypes = [
            ['code' => 'AR_1314_MODUL2_2526', 'name' => 'Piutang Modul II 2025/2026 (Kode 1314)', 'category' => BillingCategory::MANDATORY_CONTRIBUTION, 'cycle' => BillingCycle::SEMESTER, 'target' => $accRevenueModul->id],
            ['code' => 'AR_1315_LKS2_MTS_2526', 'name' => 'Piutang LKS ke-NU-an II MTs 2025/2026 (Kode 1315)', 'category' => BillingCategory::MANDATORY_CONTRIBUTION, 'cycle' => BillingCycle::SEMESTER, 'target' => $accRevenueModul->id],
            ['code' => 'AR_1316_PAT_UM_2526', 'name' => 'Piutang PAT & UM ke-NU-an MI 2025/2026 (Kode 1316)', 'category' => BillingCategory::MANDATORY_CONTRIBUTION, 'cycle' => BillingCycle::SEMESTER, 'target' => $accRevenueModul->id],
            ['code' => 'AR_1317_PAT15_2526', 'name' => 'Piutang PAT Kelas 1-5 2025/2026 (Kode 1317)', 'category' => BillingCategory::MANDATORY_CONTRIBUTION, 'cycle' => BillingCycle::SEMESTER, 'target' => $accRevenueModul->id],
            ['code' => 'AR_HIST_PRE_BRIVA', 'name' => 'Piutang Historis Sebelum BRIVA (2016–2020)', 'category' => BillingCategory::INCIDENTAL, 'cycle' => BillingCycle::ONE_TIME, 'target' => $accRevenueModul->id],
            ['code' => 'AR_HIST_POST_BRIVA', 'name' => 'Piutang Historis Setelah BRIVA (2021–2025)', 'category' => BillingCategory::INCIDENTAL, 'cycle' => BillingCycle::ONE_TIME, 'target' => $accRevenueModul->id],
        ];

        foreach ($billingTypes as $bt) {
            BillingType::withoutGlobalScopes()->updateOrCreate(
                ['organization_id' => $orgId, 'code' => $bt['code']],
                [
                    'name' => $bt['name'],
                    'category' => $bt['category'],
                    'billing_cycle' => $bt['cycle'],
                    'target_account_id' => $bt['target'],
                    'receivable_account_id' => $accReceivable->id,
                    'revenue_recognition_mode' => RevenueRecognitionMode::FULL_ACCRUAL,
                    'description' => 'BillingType golden baseline Juli 2026',
                    'is_active' => true,
                ]
            );
        }
    }
}
