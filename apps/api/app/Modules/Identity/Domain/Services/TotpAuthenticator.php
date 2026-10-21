<?php

namespace App\Modules\Identity\Domain\Services;

use App\Models\User;
use App\Modules\Identity\Domain\Models\MfaFactor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * TOTP enrolment and verification. Codes are single-use: a code (or an earlier one)
 * that was already accepted is rejected, and recovery codes are stored only as hashes.
 */
final class TotpAuthenticator
{
    private const RECOVERY_CODE_COUNT = 10;

    public function __construct(private readonly Google2FA $google2fa) {}

    /**
     * Starts enrolment, replacing any unconfirmed attempt.
     *
     * @return array{secret: string, otpauth_uri: string}
     */
    public function begin(User $user): array
    {
        $secret = $this->google2fa->generateSecretKey(32);

        DB::transaction(function () use ($user, $secret) {
            $user->mfaFactors()->where('type', MfaFactor::TYPE_TOTP)->whereNull('confirmed_at')->delete();
            $user->mfaFactors()->create([
                'type' => MfaFactor::TYPE_TOTP,
                'label' => 'Authenticator app',
                'secret_encrypted' => $secret,
            ]);
        });

        return [
            'secret' => $secret,
            'otpauth_uri' => $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->email, $secret),
        ];
    }

    /**
     * Confirms enrolment with a first valid code and returns one-time recovery codes.
     *
     * @return list<string>|null null when the code is invalid or no enrolment is pending
     */
    public function confirm(User $user, string $code): ?array
    {
        $factor = $user->mfaFactors()->where('type', MfaFactor::TYPE_TOTP)->whereNull('confirmed_at')->latest()->first();
        if ($factor === null || ! $this->acceptCode($factor, $code)) {
            return null;
        }

        $codes = collect(range(1, self::RECOVERY_CODE_COUNT))
            ->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();

        DB::transaction(function () use ($user, $factor, $codes) {
            $user->mfaFactors()->where('type', MfaFactor::TYPE_TOTP)->whereKeyNot($factor->getKey())->delete();
            $factor->forceFill([
                'confirmed_at' => now(),
                'recovery_codes_encrypted' => array_map($this->hashRecoveryCode(...), $codes),
            ])->save();
            $user->forceFill(['mfa_enabled' => true])->save();
        });

        return $codes;
    }

    public function verify(User $user, ?string $code, ?string $recoveryCode): bool
    {
        $factor = $this->confirmedFactor($user);
        if ($factor === null) {
            return false;
        }

        if ($code !== null && $code !== '') {
            return $this->acceptCode($factor, $code);
        }

        return $recoveryCode !== null && $this->consumeRecoveryCode($factor, $recoveryCode);
    }

    public function disable(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->mfaFactors()->where('type', MfaFactor::TYPE_TOTP)->delete();
            $user->forceFill(['mfa_enabled' => false])->save();
        });
    }

    private function confirmedFactor(User $user): ?MfaFactor
    {
        return $user->mfaFactors()->where('type', MfaFactor::TYPE_TOTP)->whereNotNull('confirmed_at')->first();
    }

    private function acceptCode(MfaFactor $factor, string $code): bool
    {
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $lastTimestep = $factor->last_used_at === null ? null : intdiv($factor->last_used_at->getTimestamp(), 30);
        $timestep = $this->google2fa->verifyKeyNewer($factor->secret_encrypted, $code, $lastTimestep, 1);
        if ($timestep === false) {
            return false;
        }

        $factor->forceFill(['last_used_at' => now()->setTimestamp(($timestep === true ? intdiv(time(), 30) : $timestep) * 30)])->save();

        return true;
    }

    private function consumeRecoveryCode(MfaFactor $factor, string $recoveryCode): bool
    {
        $hash = $this->hashRecoveryCode(Str::lower(trim($recoveryCode)));
        $remaining = $factor->recovery_codes_encrypted ?? [];
        $index = array_search($hash, $remaining, true);
        if ($index === false) {
            return false;
        }

        unset($remaining[$index]);
        $factor->forceFill(['recovery_codes_encrypted' => array_values($remaining)])->save();

        return true;
    }

    private function hashRecoveryCode(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }
}
