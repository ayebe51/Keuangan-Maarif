<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Bank\Enums\BankTransactionDirection;
use App\Domain\Bank\Exceptions\InvalidBankStatementFormatException;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Parsers\CsvBankStatementParser;
use App\Domain\Bank\Parsers\XlsxBankStatementParser;
use App\Domain\Bank\Services\BankImportService;
use App\Domain\Bank\Services\BankTransactionNormalizer;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class P20_3_OfficialBriAccountsAndParserTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->operator = User::factory()->create([
            'organization_id' => $this->org->id,
            'email' => 'op-p203@test.org',
            'is_active' => true,
        ]);
        $this->operator->assignRole(Role::findByName(Role::ACCOUNTING_OPERATOR, 'sanctum'));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_seeders_provide_official_15_digit_bri_account_numbers(): void
    {
        $numbers = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->orderBy('id')
            ->pluck('account_number')
            ->all();

        $this->assertContains('010601003863308', $numbers);
        $this->assertContains('010601002332304', $numbers);
        $this->assertContains('010601006013538', $numbers);
        $this->assertNotContains('0106-01-000308-30-8', $numbers);
        $this->assertNotContains('0106-01-000304-30-0', $numbers);
        $this->assertNotContains('0106-01-000538-53-8', $numbers);
    }

    public function test_xlsx_parser_matches_trailing_3_digits_and_blocks_account_mismatch(): void
    {
        $path = $this->createMultiSheetBriXlsx();

        try {
            $parser = new XlsxBankStatementParser;

            // Selecting Giro 304 (15 digits) picks "REKAP REK GIRO 304" (sheet 2), NOT sheet 1 ("0106" bug fixed)
            $rows304 = $parser->parse($path, ['account_number' => '010601002332304']);
            $this->assertCount(1, $rows304);
            $this->assertSame('REKAP REK GIRO 304', $rows304[0]['source_sheet']);
            $this->assertSame('500000', $rows304[0]['credit_raw']);

            // Importing file declaring 010601006013538 into target Giro 304 (010601002332304) fails closed
            $this->expectException(InvalidBankStatementFormatException::class);
            $parser->parse($path, [
                'account_number' => '010601002332304',
                'sheet_name' => 'REKAP REK TABUNGAN 538',
            ]);
        } finally {
            @unlink($path);
        }
    }

    public function test_csv_parser_blocks_mismatched_bri_account_in_preamble(): void
    {
        $csvPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p203_mismatch_test.csv';
        file_put_contents($csvPath, implode("\n", [
            'REKENING : 0106-01-006013-53-8 TABUNGAN BRI',
            'Tanggal;Keterangan;Debet;Kredit;Saldo',
            '2026-07-10;SETORAN MADRASAH;0;1500000;1500000',
        ]));

        try {
            $giro304 = BankAccount::withoutGlobalScopes()
                ->where('organization_id', $this->org->id)
                ->where('account_number', '010601002332304')
                ->firstOrFail();

            TenantContext::setTenantId((int) $this->org->id);
            $this->expectException(InvalidBankStatementFormatException::class);

            app(BankImportService::class)->importFile($csvPath, $giro304->id, $this->operator);
        } finally {
            @unlink($csvPath);
        }
    }

    public function test_normalizer_preserves_zero_balance_and_tags_unknown_sender_without_float_casts(): void
    {
        $normalizer = app(BankTransactionNormalizer::class);
        $giro308 = BankAccount::withoutGlobalScopes()
            ->where('organization_id', $this->org->id)
            ->where('account_number', '010601003863308')
            ->firstOrFail();

        $normalized = $normalizer->normalize((int) $this->org->id, (int) $giro308->id, [
            'date_raw' => '2026-07-08',
            'desc_raw' => 'TANPA NAMA BI-FAST',
            'debit_raw' => '0,00',
            'credit_raw' => '950.000,00',
            'balance_raw' => '0,00',
            'ref_raw' => null,
        ], 1);

        $this->assertSame(BankTransactionDirection::IN, $normalized['direction']);
        $this->assertSame('950000.00', $normalized['amount']);
        $this->assertSame('0.00', $normalized['balance_after']);
        $this->assertStringContainsString('UNKNOWN_SENDER', $normalized['description']);

        $csvParser = new CsvBankStatementParser;
        $this->assertInstanceOf(CsvBankStatementParser::class, $csvParser);
    }

    private function createMultiSheetBriXlsx(): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p203_multi_bri.xlsx';
        @unlink($path);

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>
  <Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
  <Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>
</Types>');

        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>
</Relationships>');

        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">
  <sheets>
    <sheet name="REKAP REK TABUNGAN 538" sheetId="1" r:id="rId1"/>
    <sheet name="REKAP REK GIRO 304" sheetId="2" r:id="rId2"/>
  </sheets>
</workbook>');

        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>
  <Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>
</Relationships>');

        $sheet1 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
  <row r="1"><c r="A1" t="inlineStr"><is><t>No. Rekening: 010601006013538</t></is></c></row>
  <row r="2"><c r="A2" t="inlineStr"><is><t>Tanggal</t></is></c><c r="B2" t="inlineStr"><is><t>Keterangan</t></is></c><c r="C2" t="inlineStr"><is><t>Debet</t></is></c><c r="D2" t="inlineStr"><is><t>Kredit</t></is></c><c r="E2" t="inlineStr"><is><t>Saldo</t></is></c></row>
  <row r="3"><c r="A3" t="inlineStr"><is><t>2026-07-05</t></is></c><c r="B3" t="inlineStr"><is><t>Setoran Tabungan</t></is></c><c r="C3"><v>0</v></c><c r="D3"><v>100000</v></c><c r="E3"><v>100000</v></c></row>
</sheetData></worksheet>';

        $sheet2 = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>
  <row r="1"><c r="A1" t="inlineStr"><is><t>No. Rekening: 010601002332304</t></is></c></row>
  <row r="2"><c r="A2" t="inlineStr"><is><t>Tanggal</t></is></c><c r="B2" t="inlineStr"><is><t>Keterangan</t></is></c><c r="C2" t="inlineStr"><is><t>Debet</t></is></c><c r="D2" t="inlineStr"><is><t>Kredit</t></is></c><c r="E2" t="inlineStr"><is><t>Saldo</t></is></c></row>
  <row r="3"><c r="A3" t="inlineStr"><is><t>2026-07-06</t></is></c><c r="B3" t="inlineStr"><is><t>Setoran Giro 304</t></is></c><c r="C3"><v>0</v></c><c r="D3"><v>500000</v></c><c r="E3"><v>500000</v></c></row>
</sheetData></worksheet>';

        $zip->addFromString('xl/worksheets/sheet1.xml', $sheet1);
        $zip->addFromString('xl/worksheets/sheet2.xml', $sheet2);
        $zip->close();

        return $path;
    }
}
