<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Karyawan;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use DatabaseTransactions;

    public function test_sanctum_token_expiration_is_configured(): void
    {
        $expiration = config('sanctum.expiration');

        $this->assertNotNull($expiration);
        $this->assertIsInt($expiration);
        $this->assertGreaterThan(0, $expiration);
    }

    public function test_cors_uses_explicit_methods_and_headers(): void
    {
        $methods = config('cors.allowed_methods');
        $headers = config('cors.allowed_headers');

        $this->assertIsArray($methods);
        $this->assertNotContains('*', $methods);
        $this->assertContains('GET', $methods);
        $this->assertContains('POST', $methods);

        $this->assertIsArray($headers);
        $this->assertNotContains('*', $headers);
        $this->assertContains('Authorization', $headers);
        $this->assertContains('Content-Type', $headers);
    }

    public function test_security_headers_include_csp_and_disable_legacy_xss_protection(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertHeader('X-XSS-Protection', '0')
            ->assertHeader('Content-Security-Policy');

        $this->assertStringContainsString(
            "frame-ancestors 'none'",
            (string) $response->headers->get('Content-Security-Policy')
        );
    }

    public function test_user_creation_rejects_weak_password_and_karyawan_sync_avoids_default_password123(): void
    {
        $admin = User::where('role_name', 'Super Admin')->firstOrFail();
        Sanctum::actingAs($admin);

        // Weak password rejected
        $this->postJson('/api/users', [
            'name' => 'Weak Password User',
            'email' => 'weak_'.uniqid().'@bws.co.id',
            'password' => 'password123',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['password']);

        // Strong password accepted
        $strongEmail = 'strong_'.uniqid().'@bws.co.id';
        $this->postJson('/api/users', [
            'name' => 'Strong Password User',
            'email' => $strongEmail,
            'password' => 'StrongP@ss123!',
        ])->assertStatus(201);

        // Karyawan without password gets random password, NOT 'password123'
        $nik = 'KAR-SEC-'.uniqid();
        $karEmail = 'kar_'.uniqid().'@bws.co.id';
        $this->postJson('/api/karyawan', [
            'nik' => $nik,
            'nama' => 'Karyawan Random Pass',
            'email' => $karEmail,
            'departemen' => 'IT',
            'jabatan' => 'Staff',
            'st_kerja' => 'AKTIF',
        ])->assertStatus(201);

        $linkedUser = User::where('email', $karEmail)->firstOrFail();
        $this->assertFalse(Hash::check('password123', $linkedUser->password));
        $this->assertTrue(Karyawan::where('nik', $nik)->exists());
    }

    public function test_audit_export_neutralizes_csv_formula_injection(): void
    {
        $admin = User::where('role_name', 'Super Admin')->firstOrFail();
        Sanctum::actingAs($admin);

        AuditLog::create([
            'user_id' => $admin->id,
            'action' => '=cmd|\' /C calc\'!A0',
            'entity_type' => '+1+1',
            'entity_id' => 999,
            'ip_address' => '127.0.0.1',
        ]);

        $response = $this->get('/api/audit/export');
        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString("'=cmd|", $csv);
        $this->assertStringContainsString("'+1+1", $csv);
    }

    public function test_login_rate_limit_is_scoped_by_email_and_ip(): void
    {
        $ip = '10.10.20.30';
        $emailA = 'lockme@bws.co.id';
        $emailB = 'otheruser@bws.co.id';

        RateLimiter::clear('api-login-attempt:'.strtolower($emailA).'|'.$ip);
        RateLimiter::clear('api-login-attempt:'.strtolower($emailB).'|'.$ip);
        RateLimiter::clear('api-login-ip:'.$ip);

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/auth/login', [
                    'email' => $emailA,
                    'password' => 'WrongPassword!',
                ])->assertStatus(422);
        }

        // 6th attempt for emailA from same IP is rate limited (429)
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/auth/login', [
                'email' => $emailA,
                'password' => 'WrongPassword!',
            ])->assertStatus(429);

        // Different email from the same IP (office NAT) is NOT blocked (returns 422, not 429)
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/auth/login', [
                'email' => $emailB,
                'password' => 'WrongPassword!',
            ])->assertStatus(422);
    }
}
