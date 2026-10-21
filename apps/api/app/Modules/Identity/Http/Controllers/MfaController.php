<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Domain\Services\TotpAuthenticator;
use App\Modules\Platform\Contracts\AuditLogger;
use App\Support\Http\ApiException;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * TOTP enrolment for the signed-in user. Changing MFA requires the current password.
 */
class MfaController extends Controller
{
    public function __construct(
        private readonly TotpAuthenticator $totp,
        private readonly AuditLogger $audit,
    ) {}

    public function begin(Request $request): JsonResponse
    {
        $this->confirmPassword($request);

        if ($request->user()->mfa_enabled) {
            throw new ApiException('MFA_ALREADY_ENABLED', 'Disable the current authenticator before enrolling a new one.', 409);
        }

        // The secret is shown once so the user can add it to an authenticator app.
        return ApiResponse::ok($this->totp->begin($request->user()));
    }

    public function confirm(Request $request): JsonResponse
    {
        $input = $request->validate(['code' => ['required', 'string']]);

        $recoveryCodes = $this->totp->confirm($request->user(), $input['code']);
        if ($recoveryCodes === null) {
            throw new ApiException('INVALID_MFA_CODE', 'The verification code is incorrect.', 422);
        }

        $this->audit->record('auth.mfa_enabled', 'user', $request->user()->id);

        return ApiResponse::ok(['recovery_codes' => $recoveryCodes]);
    }

    public function disable(Request $request): JsonResponse
    {
        $this->confirmPassword($request);
        $input = $request->validate(['code' => ['required', 'string']]);

        if (! $this->totp->verify($request->user(), $input['code'], null)) {
            throw new ApiException('INVALID_MFA_CODE', 'The verification code is incorrect.', 422);
        }

        $this->totp->disable($request->user());
        $this->audit->record('auth.mfa_disabled', 'user', $request->user()->id);

        return ApiResponse::ok(null);
    }

    private function confirmPassword(Request $request): void
    {
        $input = $request->validate(['password' => ['required', 'string']]);

        if (! Hash::check($input['password'], $request->user()->password)) {
            throw new ApiException('INVALID_CREDENTIALS', 'The password is incorrect.', 422);
        }
    }
}
