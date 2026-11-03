<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class RegistrationAndLoginTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccessControl();
    }

    #[Test]
    public function registration_creates_user_organization_and_owner_role(): void
    {
        $response = $this->spa()->postJson('/app/auth/register', [
            'name' => 'Sara',
            'email' => 'Sara@Example.test',
            'password' => self::PASSWORD,
            'organization_name' => 'Sara Trading',
        ]);

        $response->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.email', 'sara@example.test')
            ->assertJsonPath('data.organizations.0.legal_name', 'Sara Trading')
            ->assertJsonPath('data.organizations.0.type', 'merchant')
            ->assertJsonPath('data.organizations.0.roles', ['business_owner']);

        $this->assertAuthenticated('web');
        $user = User::where('email', 'sara@example.test')->sole();
        $this->assertNotSame(self::PASSWORD, $user->password);
        $this->assertStringStartsWith('$argon2id$', $user->password);
        $this->assertDatabaseHas('audit_logs', ['action' => 'organization.created', 'actor_id' => $user->id]);
    }

    #[Test]
    public function registration_rejects_weak_passwords_and_platform_organizations(): void
    {
        $this->spa()->postJson('/app/auth/register', [
            'name' => 'X', 'email' => 'x@example.test', 'password' => 'short',
            'organization_name' => 'X', 'organization_type' => 'platform',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonFragment(['field' => 'password'])
            ->assertJsonFragment(['field' => 'organization_type']);
    }

    #[Test]
    public function session_auth_requires_a_dashboard_origin(): void
    {
        $this->postJson('/app/auth/login', ['email' => 'a@example.test', 'password' => 'x'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'STATEFUL_REQUEST_REQUIRED');
    }

    #[Test]
    public function login_succeeds_with_correct_credentials(): void
    {
        ['user' => $user] = $this->registerAccount();

        $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotNull($user->refresh()->last_login_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'actor_id' => $user->id, 'result' => 'success']);
    }

    #[Test]
    public function failed_logins_are_audited_and_throttled(): void
    {
        ['user' => $user] = $this->registerAccount();

        foreach (range(1, 5) as $attempt) {
            $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => 'wrong-password'])
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
        }

        $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(429)
            ->assertJsonPath('error.code', 'TOO_MANY_ATTEMPTS')
            ->assertHeader('Retry-After');

        $this->assertGuest('web');
        $this->assertSame(5, DB::table('audit_logs')->where('action', 'auth.login_failed')->count());
    }

    #[Test]
    public function unknown_email_gets_the_same_error_as_a_wrong_password(): void
    {
        $this->spa()->postJson('/app/auth/login', ['email' => 'nobody@example.test', 'password' => self::PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_CREDENTIALS');
    }

    #[Test]
    public function protected_endpoints_require_authentication(): void
    {
        $this->spa()->getJson('/app/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    #[Test]
    public function unauthenticated_requests_without_a_json_accept_header_still_get_the_401_envelope(): void
    {
        $this->spa()->get('/app/auth/me')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }
}
