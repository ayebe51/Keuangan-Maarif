<?php

namespace Tests\Feature;

use App\Domain\Bank\Models\BankAccount;
use App\Domain\Bank\Models\BankImport;
use App\Domain\Bank\Models\BankRawSource;
use App\Domain\Bank\Models\BankTransaction;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\OrganizationSeeder;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class P145IdempotentBankImportTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $superAdmin;

    private User $admin;

    private BankAccount $account308;

    private BankAccount $account304;

    /** @var array<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();

        $this->seed(RbacSeeder::class);
        $this->seed(OrganizationSeeder::class);
        $this->seed(CoaSeeder::class);
        $this->seed(MasterDataSeeder::class);

        $this->org = Organization::where('code', 'LP-MAARIF-CLP')->firstOrFail();
        $this->superAdmin = User::where('email', 'superadmin@maarif.org')->firstOrFail();
        $this->admin = User::where('email', 'admin@maarif-cilacap.org')->firstOrFail();
        $this->account308 = BankAccount::where('account_number', '0106-01-000308-30-8')->firstOrFail();
        $this->account304 = BankAccount::where('account_number', '0106-01-000304-30-0')->firstOrFail();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        TenantContext::reset();
        parent::tearDown();
    }

    private function makeCsvFile(string $filename, array $headers, array $rows): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p145_'.uniqid().'_'.$filename;
        $lines = [implode(';', $headers)];
        foreach ($rows as $row) {
            $lines[] = implode(';', $row);
        }
        file_put_contents($path, implode("\n", $lines));
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Build a multi-sheet OpenXML XLSX workbook cleanly for parser & R14/L3 tests.
     *
     * @param  array<int, array{name: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}>  $sheets
     */
    private function makeXlsxFile(string $filename, array $sheets): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p145_'.uniqid().'_'.$filename;
        $this->tempFiles[] = $path;

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $overrides = '';
        $wbRelsXml = '';
        $sheetsXml = '';
        $sharedStrings = [];
        $ssMap = [];

        $ssIdx = function (string $val) use (&$sharedStrings, &$ssMap): int {
            if (! isset($ssMap[$val])) {
                $ssMap[$val] = count($sharedStrings);
                $sharedStrings[] = $val;
            }

            return $ssMap[$val];
        };

        foreach ($sheets as $i => $sheet) {
            $num = $i + 1;
            $rId = "rId{$num}";
            $overrides .= '<Override PartName="/xl/worksheets/sheet'.$num.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wbRelsXml .= '<Relationship Id="'.$rId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$num.'.xml"/>';
            $sheetsXml .= '<sheet name="'.htmlspecialchars($sheet['name']).'" sheetId="'.$num.'" r:id="'.$rId.'"/>';

            $rowsXml = '<row r="1">';
            foreach ($sheet['headers'] as $c => $hdr) {
                $col = chr(65 + $c);
                $rowsXml .= '<c r="'.$col.'1" t="s"><v>'.$ssIdx((string) $hdr).'</v></c>';
            }
            $rowsXml .= '</row>';

            foreach ($sheet['rows'] as $rOffset => $dataRow) {
                $rNum = $rOffset + 2;
                $rowsXml .= '<row r="'.$rNum.'">';
                foreach ($dataRow as $c => $val) {
                    $col = chr(65 + $c);
                    if (is_numeric($val)) {
                        $rowsXml .= '<c r="'.$col.$rNum.'"><v>'.$val.'</v></c>';
                    } else {
                        $rowsXml .= '<c r="'.$col.$rNum.'" t="s"><v>'.$ssIdx((string) $val).'</v></c>';
                    }
                }
                $rowsXml .= '</row>';
            }

            $zip->addFromString(
                "xl/worksheets/sheet{$num}.xml",
                '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$rowsXml.'</sheetData></worksheet>'
            );
        }

        $ssRelId = 'rId'.(count($sheets) + 1);
        $wbRelsXml .= '<Relationship Id="'.$ssRelId.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>';

        $zip->addFromString(
            '[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'.$overrides.'<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/></Types>'
        );
        $zip->addFromString(
            '_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>'
        );
        $zip->addFromString(
            'xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$wbRelsXml.'</Relationships>'
        );
        $zip->addFromString(
            'xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>'.$sheetsXml.'</sheets></workbook>'
        );

        $ssItems = '';
        foreach ($sharedStrings as $s) {
            $ssItems .= '<si><t>'.htmlspecialchars($s).'</t></si>';
        }
        $zip->addFromString(
            'xl/sharedStrings.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="'.count($sharedStrings).'" uniqueCount="'.count($sharedStrings).'">'.$ssItems.'</sst>'
        );
        $zip->close();

        return $path;
    }

    public function test_sec_p14_16_superadmin_context_and_idempotent_identical_or_renamed_uploads(): void
    {
        // GAP-P14-05b: SUPER_ADMIN (organization_id = null) with X-Organization-ID succeeds
        $this->assertNull($this->superAdmin->organization_id);

        $csvPath = $this->makeCsvFile('giro_308.csv', [
            'Tanggal', 'Keterangan', 'Debet', 'Kredit', 'Saldo',
        ], [
            ['2026-07-01', 'Setoran SPP MI Darwata', '', '1.250.000,00', '1.250.000,00'],
            ['2026-07-02', 'Biaya Administrasi Bank', '6.500,00', '', '1.243.500,00'],
        ]);

        // Also simulate PHP real multipart .tmp path while client extension is .csv
        $tmpRealPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'php'.uniqid().'.tmp';
        copy($csvPath, $tmpRealPath);
        $this->tempFiles[] = $tmpRealPath;

        Sanctum::actingAs($this->superAdmin);
        $first = $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($tmpRealPath, 'giro_308.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
        ], ['X-Organization-ID' => $this->org->id]);

        $first->assertStatus(201)
            ->assertJsonPath('data.imported_rows', 2)
            ->assertJsonPath('data.skipped_rows', 0);
        $this->assertSame(2, BankTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());

        // Exact same file re-uploaded -> 409 DUPLICATE_IMPORT
        $dupSame = $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($csvPath, 'giro_308.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
        ], ['X-Organization-ID' => $this->org->id]);

        $dupSame->assertStatus(409)->assertJsonPath('error', 'DUPLICATE_IMPORT');

        // Renamed copy with identical SHA-256 content -> still 409 DUPLICATE_IMPORT
        $renamedPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p145_renamed_'.uniqid().'.csv';
        copy($csvPath, $renamedPath);
        $this->tempFiles[] = $renamedPath;

        $dupRenamed = $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($renamedPath, 'copy_giro_308_final_v2.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
        ], ['X-Organization-ID' => $this->org->id]);

        $dupRenamed->assertStatus(409)->assertJsonPath('error', 'DUPLICATE_IMPORT');
        $this->assertSame(2, BankTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());

        // Explicit allow_duplicate_file: true skips already-imported rows (0 new financial duplicates)
        $retryOverride = $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($renamedPath, 'copy_giro_308_final_v2.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
            'allow_duplicate_file' => true,
        ], ['X-Organization-ID' => $this->org->id]);

        $retryOverride->assertStatus(201)
            ->assertJsonPath('data.imported_rows', 0)
            ->assertJsonPath('data.skipped_rows', 2);
        $this->assertSame(2, BankTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());

        // Same file bytes for a DIFFERENT bank account (workbook multi-sheet pattern) -> allowed 201
        $otherAccount = $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($csvPath, 'giro_304.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account304->id,
        ], ['X-Organization-ID' => $this->org->id]);
        $otherAccount->assertStatus(201)->assertJsonPath('data.imported_rows', 2);
    }

    public function test_sec_p14_17a_overlapping_rows_across_batches_never_duplicate_transactions(): void
    {
        Sanctum::actingAs($this->admin);

        $batch1 = $this->makeCsvFile('july_part1.csv', [
            'Tanggal', 'Keterangan', 'Debet', 'Kredit', 'Saldo',
        ], [
            ['2026-07-05', 'Setoran Awal Madrasah A', '', '500.000,00', '500.000,00'],
            ['2026-07-06', 'Pembayaran Honorarium', '150.000,00', '', '350.000,00'],
        ]);

        $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($batch1, 'july_part1.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
        ])->assertStatus(201)->assertJsonPath('data.imported_rows', 2);

        $batch2 = $this->makeCsvFile('july_overlap.csv', [
            'Tanggal', 'Keterangan', 'Debet', 'Kredit', 'Saldo',
        ], [
            ['2026-07-05', 'Setoran Awal Madrasah A', '', '500.000,00', '500.000,00'],
            ['2026-07-06', 'Pembayaran Honorarium', '150.000,00', '', '350.000,00'],
            ['2026-07-07', 'Setoran Tambahan Madrasah B', '', '750.000,00', '1.100.000,00'],
            ['2026-07-08', 'Biaya Transfer Bank', '6.500,00', '', '1.093.500,00'],
        ]);

        $resp2 = $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($batch2, 'july_overlap.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
        ]);

        $resp2->assertStatus(201)
            ->assertJsonPath('data.total_rows', 4)
            ->assertJsonPath('data.imported_rows', 2)
            ->assertJsonPath('data.skipped_rows', 2);

        $this->assertSame(4, BankTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());
        $this->assertSame(2, BankRawSource::withoutGlobalScopes()->where('organization_id', $this->org->id)->where('status', BankRawSource::STATUS_DUPLICATE)->count());
    }

    public function test_sec_p14_18_forbidden_extensions_corrupt_files_and_r14_l3_rincian_makmur_rejected(): void
    {
        Sanctum::actingAs($this->admin);

        // 1. Forbidden file extensions (.php, .exe, .html) -> 415 UNSUPPORTED_BANK_FORMAT
        foreach (['payload.php', 'malware.exe', 'phish.html'] as $badName) {
            $badFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p145_'.uniqid().'_'.$badName;
            file_put_contents($badFile, '<?php echo "bad";');
            $this->tempFiles[] = $badFile;

            $this->postJson('/api/v1/bank-imports', [
                'file' => new UploadedFile($badFile, $badName, 'text/plain', null, true),
                'bank_account_id' => $this->account308->id,
            ])->assertStatus(415)->assertJsonPath('error', 'UNSUPPORTED_BANK_FORMAT');
        }

        // 2. Empty file, HTML disguised as .csv, binary disguised as .csv, corrupt non-ZIP .xlsx -> 422
        $emptyCsv = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p145_empty_'.uniqid().'.csv';
        file_put_contents($emptyCsv, '');
        $this->tempFiles[] = $emptyCsv;
        $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($emptyCsv, 'empty.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        $htmlCsv = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p145_html_'.uniqid().'.csv';
        file_put_contents($htmlCsv, '<html><body><script>alert(1)</script></body></html>');
        $this->tempFiles[] = $htmlCsv;
        $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($htmlCsv, 'fake.csv', 'text/csv', null, true),
            'bank_account_id' => $this->account308->id,
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        $corruptXlsx = sys_get_temp_dir().DIRECTORY_SEPARATOR.'p145_corrupt_'.uniqid().'.xlsx';
        file_put_contents($corruptXlsx, 'NOT_A_VALID_ZIP_OPENXML_FILE');
        $this->tempFiles[] = $corruptXlsx;
        $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($corruptXlsx, 'corrupt.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'bank_account_id' => $this->account308->id,
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        // 3. Workbook containing ONLY out-of-scope R14/L3 sheet ('RINCIAN MAKMUR') -> 422, 0 transactions
        $r14OnlyXlsx = $this->makeXlsxFile('rincian_makmur_only.xlsx', [
            [
                'name' => 'RINCIAN MAKMUR',
                'headers' => ['Tanggal', 'Keterangan', 'Debet', 'Kredit', 'Saldo'],
                'rows' => [
                    [46204, 'Transaksi Terlarang Makmur', '', 1000000, 1000000],
                ],
            ],
        ]);

        $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($r14OnlyXlsx, 'rincian_makmur_only.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'bank_account_id' => $this->account308->id,
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');
        $this->assertSame(0, BankTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());

        // 4. Multi-sheet workbook containing RINCIAN MAKMUR + valid REKAP REK GIRO 308:
        //    - Explicit sheet_name='RINCIAN MAKMUR' rejected 422
        //    - Standard upload excludes RINCIAN MAKMUR completely and imports only Giro 308
        $multiXlsx = $this->makeXlsxFile('multi_with_r14.xlsx', [
            [
                'name' => 'RINCIAN MAKMUR',
                'headers' => ['Tanggal', 'Keterangan', 'Debet', 'Kredit', 'Saldo'],
                'rows' => [
                    [46204, 'Should Never Import', '', 9999999, 9999999],
                ],
            ],
            [
                'name' => 'REKAP REK GIRO 308',
                'headers' => ['Tanggal', 'Keterangan', 'Debet', 'Kredit', 'Saldo'],
                'rows' => [
                    [46204, 'Bunga Giro Juli 2026', '', 250000, 250000],
                ],
            ],
        ]);

        $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($multiXlsx, 'multi_with_r14.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'bank_account_id' => $this->account308->id,
            'sheet_name' => 'RINCIAN MAKMUR',
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        $cleanImport = $this->postJson('/api/v1/bank-imports', [
            'file' => new UploadedFile($multiXlsx, 'multi_with_r14.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
            'bank_account_id' => $this->account308->id,
        ]);

        $cleanImport->assertStatus(201)->assertJsonPath('data.imported_rows', 1);
        $this->assertSame(1, BankTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->count());
        $imported = BankTransaction::withoutGlobalScopes()->where('organization_id', $this->org->id)->firstOrFail();
        $this->assertSame('BUNGA GIRO JULI 2026', $imported->description);
        $this->assertNull(BankImport::withoutGlobalScopes()->where('filename', 'rincian_makmur_only.xlsx')->where('status', 'done')->first());
    }
}
