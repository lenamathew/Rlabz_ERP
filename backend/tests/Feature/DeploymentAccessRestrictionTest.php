<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Optional deployment restrictions (config/access.php):
 * - access.allowed_login_emails: only listed accounts may log in.
 * - access.public_registration: false blocks POST /api/auth/register.
 * Both default to "unrestricted", which must keep the existing behaviour.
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
        config(['access.allowed_login_emails' => []]);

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
}
