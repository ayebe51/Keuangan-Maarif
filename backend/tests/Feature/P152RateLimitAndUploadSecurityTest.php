<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Accounting\Models\Account;
use App\Domain\Bank\Models\BankAccount;
use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

class P152RateLimitAndUploadSecurityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $admin;

    private BankAccount $bankAccount;

    /** @var array<int, string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        RateLimiter::clear('test');
        $this->seed(RbacSeeder::class);

        $this->org = Organization::create([
            'code' => 'P152-ORG',
            'name' => 'P152 Security Org',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $this->admin = User::create([
            'organization_id' => $this->org->id,
            'name' => 'Admin P152',
            'email' => 'p152.admin@test.local',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $this->admin->assignRole(Role::ACCOUNTING_ADMIN);

        $acc = Account::create([
            'organization_id' => $this->org->id,
            'code' => '1120',
            'name' => 'Bank BRI 308',
            'account_type' => Account::TYPE_ASSET,
            'normal_balance' => Account::BALANCE_DEBIT,
            'is_postable' => true,
            'is_active' => true,
        ]);

        $this->bankAccount = BankAccount::create([
            'organization_id' => $this->org->id,
            'account_id' => $acc->id,
            'bank_name' => 'Bank BRI',
            'account_number' => '0106-308-P152',
            'account_name' => 'BRI P152',
            'type' => 'giro',
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_ph_p15_02_login_rate_limiter_blocks_bruteforce_without_starving_other_accounts(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'email' => 'attacker.p152@test.local',
                'password' => 'wrong-secret',
            ])->assertStatus(422);
        }

        $throttled = $this->postJson('/api/v1/auth/login', [
            'email' => 'attacker.p152@test.local',
            'password' => 'wrong-secret',
        ]);
        $throttled->assertStatus(429)
            ->assertJsonPath('error', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');

        // Separate email key can still authenticate normally
        $this->postJson('/api/v1/auth/login', [
            'email' => $this->admin->email,
            'password' => 'password123',
        ])->assertOk()->assertJsonStructure(['token']);
    }

    public function test_ph_p15_03_sanctum_token_expiration_and_heavy_endpoint_rate_limits(): void
    {
        $this->assertSame(480, config('sanctum.expiration'));

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $this->admin->email,
            'password' => 'password123',
        ])->assertOk();

        $token = (string) $login->json('token');

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertOk();

        // Advance clock past 480-minute Sanctum expiration
        $this->travel(481)->minutes();
        app('auth')->forgetGuards();

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/auth/me')
            ->assertStatus(401);

        $this->travelBack();

        Sanctum::actingAs($this->admin);
        TenantContext::setTenantId((int) $this->org->id);

        // Bank import throttle (15/min): 16th request returns 429
        for ($i = 1; $i <= 15; $i++) {
            $this->postJson('/api/v1/bank-imports', [])->assertStatus(422);
        }
        $this->postJson('/api/v1/bank-imports', [])
            ->assertStatus(429)
            ->assertJsonPath('error', 'TOO_MANY_REQUESTS');

        // Batch mutation throttle (20/min): 21st request returns 429
        for ($i = 1; $i <= 20; $i++) {
            $this->postJson('/api/v1/transactions/classify-batch', [])->assertStatus(422);
        }
        $this->postJson('/api/v1/business-transactions/auto-post-batch', ['limit' => 1])
            ->assertStatus(429)
            ->assertJsonPath('error', 'TOO_MANY_REQUESTS');

        // Report export throttle (30/min): 31st request returns 429
        for ($i = 1; $i <= 30; $i++) {
            $this->getJson('/api/v1/reports/unknown-report/export?format=pdf')->assertStatus(422);
        }
        $this->getJson('/api/v1/reports/unknown-report/export?format=pdf')
            ->assertStatus(429)
            ->assertJsonPath('error', 'TOO_MANY_REQUESTS');
    }

    public function test_ph_p15_04_xlsx_upload_blocks_macros_xxe_excess_entries_and_zip_bombs(): void
    {
        Sanctum::actingAs($this->admin);
        TenantContext::setTenantId((int) $this->org->id);

        // 1. Macro workbook disguised as .xlsx (contains xl/vbaProject.bin)
        $macroPath = $this->createZipXlsx('macro_masked.xlsx', [
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            'xl/vbaProject.bin' => 'FAKE-VBA-PAYLOAD',
            'xl/worksheets/sheet1.xml' => '<worksheet><sheetData/></worksheet>',
        ]);
        $this->postJson('/api/v1/bank-imports', [
            'bank_account_id' => $this->bankAccount->id,
            'file' => new UploadedFile($macroPath, 'macro_masked.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        // 2. XXE / DOCTYPE declaration inside worksheet XML
        $xxePath = $this->createZipXlsx('xxe_attempt.xlsx', [
            'xl/workbook.xml' => '<workbook><sheets><sheet name="BRI" sheetId="1" r:id="rId1" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><worksheet><sheetData><row r="1"><c r="A1"><v>&xxe;</v></c></row></sheetData></worksheet>',
        ]);
        $this->postJson('/api/v1/bank-imports', [
            'bank_account_id' => $this->bankAccount->id,
            'file' => new UploadedFile($xxePath, 'xxe_attempt.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        // 3. Zip Bomb entry (>25MB uncompressed sheet XML compressed cleanly to a few KB)
        $bombPath = $this->createZipXlsx('zip_bomb.xlsx', [
            'xl/worksheets/sheet1.xml' => '<worksheet><sheetData>'.str_repeat(' ', 26 * 1024 * 1024).'</sheetData></worksheet>',
        ]);
        $this->postJson('/api/v1/bank-imports', [
            'bank_account_id' => $this->bankAccount->id,
            'file' => new UploadedFile($bombPath, 'zip_bomb.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        // 4. Excessive ZIP entries (>500)
        $manyEntries = ['xl/worksheets/sheet1.xml' => '<worksheet><sheetData/></worksheet>'];
        for ($i = 1; $i <= 505; $i++) {
            $manyEntries["xl/dummy/f{$i}.xml"] = '<x/>';
        }
        $excessPath = $this->createZipXlsx('excess_entries.xlsx', $manyEntries);
        $this->postJson('/api/v1/bank-imports', [
            'bank_account_id' => $this->bankAccount->id,
            'file' => new UploadedFile($excessPath, 'excess_entries.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertStatus(422)->assertJsonPath('error', 'INVALID_BANK_STATEMENT_FORMAT');

        // 5. Genuine valid XLSX continues to succeed normally (201)
        $validPath = $this->createValidXlsx('valid_p152.xlsx');
        $this->postJson('/api/v1/bank-imports', [
            'bank_account_id' => $this->bankAccount->id,
            'file' => new UploadedFile($validPath, 'valid_p152.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true),
        ])->assertStatus(201);
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function createZipXlsx(string $filename, array $entries): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('p152_').'_'.$filename;
        $this->tempFiles[] = $path;

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }

    private function createValidXlsx(string $filename): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('p152_').'_'.$filename;
        $this->tempFiles[] = $path;

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('GIRO 308');
        $sheet->fromArray([
            ['Tanggal', 'Keterangan', 'Debet', 'Kredit', 'Saldo'],
            ['2026-07-15', 'Setoran Valid P152', '', '500.000,00', '500.000,00'],
        ]);

        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }
}
