<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Deployment restrictions (config/access.php):
 * - access.allowed_login_emails: only listed accounts may log in.
 * - access.restrict_logins: restrict logins even when the list is empty (fail closed).
 * - access.public_registration: false blocks POST /api/auth/register.
 * Outside production the defaults are "unrestricted" (existing behaviour);
 * with APP_ENV=production the defaults are restricted.
 */
class DeploymentAccessRestrictionTest extends TestCase
{
    private const PASSWORD = 'access-restriction-test-pass';

    private array $userIds = [];
    private string $allowedEmail;
    private string $otherEmail;

    protected function setUp(): void
    {
        parent::setUp();

        $suffix = uniqid();
        $this->allowedEmail = "allowlisted_{$suffix}@rajagiri.edu";
        $this->otherEmail = "notlisted_{$suffix}@rajagiri.edu";

        foreach ([$this->allowedEmail, $this->otherEmail] as $email) {
            $this->userIds[] = DB::table('users')->insertGetId([
                'name' => 'Access Restriction Test',
                'email' => $email,
                'password' => Hash::make(self::PASSWORD),
                'role' => 'coordinator',
                'permissions' => json_encode(['view-coordinator']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    protected function tearDown(): void
    {
        DB::table('audit_logs')->whereIn('user_id', $this->userIds)->delete();
        // Failed-login audit rows for the refused account have no user_id; match on e-mail.
        DB::table('audit_logs')->where('description', 'like', '%' . $this->otherEmail . '%')->delete();
        DB::table('users')->whereIn('id', $this->userIds)->delete();
        DB::table('users')->where('email', 'like', 'registertest_%@rajagiri.edu')->delete();
        parent::tearDown();
    }

    private function login(string $email)
    {
        return $this->postJson('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD]);
    }

    public function test_without_allowlist_every_valid_account_can_log_in(): void
    {
        config(['access.allowed_login_emails' => [], 'access.restrict_logins' => false]);

        $this->login($this->allowedEmail)->assertStatus(200)->assertJsonStructure(['access_token']);
        $this->login($this->otherEmail)->assertStatus(200)->assertJsonStructure(['access_token']);
    }

    public function test_allowlisted_account_can_log_in(): void
    {
        config(['access.allowed_login_emails' => [strtolower($this->allowedEmail)]]);

        $this->login($this->allowedEmail)->assertStatus(200)->assertJsonStructure(['access_token']);
    }

    public function test_allowlist_comparison_is_case_insensitive(): void
    {
        config(['access.allowed_login_emails' => [strtolower($this->allowedEmail)]]);

        // Only the local part is upper-cased: the pre-existing login check requires the
        // literal lower-case '@rajagiri.edu' domain before the allowlist is consulted.
        [$local, $domain] = explode('@', $this->allowedEmail, 2);
        $this->login(strtoupper($local) . '@' . $domain)->assertStatus(200);
    }

    public function test_account_not_on_allowlist_is_refused_even_with_correct_password(): void
    {
        config(['access.allowed_login_emails' => [strtolower($this->allowedEmail)]]);

        $response = $this->login($this->otherEmail);

        $response->assertStatus(403)
            ->assertExactJson(['error' => 'This deployment is restricted to authorised accounts.']);
        $this->assertArrayNotHasKey('access_token', $response->json());
    }

    public function test_registration_is_blocked_when_disabled(): void
    {
        config(['access.public_registration' => false]);

        $email = 'registertest_' . uniqid() . '@rajagiri.edu';
        $this->postJson('/api/auth/register', [
            'name' => 'Register Test',
            'email' => $email,
            'password' => 'register-test-pass',
        ])->assertStatus(403);

        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_registration_still_works_when_enabled(): void
    {
        config(['access.public_registration' => true]);

        $email = 'registertest_' . uniqid() . '@rajagiri.edu';
        $this->postJson('/api/auth/register', [
            'name' => 'Register Test',
            'email' => $email,
            'password' => 'register-test-pass',
        ])->assertStatus(201);

        $this->assertDatabaseHas('users', ['email' => $email, 'role' => 'student']);
    }

    public function test_restricted_mode_with_empty_allowlist_refuses_every_login(): void
    {
        config(['access.allowed_login_emails' => [], 'access.restrict_logins' => true]);

        $this->login($this->allowedEmail)->assertStatus(403);
        $this->login($this->otherEmail)->assertStatus(403);
    }

    public function test_restricted_mode_allows_only_listed_accounts(): void
    {
        config(['access.allowed_login_emails' => [strtolower($this->allowedEmail)], 'access.restrict_logins' => true]);

        $this->login($this->allowedEmail)->assertStatus(200)->assertJsonStructure(['access_token']);
        $this->login($this->otherEmail)->assertStatus(403);
    }

    public function test_missing_app_key_disables_login_and_rejects_tokens_signed_with_empty_key(): void
    {
        config(['access.allowed_login_emails' => [], 'access.restrict_logins' => false]);
        $b64 = fn ($d) => str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($d));
        $header = $b64(json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
        $payload = $b64(json_encode(['sub' => $this->userIds[0], 'role' => 'coordinator', 'permissions' => ['view-coordinator'], 'exp' => time() + 600]));
        $forged = "$header.$payload." . $b64(hash_hmac('sha256', "$header.$payload", '', true));

        config(['app.key' => '']);
        $this->login($this->allowedEmail)->assertStatus(503);
        $this->withHeader('Authorization', "Bearer $forged")->getJson('/api/coordinator/projects')->assertStatus(503);

        // With a real key the same forged token is simply invalid.
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->withHeader('Authorization', "Bearer $forged")->getJson('/api/coordinator/projects')->assertStatus(401);
    }

    /**
     * The config file itself must fail closed in production when the variables are missing,
     * and keep today's open behaviour elsewhere.
     */
    public function test_config_defaults_fail_closed_only_in_production(): void
    {
        $production = $this->evaluateAccessConfig(['APP_ENV' => 'production']);
        $this->assertTrue($production['restrict_logins']);
        $this->assertFalse($production['public_registration']);
        $this->assertSame([], $production['allowed_login_emails']);

        $local = $this->evaluateAccessConfig(['APP_ENV' => 'local']);
        $this->assertFalse($local['restrict_logins']);
        $this->assertTrue($local['public_registration']);

        // On Railway without APP_ENV the defaults must still be restricted.
        $railway = $this->evaluateAccessConfig(['RAILWAY_ENVIRONMENT_NAME' => 'production']);
        $this->assertTrue($railway['restrict_logins']);
        $this->assertFalse($railway['public_registration']);

        $override = $this->evaluateAccessConfig([
            'APP_ENV' => 'production',
            'DEMO_ALLOWED_LOGIN_EMAILS' => ' A@rajagiri.edu, b@rajagiri.edu ,',
            'ALLOW_PUBLIC_REGISTRATION' => 'true',
            'DEMO_RESTRICT_LOGINS' => 'false',
        ]);
        $this->assertSame(['a@rajagiri.edu', 'b@rajagiri.edu'], $override['allowed_login_emails']);
        $this->assertTrue($override['public_registration']);
        $this->assertFalse($override['restrict_logins']);
    }

    /** Evaluates config/access.php with the given environment variables (others unset). */
    private function evaluateAccessConfig(array $vars): array
    {
        $keys = ['APP_ENV', 'DEMO_ALLOWED_LOGIN_EMAILS', 'ALLOW_PUBLIC_REGISTRATION', 'DEMO_RESTRICT_LOGINS',
            'RAILWAY_ENVIRONMENT_NAME', 'RAILWAY_ENVIRONMENT', 'RAILWAY_PROJECT_ID'];
        $saved = [];
        foreach ($keys as $k) {
            $saved[$k] = [$_SERVER[$k] ?? null, $_ENV[$k] ?? null, getenv($k)];
            unset($_SERVER[$k], $_ENV[$k]);
            putenv($k);
            if (array_key_exists($k, $vars)) {
                $_SERVER[$k] = $_ENV[$k] = $vars[$k];
                putenv("$k={$vars[$k]}");
            }
        }
        try {
            return require config_path('access.php');
        } finally {
            foreach ($saved as $k => [$server, $env, $put]) {
                unset($_SERVER[$k], $_ENV[$k]);
                putenv($k);
                if ($server !== null) $_SERVER[$k] = $server;
                if ($env !== null) $_ENV[$k] = $env;
                if ($put !== false) putenv("$k=$put");
            }
        }
    }
}
