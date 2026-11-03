<?php

namespace App\Modules\ZatcaGateway\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ZatcaGateway\Onboarding\EgsOnboarding;
use App\Support\Http\ApiException;
use App\Support\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Dashboard onboarding wizard API for EGS units. Each step answers with the session, which
 * says what happened, what comes next and, on failure, ZATCA's messages with explanations.
 */
class EgsOnboardingController extends Controller
{
    /** GET /app/egs-units */
    public function index(): JsonResponse
    {
        Gate::authorize('egs.view');
        $warningDays = (int) config('fatoora.onboarding.certificate_warning_days', 30);

        $units = DB::table('egs_units')->orderBy('created_at')->get()->map(function (object $egs) use ($warningDays) {
            $certificate = DB::table('zatca_credentials as c')
                ->join('certificates as cert', 'cert.zatca_credential_id', '=', 'c.id')
                ->where('c.egs_unit_id', $egs->id)->where('c.kind', 'production')->where('c.status', 'active')
                ->orderByDesc('cert.not_after')
                ->first(['cert.serial', 'cert.not_after']);

            return [
                'id' => $egs->id,
                'name' => $egs->name,
                'environment' => $egs->environment,
                'status' => $egs->status,
                'invoice_type' => json_decode((string) $egs->capabilities, true)['invoice_type'] ?? null,
                'branch_name' => $egs->branch_name,
                'last_icv' => (int) $egs->last_icv,
                'activated_at' => $egs->activated_at,
                // Lets the wizard resume an onboarding that was left half-way.
                'onboarding_session_id' => $egs->status === 'onboarding'
                    ? DB::table('onboarding_sessions')->where('egs_unit_id', $egs->id)->where('status', 'in_progress')->orderByDesc('created_at')->value('id')
                    : null,
                'certificate' => $certificate === null ? null : [
                    'serial' => $certificate->serial,
                    'not_after' => $certificate->not_after,
                    'expires_soon' => now()->addDays($warningDays)->gte($certificate->not_after),
                ],
            ];
        });

        return ApiResponse::ok($units->all());
    }

    /** POST /app/egs-units: starts onboarding (CSR generated, no ZATCA call yet). */
    public function store(Request $request, EgsOnboarding $onboarding): JsonResponse
    {
        Gate::authorize('egs.onboard');
        $input = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'environment' => ['required', Rule::in(['sandbox', 'simulation', 'production'])],
            'invoice_type' => ['required', Rule::in(['1000', '0100', '1100'])],
            'location' => ['required', 'string', 'max:255'],
            'industry' => ['required', 'string', 'max:100'],
            'branch_name' => ['nullable', 'string', 'max:100'],
            'common_name' => ['nullable', 'string', 'max:64'],
            'organization_unit' => ['nullable', 'string', 'max:100'],
        ]);

        $started = $onboarding->start($input, $request->user()?->getAuthIdentifier());

        return ApiResponse::ok($this->session($started['onboarding_session_id']), 201);
    }

    /** GET /app/onboarding/{id} */
    public function show(string $id): JsonResponse
    {
        Gate::authorize('egs.view');

        return ApiResponse::ok($this->session($id));
    }

    /** POST /app/onboarding/{id}/compliance-csid {otp} */
    public function complianceCsid(Request $request, string $id, EgsOnboarding $onboarding): JsonResponse
    {
        Gate::authorize('egs.onboard');
        $onboarding->requestComplianceCsid($id, (string) $request->input('otp', ''));

        return ApiResponse::ok($this->session($id));
    }

    /** POST /app/onboarding/{id}/compliance-checks */
    public function complianceChecks(string $id, EgsOnboarding $onboarding): JsonResponse
    {
        Gate::authorize('egs.onboard');
        $results = $onboarding->runComplianceChecks($id);

        return ApiResponse::ok([...$this->session($id), 'compliance_checks' => $results]);
    }

    /** POST /app/onboarding/{id}/production-csid */
    public function productionCsid(string $id, EgsOnboarding $onboarding): JsonResponse
    {
        Gate::authorize('egs.onboard');
        $onboarding->requestProductionCsid($id);

        return ApiResponse::ok($this->session($id));
    }

    /** POST /app/egs-units/{id}/renew {otp} */
    public function renew(Request $request, string $id, EgsOnboarding $onboarding): JsonResponse
    {
        Gate::authorize('egs.onboard');
        $onboarding->renew($id, (string) $request->input('otp', ''));

        return ApiResponse::ok(['egs_unit_id' => $id, 'renewed' => true]);
    }

    /** @return array<string, mixed> */
    private function session(string $id): array
    {
        $session = DB::table('onboarding_sessions')->where('id', $id)->first() ?? throw ApiException::notFound();
        $state = json_decode((string) $session->state, true) ?: [];
        $egs = DB::table('egs_units')->where('id', $session->egs_unit_id)->first();

        return [
            'id' => $session->id,
            'status' => $session->status,
            'current_step' => (int) $session->current_step,
            'next_action' => match (true) {
                $session->status === 'completed' => null,
                (int) $session->current_step === EgsOnboarding::STEP_COMPLIANCE_CSID => 'Generate an OTP in the Fatoora portal and submit it to request the compliance CSID.',
                (int) $session->current_step === EgsOnboarding::STEP_COMPLIANCE_CHECKS => 'Run the compliance checks.',
                (int) $session->current_step === EgsOnboarding::STEP_PRODUCTION_CSID => 'Request the production CSID.',
                default => null,
            },
            'steps' => $state['steps'] ?? [],
            'egs_unit' => $egs === null ? null : ['id' => $egs->id, 'name' => $egs->name, 'environment' => $egs->environment, 'status' => $egs->status, 'serial_number' => $egs->serial_number],
            'completed_at' => $session->completed_at,
        ];
    }
}
