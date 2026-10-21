<?php

namespace App\Modules\ZatcaGateway\Onboarding;

use App\Modules\ComplianceEngine\Contracts\Qr\QrCodeService;
use App\Modules\ComplianceEngine\Contracts\Security\InvoiceSigner;
use App\Modules\ComplianceEngine\Contracts\Security\KeyOperator;
use App\Modules\ComplianceEngine\Contracts\Security\SigningCredential;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationIssue;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationPipeline;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\Platform\Contracts\AuditLogger;
use App\Modules\Platform\Contracts\SecretVault;
use App\Modules\Platform\Domain\Enums\AuditResult;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use App\Modules\ZatcaGateway\Application\Actions\ResumeEgsSubmissions;
use App\Modules\ZatcaGateway\Contracts\ErrorCatalog;
use App\Modules\ZatcaGateway\Contracts\Gateway\ApiProfile;
use App\Modules\ZatcaGateway\Contracts\Gateway\GatewayResponse;
use App\Modules\ZatcaGateway\Contracts\Gateway\Outcome;
use App\Modules\ZatcaGateway\Contracts\Gateway\ZatcaClient;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use SensitiveParameter;

/**
 * EGS unit onboarding (docs/architecture/05 §5; Detailed Technical Guideline §3.3):
 *
 * 1. start: CSR inputs checked, key pair generated in the vault, CSR built; the samples the
 *    compliance checks will send are validated first, so an incomplete organization profile
 *    is reported before the merchant spends an OTP.
 * 2. compliance CSID with the OTP from the Fatoora portal (the OTP is never stored or logged).
 * 3. compliance checks: one invoice, debit note and credit note per declared invoice kind,
 *    generated and signed by the real engine with the unit's key and compliance certificate.
 * 4. production CSID: the unit becomes active and starts signing documents.
 *
 * Renewal issues a new key and CSR and renews the production CSID with a new OTP.
 * Wizard state (onboarding_sessions.state) holds progress and the public CSR only.
 */
final class EgsOnboarding
{
    public const STEP_COMPLIANCE_CSID = 2;

    public const STEP_COMPLIANCE_CHECKS = 3;

    public const STEP_PRODUCTION_CSID = 4;

    public const STEP_DONE = 5;

    public function __construct(
        private readonly TenantContext $tenant,
        private readonly KeyOperator $keys,
        private readonly SecretVault $vault,
        private readonly CsrGenerator $csr,
        private readonly ComplianceSamples $samples,
        private readonly ValidationPipeline $validation,
        private readonly XmlEngine $xml,
        private readonly InvoiceSigner $signer,
        private readonly QrCodeService $qr,
        private readonly CredentialStore $credentials,
        private readonly ErrorCatalog $catalog,
        private readonly AuditLogger $audit,
        private readonly ResumeEgsSubmissions $resume,
    ) {}

    /**
     * @param  array{name: string, environment: string, invoice_type: string, location: string, industry: string, branch_name?: ?string, common_name?: ?string, organization_unit?: ?string}  $input
     * @return array{egs_unit_id: string, onboarding_session_id: string}
     */
    public function start(array $input, ?string $userId): array
    {
        $organizationId = $this->tenant->require();
        $environment = $input['environment'];
        $profileId = DB::table('zatca_api_profiles')->where('environment', $environment)->where('status', 'active')->whereNotNull('base_url')->orderBy('code')->value('id')
            ?? throw new ApiException('ZATCA_ENVIRONMENT_NOT_AVAILABLE', "Onboarding to the ZATCA {$environment} environment is not available yet: its API profile is not verified.", 422);
        $template = config("fatoora.onboarding.certificate_templates.{$environment}")
            ?? throw new ApiException('ZATCA_ENVIRONMENT_NOT_AVAILABLE', "The certificate template for the ZATCA {$environment} environment is not verified yet.", 422);
        if (DB::table('egs_units')->where('name', $input['name'])->exists()) {
            throw new ApiException('EGS_NAME_TAKEN', 'An EGS unit with this name already exists.', 422, [['field' => 'name', 'code' => 'EGS_NAME_TAKEN', 'message' => 'Choose another name.']]);
        }

        $egsId = (string) Str::uuid7();
        $subject = $this->subject($organizationId, $egsId, $input);
        if (($problems = $subject->problems()) !== []) {
            throw new ApiException('INVALID_CSR_INPUT', 'The EGS unit details do not meet the CSR rules.', 422, array_map(
                fn (string $field, string $message) => ['field' => $field, 'code' => 'INVALID_CSR_INPUT', 'message' => $message],
                array_keys($problems), $problems,
            ));
        }
        $this->assertSamplesAreValid($organizationId, $subject, $environment);

        return DB::transaction(function () use ($organizationId, $egsId, $profileId, $environment, $template, $subject, $input, $userId) {
            [$keyRef, $publicKeyPem] = $this->keys->generate($environment);
            DB::table('egs_units')->insert([
                'id' => $egsId,
                'organization_id' => $organizationId,
                'zatca_api_profile_id' => $profileId,
                'name' => $input['name'],
                'common_name' => $subject->commonName,
                'serial_number' => $subject->serialNumber,
                'environment' => $environment,
                'signing_key_ref' => $keyRef,
                'capabilities' => json_encode(['invoice_type' => $subject->invoiceType]),
                'branch_name' => $input['branch_name'] ?? null,
                'location' => $subject->location,
                'industry' => $subject->industry,
                'status' => 'onboarding',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $sessionId = (string) Str::uuid7();
            DB::table('onboarding_sessions')->insert([
                'id' => $sessionId,
                'organization_id' => $organizationId,
                'egs_unit_id' => $egsId,
                'current_step' => self::STEP_COMPLIANCE_CSID,
                'status' => 'in_progress',
                'state' => json_encode([
                    'kind' => 'onboarding',
                    'csr_pem' => $this->csr->generate($subject, $template, $publicKeyPem, $keyRef, $environment),
                    'steps' => ['csr' => ['status' => 'done', 'at' => now()->toIso8601String()]],
                ]),
                'started_by' => $userId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->record('egs.onboarding.started', 'egs_unit', $egsId, after: ['environment' => $environment, 'invoice_type' => $subject->invoiceType]);

            return ['egs_unit_id' => $egsId, 'onboarding_session_id' => $sessionId];
        });
    }

    public function requestComplianceCsid(string $sessionId, #[SensitiveParameter] string $otp): void
    {
        $this->assertOtp($otp);
        [$session, $state, $egs] = $this->load($sessionId, [self::STEP_COMPLIANCE_CSID, self::STEP_COMPLIANCE_CHECKS]);

        $response = $this->client($egs)->requestComplianceCsid($state['csr_pem'], $otp);
        if ($response->csid === null) {
            $this->recordStep($session, $state, 'compliance_csid', 'failed', ['outcome' => $response->outcome->value], self::STEP_COMPLIANCE_CSID);
            $this->audit->record('egs.onboarding.compliance_csid', 'egs_unit', $egs->id, after: ['outcome' => $response->outcome->value], result: AuditResult::Failure);
            $this->fail('COMPLIANCE_CSID_FAILED', 'ZATCA did not issue a compliance CSID.', $response);
        }

        DB::transaction(function () use ($session, $state, $egs, $response) {
            // A repeated request replaces the earlier compliance credential of this session.
            DB::table('zatca_credentials')->where('onboarding_session_id', $session->id)->where('kind', 'compliance')->where('status', 'active')
                ->update(['status' => 'superseded', 'updated_at' => now()]);
            $this->credentials->store($egs, 'compliance', $response->csid, $this->csrPublicKey($state['csr_pem']), $session->id);
            $state['compliance_request_id'] = $response->csid->requestId;
            unset($state['compliance_checks_passed']);
            $this->recordStep($session, $state, 'compliance_csid', 'done', ['request_id' => $response->csid->requestId], self::STEP_COMPLIANCE_CHECKS);
        });
        $this->audit->record('egs.onboarding.compliance_csid', 'egs_unit', $egs->id, after: ['request_id' => $response->csid->requestId]);
    }

    /** @return array<string, array{status: string, http_status: ?int, messages: list<array<string, mixed>>}> */
    public function runComplianceChecks(string $sessionId): array
    {
        [$session, $state, $egs] = $this->load($sessionId, [self::STEP_COMPLIANCE_CHECKS]);
        $credentialId = $this->complianceCredentialId($session->id);
        $gateway = $this->credentials->gatewayCredential($credentialId);
        $certificatePem = (string) DB::table('certificates')->where('zatca_credential_id', $credentialId)->value('certificate_pem');
        $signing = new SigningCredential($egs->signing_key_ref, $egs->environment, $certificatePem);
        $client = $this->client($egs);
        $subject = $this->subject($egs->organization_id, $egs->id, $this->storedInput($egs));

        $chain = ChainContext::first();
        $results = [];
        foreach ($this->samples->for($egs->organization_id, $subject, $egs->environment) as $key => $document) {
            $signed = $this->signer->sign($this->xml->generate($document, $chain)->xml, $signing, now());
            $final = $this->qr->embed($signed->xml, $this->qr->build($document, $signed));
            $response = $client->checkCompliance($gateway, $final, $signed->invoiceHash, $document->uuid);
            $chain = new ChainContext($chain->invoiceCounter + 1, $signed->invoiceHash);

            $status = match ($response->outcome) {
                Outcome::Accepted => 'passed',
                Outcome::AcceptedWithWarnings => 'passed_with_warnings',
                default => 'failed',
            };
            $results[$key] = ['status' => $status, 'http_status' => $response->httpStatus, 'messages' => $this->explained($response)];
            DB::table('compliance_checks')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $egs->organization_id,
                'onboarding_session_id' => $session->id,
                'document_type' => $document->type->value,
                'invoice_kind' => $document->kind->value,
                'status' => $status,
                'response' => json_encode(['http_status' => $response->httpStatus, 'outcome' => $response->outcome->value, 'zatca_status' => $response->status, 'messages' => $response->messages], JSON_UNESCAPED_UNICODE),
                'checked_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $passed = ! in_array('failed', array_column($results, 'status'), true);
        $state['compliance_checks_passed'] = $passed;
        $this->recordStep($session, $state, 'compliance_checks', $passed ? 'done' : 'failed', ['results' => array_map(fn (array $r) => $r['status'], $results)], $passed ? self::STEP_PRODUCTION_CSID : self::STEP_COMPLIANCE_CHECKS);
        $this->audit->record('egs.onboarding.compliance_checks', 'egs_unit', $egs->id, after: ['passed' => $passed], result: $passed ? AuditResult::Success : AuditResult::Failure);

        return $results;
    }

    public function requestProductionCsid(string $sessionId): void
    {
        [$session, $state, $egs] = $this->load($sessionId, [self::STEP_PRODUCTION_CSID]);
        if (($state['compliance_checks_passed'] ?? false) !== true) {
            throw new ApiException('COMPLIANCE_CHECKS_REQUIRED', 'All compliance checks must pass before the production CSID can be requested.', 409);
        }
        $complianceCredentialId = $this->complianceCredentialId($session->id);

        $response = $this->client($egs)->requestProductionCsid($this->credentials->gatewayCredential($complianceCredentialId), (string) $state['compliance_request_id']);
        if ($response->csid === null) {
            $this->recordStep($session, $state, 'production_csid', 'failed', ['outcome' => $response->outcome->value], self::STEP_PRODUCTION_CSID);
            $this->fail('PRODUCTION_CSID_FAILED', 'ZATCA did not issue a production CSID.', $response);
        }

        DB::transaction(function () use ($session, $state, $egs, $response, $complianceCredentialId) {
            $this->credentials->store($egs, 'production', $response->csid, $this->csrPublicKey($state['csr_pem']), $session->id);
            DB::table('zatca_credentials')->where('id', $complianceCredentialId)->update(['status' => 'superseded', 'updated_at' => now()]);
            DB::table('egs_units')->where('id', $egs->id)->update(['status' => 'active', 'activated_at' => now(), 'updated_at' => now()]);
            $this->recordStep($session, $state, 'production_csid', 'done', ['request_id' => $response->csid->requestId], self::STEP_DONE);
            DB::table('onboarding_sessions')->where('id', $session->id)->update(['status' => 'completed', 'completed_at' => now()]);
        });
        $this->audit->record('egs.onboarding.completed', 'egs_unit', $egs->id, after: ['request_id' => $response->csid->requestId]);
    }

    /**
     * New key, new CSR, production CSID renewed with a new OTP. The chain (ICV, previous hash)
     * continues; documents already signed keep their certificate. A 428 means ZATCA wants the
     * compliance steps again: the merchant starts a new onboarding for the unit.
     */
    public function renew(string $egsUnitId, #[SensitiveParameter] string $otp): void
    {
        $this->assertOtp($otp);
        $egs = DB::table('egs_units')->where('id', $egsUnitId)->first() ?? throw ApiException::notFound();
        $current = DB::table('zatca_credentials')->where('egs_unit_id', $egs->id)->where('kind', 'production')->where('status', 'active')->orderByDesc('issued_at')->value('id')
            ?? throw new ApiException('NO_PRODUCTION_CSID', 'This EGS unit has no production CSID to renew; complete onboarding first.', 409);
        $template = config("fatoora.onboarding.certificate_templates.{$egs->environment}")
            ?? throw new ApiException('ZATCA_ENVIRONMENT_NOT_AVAILABLE', 'The certificate template for this environment is not verified yet.', 422);

        [$keyRef, $publicKeyPem] = $this->keys->generate($egs->environment);
        try {
            $csr = $this->csr->generate($this->subject($egs->organization_id, $egs->id, $this->storedInput($egs)), $template, $publicKeyPem, $keyRef, $egs->environment);
            $response = $this->client($egs)->renewProductionCsid($this->credentials->gatewayCredential($current), $csr, $otp);
            if ($response->csid === null || $response->outcome !== Outcome::Accepted) {
                $this->audit->record('egs.csid.renewal', 'egs_unit', $egs->id, after: ['outcome' => $response->outcome->value], result: AuditResult::Failure);
                if ($response->outcome === Outcome::ComplianceRequired) {
                    throw new ApiException('RENEWAL_REQUIRES_COMPLIANCE', 'ZATCA requires the compliance checks again for this unit. Start a new onboarding for it.', 409);
                }
                $this->fail('CSID_RENEWAL_FAILED', 'ZATCA did not renew the production CSID.', $response);
            }

            DB::transaction(function () use ($egs, $current, $response, $publicKeyPem, $keyRef) {
                DB::table('egs_units')->where('id', $egs->id)->lockForUpdate()->first();
                $this->credentials->store($egs, 'production', $response->csid, $publicKeyPem);
                DB::table('zatca_credentials')->where('id', $current)->update(['status' => 'superseded', 'updated_at' => now()]);
                DB::table('egs_units')->where('id', $egs->id)->update(['signing_key_ref' => $keyRef, 'updated_at' => now()]);
            });
        } catch (\Throwable $e) {
            $this->vault->destroy($keyRef);

            throw $e;
        }

        $this->resume->handle($egs->id);
        $this->audit->record('egs.csid.renewal', 'egs_unit', $egs->id, after: ['request_id' => $response->csid->requestId]);
    }

    /** @param  array<string, mixed>  $input */
    private function subject(string $organizationId, string $egsId, array $input): CsrSubject
    {
        $organization = Organization::query()->findOrFail($organizationId);
        $vat = (string) $organization->vat_number;

        return new CsrSubject(
            commonName: $input['common_name'] ?? Str::upper(Str::slug($input['name'])).'-'.$vat,
            serialNumber: '1-'.config('fatoora.onboarding.solution_name').'|2-'.config('fatoora.onboarding.solution_version').'|3-'.$egsId,
            organizationIdentifier: $vat,
            organizationUnit: (string) ($input['organization_unit'] ?? $input['branch_name'] ?? $organization->legal_name),
            organizationName: (string) $organization->legal_name,
            countryCode: (string) ($organization->country_code ?? 'SA'),
            invoiceType: $input['invoice_type'],
            location: $input['location'],
            industry: $input['industry'],
        );
    }

    /** @return array<string, mixed> */
    private function storedInput(object $egs): array
    {
        return [
            'name' => $egs->name,
            'common_name' => $egs->common_name,
            'branch_name' => $egs->branch_name,
            'invoice_type' => json_decode((string) $egs->capabilities, true)['invoice_type'] ?? '',
            'location' => (string) $egs->location,
            'industry' => (string) $egs->industry,
        ];
    }

    private function assertSamplesAreValid(string $organizationId, CsrSubject $subject, string $environment): void
    {
        $issues = [];
        foreach ($this->samples->for($organizationId, $subject, $environment) as $document) {
            foreach ($this->validation->validate($document)->issues(ValidationIssue::ERROR) as $issue) {
                $issues[$issue->code.'|'.$issue->field] = ['field' => $issue->field, 'code' => $issue->code, 'message' => $issue->message, 'solution' => $issue->solution];
            }
        }
        if ($issues !== []) {
            throw new ApiException('ORGANIZATION_PROFILE_INCOMPLETE', 'Documents generated from your organization profile would not pass validation. Complete the profile first.', 422, array_values($issues));
        }
    }

    private function assertOtp(#[SensitiveParameter] string $otp): void
    {
        // Guideline §3.3.3.2: an OTP is exactly six digits.
        if (preg_match('/^\d{6}$/', $otp) !== 1) {
            throw new ApiException('INVALID_OTP', 'The OTP must be exactly six digits, as generated in the Fatoora portal.', 422, [['field' => 'otp', 'code' => 'INVALID_OTP', 'message' => 'Enter the six-digit OTP.']]);
        }
    }

    /**
     * @param  list<int>  $allowedSteps
     * @return array{0: object, 1: array<string, mixed>, 2: object}
     */
    private function load(string $sessionId, array $allowedSteps): array
    {
        $session = DB::table('onboarding_sessions')->where('id', $sessionId)->first() ?? throw ApiException::notFound();
        if ($session->status !== 'in_progress' || ! in_array((int) $session->current_step, $allowedSteps, true)) {
            throw new ApiException('ONBOARDING_STEP_NOT_AVAILABLE', 'This onboarding step is not available now; check the session for the current step.', 409);
        }
        $egs = DB::table('egs_units')->where('id', $session->egs_unit_id)->first() ?? throw ApiException::notFound();

        return [$session, json_decode((string) $session->state, true) ?: [], $egs];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $details
     */
    private function recordStep(object $session, array $state, string $step, string $status, array $details, int $nextStep): void
    {
        $state['steps'][$step] = ['status' => $status, 'at' => now()->toIso8601String(), ...$details];
        DB::table('onboarding_sessions')->where('id', $session->id)->update([
            'state' => json_encode($state),
            'current_step' => $nextStep,
            'updated_at' => now(),
        ]);
    }

    private function complianceCredentialId(string $sessionId): string
    {
        return DB::table('zatca_credentials')->where('onboarding_session_id', $sessionId)->where('kind', 'compliance')->where('status', 'active')->value('id')
            ?? throw new ApiException('COMPLIANCE_CSID_REQUIRED', 'Request the compliance CSID first.', 409);
    }

    private function client(object $egs): ZatcaClient
    {
        try {
            return new ZatcaClient(ApiProfile::forEgsUnit($egs->id), (int) config('fatoora.submission.timeout_seconds', 30));
        } catch (RuntimeException $e) {
            throw new ApiException('ZATCA_ENVIRONMENT_NOT_AVAILABLE', $e->getMessage(), 422);
        }
    }

    private function csrPublicKey(string $csrPem): string
    {
        return openssl_pkey_get_details(openssl_csr_get_public_key($csrPem))['key'];
    }

    /** @return list<array<string, mixed>> */
    private function explained(GatewayResponse $response): array
    {
        return array_map(fn (array $message) => [...$message, 'explanation' => $this->catalog->explain('zatca_api', $message['code'])], $response->messages);
    }

    private function fail(string $code, string $message, GatewayResponse $response): never
    {
        $status = match ($response->outcome->failureClass()) {
            'transient' => 502,
            'credential' => 409,
            default => 422,
        };

        throw new ApiException($code, $message, $status, $this->explained($response) ?: [['code' => $response->outcome->value, 'message' => $response->transportError ?? "HTTP {$response->httpStatus}"]]);
    }
}
