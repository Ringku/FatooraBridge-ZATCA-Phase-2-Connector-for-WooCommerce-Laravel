<?php

namespace App\Modules\ZatcaGateway\Contracts;

use Illuminate\Support\Facades\DB;

/**
 * EGS unit and certificate state of the current organization for one document environment,
 * used by the dashboard overview and the compliance health summary.
 */
final class EgsStatusOverview
{
    /** Document environment -> EGS environments that serve it (same mapping as EgsChain). */
    private const ENVIRONMENTS = [
        'test' => ['sandbox', 'simulation'],
        'live' => ['production'],
    ];

    /**
     * @return array{units: int, active: int, onboarding: int, credential_error: int, certificates_expiring: int, certificates_expired: int, next_certificate_expiry: ?string}
     */
    public function for(string $organizationId, string $documentEnvironment): array
    {
        $environments = self::ENVIRONMENTS[$documentEnvironment] ?? [];
        $units = DB::table('egs_units')
            ->where('organization_id', $organizationId)
            ->whereIn('environment', $environments)
            ->get(['id', 'status']);

        $expiries = DB::table('zatca_credentials as c')
            ->join('certificates as cert', 'cert.zatca_credential_id', '=', 'c.id')
            ->join('egs_units as egs', 'egs.id', '=', 'c.egs_unit_id')
            ->where('egs.organization_id', $organizationId)
            ->whereIn('egs.environment', $environments)
            ->where('c.kind', 'production')
            ->where('c.status', 'active')
            ->pluck('cert.not_after');

        $warnUntil = now()->addDays((int) config('fatoora.onboarding.certificate_warning_days', 30));

        return [
            'units' => $units->count(),
            'active' => $units->where('status', 'active')->count(),
            'onboarding' => $units->where('status', 'onboarding')->count(),
            'credential_error' => $units->where('status', 'credential_error')->count(),
            'certificates_expiring' => $expiries->filter(fn ($at) => now()->lt($at) && $warnUntil->gte($at))->count(),
            'certificates_expired' => $expiries->filter(fn ($at) => now()->gte($at))->count(),
            'next_certificate_expiry' => $expiries->filter(fn ($at) => now()->lt($at))->sort()->first(),
        ];
    }
}
