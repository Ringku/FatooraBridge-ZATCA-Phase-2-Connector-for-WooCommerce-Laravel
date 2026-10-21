<?php

namespace App\Modules\ZatcaGateway\Onboarding;

use App\Modules\ComplianceEngine\Contracts\Security\CertificateInfo;
use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\Platform\Contracts\SecretVault;
use App\Modules\ZatcaGateway\Contracts\EgsCredentials;
use App\Modules\ZatcaGateway\Contracts\Gateway\CsidResult;
use App\Modules\ZatcaGateway\Contracts\Gateway\GatewayCredential;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Keeps CSIDs ZATCA issued: the secret goes into the vault, the public certificate into
 * `certificates`, and `zatca_credentials` points at both. Runs inside the tenant context.
 */
final class CredentialStore
{
    public function __construct(
        private readonly SecretVault $vault,
        private readonly CertificateService $certificates,
    ) {}

    /**
     * @return array{0: string, 1: CertificateInfo} [credential id, certificate]
     *
     * @throws ApiException CERTIFICATE_MISMATCH when the certificate is unusable or not for the EGS unit's key
     */
    public function store(object $egs, string $kind, CsidResult $csid, string $expectedPublicKeyPem, ?string $onboardingSessionId = null): array
    {
        try {
            $certificate = $this->certificates->parse($csid->certificateBase64());
        } catch (InvalidArgumentException) {
            $certificate = null;
        }
        if ($certificate === null || trim($certificate->publicKeyPem) !== trim($expectedPublicKeyPem)) {
            throw new ApiException('CERTIFICATE_MISMATCH', 'ZATCA returned a certificate that cannot be read or is not for this EGS unit\'s key.', 502);
        }

        $credentialId = (string) Str::uuid7();
        DB::table('zatca_credentials')->insert([
            'id' => $credentialId,
            'organization_id' => $egs->organization_id,
            'egs_unit_id' => $egs->id,
            'onboarding_session_id' => $onboardingSessionId,
            'kind' => $kind,
            'vault_ref' => $this->vault->put($egs->environment, EgsCredentials::CSID_SECRET_PURPOSE, $csid->credential->secret),
            'request_id' => $csid->requestId,
            'status' => 'active',
            'issued_at' => now(),
            'expires_at' => $certificate->notAfter,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('certificates')->insert([
            'id' => (string) Str::uuid7(),
            'organization_id' => $egs->organization_id,
            'zatca_credential_id' => $credentialId,
            'certificate_pem' => $certificate->pem(),
            'serial' => $certificate->serialNumber,
            'issuer' => $certificate->issuerName,
            'subject' => $certificate->subject,
            'fingerprint_sha256' => hash('sha256', base64_decode($certificate->base64)),
            'not_before' => $certificate->notBefore,
            'not_after' => $certificate->notAfter,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$credentialId, $certificate];
    }

    /** Gateway credential of a stored CSID, with the secret read from the vault. */
    public function gatewayCredential(string $credentialId): GatewayCredential
    {
        $row = DB::table('zatca_credentials as c')
            ->join('certificates as cert', 'cert.zatca_credential_id', '=', 'c.id')
            ->join('egs_units as e', 'e.id', '=', 'c.egs_unit_id')
            ->where('c.id', $credentialId)
            ->first(['c.vault_ref', 'cert.certificate_pem', 'e.environment'])
            ?? throw new RuntimeException('Unknown ZATCA credential.');

        return new GatewayCredential(
            EgsCredentials::binarySecurityToken($row->certificate_pem),
            $this->vault->get($row->vault_ref, $row->environment, EgsCredentials::CSID_SECRET_PURPOSE),
        );
    }
}
