<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\Organization\Models\Organization;
use App\Domain\Organization\Models\Role;
use App\Domain\Organization\Services\TenantContext;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class P153SecurityHeadersAndCorsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $this->seed(RbacSeeder::class);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        parent::tearDown();
    }

    public function test_ph_p15_05_api_and_web_responses_include_hardened_security_headers(): void
    {
        $org = Organization::create([
            'code' => 'P153-ORG',
            'name' => 'P153 Security Headers Org',
            'type' => 'cabang',
            'is_active' => true,
        ]);

        $admin = User::create([
            'organization_id' => $org->id,
            'name' => 'Admin P153',
            'email' => 'p153.admin@test.local',
            'password' => Hash::make('password123'),
            'is_active' => true,
        ]);
        $admin->assignRole(Role::ACCOUNTING_ADMIN);

        Sanctum::actingAs($admin);
        TenantContext::setTenantId((int) $org->id);

        $apiRes = $this->getJson('/api/v1/auth/me');
        $apiRes->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none')
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('X-Correlation-ID');

        $csp = (string) $apiRes->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'none'", $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);

        $cacheControl = (string) $apiRes->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);

        $permissionsPolicy = (string) $apiRes->headers->get('Permissions-Policy');
        $this->assertStringContainsString('camera=()', $permissionsPolicy);
        $this->assertStringContainsString('microphone=()', $permissionsPolicy);

        // Plain HTTP test request should not force HSTS
        $this->assertFalse($apiRes->headers->has('Strict-Transport-Security'));

        // Framework health route /up receives web security headers
        $upRes = $this->get('/up');
        $upRes->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
        $webCsp = (string) $upRes->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("default-src 'self'", $webCsp);
        $this->assertStringContainsString("object-src 'none'", $webCsp);
    }

    public function test_ph_p15_06_cors_exposed_headers_and_conditional_hsts_behavior(): void
    {
        $exposed = config('cors.exposed_headers', []);
        $this->assertContains('Content-Disposition', $exposed);
        $this->assertContains('X-Correlation-ID', $exposed);
        $this->assertContains('Retry-After', $exposed);

        // CORS preflight & actual cross-origin GET expose required headers
        $preflight = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'GET',
        ])->options('/api/v1/auth/me');
        $preflight->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');

        $crossOriginGet = $this->withHeaders([
            'Origin' => 'http://localhost:5173',
        ])->getJson('/api/v1/auth/me');
        $crossOriginGet->assertStatus(401)
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');

        $exposeHeader = strtolower((string) $crossOriginGet->headers->get('Access-Control-Expose-Headers'));
        $this->assertStringContainsString('content-disposition', $exposeHeader);
        $this->assertStringContainsString('x-correlation-id', $exposeHeader);
        $this->assertStringContainsString('retry-after', $exposeHeader);

        // HTTPS request receives Strict-Transport-Security header
        $httpsRes = $this->getJson('https://localhost/api/v1/auth/me');
        $httpsRes->assertStatus(401)
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }
}
