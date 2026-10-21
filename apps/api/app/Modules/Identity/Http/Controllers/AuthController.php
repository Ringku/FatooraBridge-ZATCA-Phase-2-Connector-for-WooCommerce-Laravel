<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Identity\Application\Actions\RegisterAccount;
use App\Modules\Identity\Domain\Services\TotpAuthenticator;
use App\Modules\Identity\Http\Requests\RegisterRequest;
use App\Modules\Identity\Http\Resources\UserResource;
use App\Modules\Platform\Contracts\AuditLogger;
use App\Modules\Platform\Domain\Enums\AuditResult;
use App\Modules\Tenancy\Domain\Enums\OrganizationType;
use App\Support\Http\ApiException;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Dashboard (SPA) session authentication on top of Sanctum's stateful guard.
 */
class AuthController extends Controller
{
    private const MAX_ATTEMPTS_PER_MINUTE = 5;

    private const MFA_SESSION_KEY = 'auth.mfa_pending';

    private const MFA_PENDING_SECONDS = 300;

    public function __construct(private readonly AuditLogger $audit) {}

    public function register(RegisterRequest $request, RegisterAccount $register): JsonResponse
    {
        $this->ensureStateful($request);

        $result = $register->handle(
            name: $request->string('name'),
            email: Str::lower($request->string('email')),
            password: $request->string('password'),
            organizationName: $request->string('organization_name'),
            type: OrganizationType::from($request->input('organization_type', OrganizationType::Merchant->value)),
            locale: $request->input('locale', 'ar'),
        );

        $this->startSession($request, $result['user']);

        return ApiResponse::ok(new UserResource($result['user']), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $this->ensureStateful($request);
        $credentials = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        $email = Str::lower($credentials['email']);
        $throttleKey = 'login|'.$email.'|'.$request->ip();
        $this->ensureNotThrottled($throttleKey);

        $user = User::where('email', $email)->first();
        if ($user === null || ! Hash::check($credentials['password'], $user->password)) {
            RateLimiter::hit($throttleKey);
            $this->audit->record('auth.login_failed', 'user', $user?->id, after: ['email' => $email], result: AuditResult::Failure, actorUserId: $user?->id);

            throw new ApiException('INVALID_CREDENTIALS', 'The email or password is incorrect.', 422);
        }

        RateLimiter::clear($throttleKey);

        if ($user->mfa_enabled) {
            $request->session()->put(self::MFA_SESSION_KEY, ['user_id' => $user->id, 'expires_at' => now()->addSeconds(self::MFA_PENDING_SECONDS)->getTimestamp()]);

            return ApiResponse::ok(['mfa_required' => true]);
        }

        $this->startSession($request, $user);

        return ApiResponse::ok(new UserResource($user));
    }

    public function completeMfa(Request $request, TotpAuthenticator $totp): JsonResponse
    {
        $this->ensureStateful($request);
        $input = $request->validate([
            'code' => ['required_without:recovery_code', 'nullable', 'string'],
            'recovery_code' => ['required_without:code', 'nullable', 'string'],
        ]);

        $pending = $request->session()->get(self::MFA_SESSION_KEY);
        if (! is_array($pending) || $pending['expires_at'] < now()->getTimestamp()) {
            $request->session()->forget(self::MFA_SESSION_KEY);

            throw new ApiException('MFA_CHALLENGE_EXPIRED', 'Sign in again to receive a new challenge.', 422);
        }

        $throttleKey = 'mfa|'.$pending['user_id'];
        $this->ensureNotThrottled($throttleKey);

        $user = User::findOrFail($pending['user_id']);
        if (! $totp->verify($user, $input['code'] ?? null, $input['recovery_code'] ?? null)) {
            RateLimiter::hit($throttleKey);
            $this->audit->record('auth.mfa_failed', 'user', $user->id, result: AuditResult::Failure, actorUserId: $user->id);

            throw new ApiException('INVALID_MFA_CODE', 'The verification code is incorrect.', 422);
        }

        RateLimiter::clear($throttleKey);
        $request->session()->forget(self::MFA_SESSION_KEY);
        $this->startSession($request, $user, mfa: true);

        return ApiResponse::ok(new UserResource($user));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->audit->record('auth.logout', 'user', (string) $request->user()->getAuthIdentifier());

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ApiResponse::ok(null);
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::ok(new UserResource($request->user()));
    }

    private function startSession(Request $request, User $user, bool $mfa = false): void
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();

        $this->audit->record('auth.login', 'user', $user->id, after: ['mfa' => $mfa], actorUserId: $user->id);
    }

    private function ensureNotThrottled(string $key): void
    {
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS_PER_MINUTE)) {
            $seconds = RateLimiter::availableIn($key);

            throw new ApiException('TOO_MANY_ATTEMPTS', "Too many attempts. Try again in {$seconds} seconds.", 429, headers: ['Retry-After' => (string) $seconds]);
        }
    }

    /** Session auth only works for requests Sanctum recognises as coming from the dashboard origin. */
    private function ensureStateful(Request $request): void
    {
        if (! $request->hasSession()) {
            throw new ApiException('STATEFUL_REQUEST_REQUIRED', 'Dashboard sign-in must come from a configured dashboard origin.', 400);
        }
    }
}
