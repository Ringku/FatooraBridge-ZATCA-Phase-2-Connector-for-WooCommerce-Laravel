<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Modules\Identity\Domain\Models\MfaFactor;
use App\Modules\Tenancy\Domain\Enums\OrganizationType;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use PHPUnit\Framework\Attributes\Test;
use PragmaRX\Google2FA\Google2FA;
use Tests\Concerns\InteractsWithAccounts;
use Tests\TestCase;

class MultiFactorAuthenticationTest extends TestCase
{
    use InteractsWithAccounts, RefreshDatabase;

    private Google2FA $google2fa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccessControl();
        $this->google2fa = new Google2FA;
    }

    #[Test]
    public function enrolment_requires_password_and_a_valid_first_code(): void
    {
        ['user' => $user] = $this->registerAccount();

        $this->actingAs($user)->spa()->postJson('/app/auth/mfa/totp', ['password' => 'wrong'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_CREDENTIALS');

        $secret = $this->spa()->postJson('/app/auth/mfa/totp', ['password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonStructure(['data' => ['secret', 'otpauth_uri']])
            ->json('data.secret');

        $this->spa()->postJson('/app/auth/mfa/totp/confirm', ['code' => '000000'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_MFA_CODE');

        $codes = $this->spa()->postJson('/app/auth/mfa/totp/confirm', ['code' => $this->google2fa->getCurrentOtp($secret)])
            ->assertOk()
            ->json('data.recovery_codes');

        $this->assertCount(10, $codes);
        $this->assertTrue($user->refresh()->mfa_enabled);

        $factor = MfaFactor::where('user_id', $user->id)->sole();
        $this->assertSame($secret, $factor->secret_encrypted);
        $this->assertStringNotContainsString($secret, (string) $factor->getRawOriginal('secret_encrypted'));
        $this->assertStringNotContainsString($codes[0], (string) $factor->getRawOriginal('recovery_codes_encrypted'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_enabled', 'actor_id' => $user->id]);
    }

    #[Test]
    public function login_with_mfa_requires_a_second_factor(): void
    {
        [$user, $secret] = $this->userWithMfa();

        $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.mfa_required', true);
        $this->assertGuest('web');

        $this->spa()->postJson('/app/auth/mfa/challenge', ['code' => '123456'])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_MFA_CODE');
        $this->assertGuest('web');

        $this->spa()->postJson('/app/auth/mfa/challenge', ['code' => $this->nextCode($secret)])
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
        $this->assertAuthenticatedAs($user, 'web');
    }

    #[Test]
    public function a_totp_code_cannot_be_replayed(): void
    {
        [$user, $secret] = $this->userWithMfa();
        $code = $this->nextCode($secret);

        $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->spa()->postJson('/app/auth/mfa/challenge', ['code' => $code])->assertOk();
        Auth::guard('web')->logout();

        $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->spa()->postJson('/app/auth/mfa/challenge', ['code' => $code])
            ->assertStatus(422)->assertJsonPath('error.code', 'INVALID_MFA_CODE');
    }

    #[Test]
    public function recovery_codes_work_once(): void
    {
        [$user, , $recoveryCodes] = $this->userWithMfa();

        $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->spa()->postJson('/app/auth/mfa/challenge', ['recovery_code' => $recoveryCodes[0]])->assertOk();
        Auth::guard('web')->logout();

        $this->spa()->postJson('/app/auth/login', ['email' => $user->email, 'password' => self::PASSWORD]);
        $this->spa()->postJson('/app/auth/mfa/challenge', ['recovery_code' => $recoveryCodes[0]])
            ->assertStatus(422);
    }

    #[Test]
    public function challenge_without_a_pending_login_is_rejected(): void
    {
        $this->spa()->postJson('/app/auth/mfa/challenge', ['code' => '123456'])
            ->assertStatus(422)->assertJsonPath('error.code', 'MFA_CHALLENGE_EXPIRED');
    }

    #[Test]
    public function privileged_roles_must_enable_mfa_before_using_the_dashboard(): void
    {
        ['user' => $owner, 'organization' => $agency] = $this->registerAccount(OrganizationType::Agency);

        $this->actingAs($owner)->spa($agency)->getJson('/app/api-keys')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'MFA_REQUIRED');

        $owner->forceFill(['mfa_enabled' => true])->save();

        $this->actingAs($owner)->spa($agency)->getJson('/app/api-keys')->assertOk();
    }

    /** @return array{0: User, 1: string, 2: list<string>} */
    private function userWithMfa(): array
    {
        ['user' => $user] = $this->registerAccount();
        $secret = $this->actingAs($user)->spa()->postJson('/app/auth/mfa/totp', ['password' => self::PASSWORD])->json('data.secret');
        $codes = $this->spa()->postJson('/app/auth/mfa/totp/confirm', ['code' => $this->google2fa->getCurrentOtp($secret)])->json('data.recovery_codes');
        Auth::guard('web')->logout();

        return [$user->refresh(), $secret, $codes];
    }

    /** The enrolment code consumed the current time step; the next step is still inside the accepted window. */
    private function nextCode(string $secret): string
    {
        return $this->google2fa->oathTotp($secret, $this->google2fa->getTimestamp() + 1);
    }
}
