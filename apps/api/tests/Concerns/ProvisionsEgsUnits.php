<?php

namespace Tests\Concerns;

use App\Modules\ComplianceEngine\Security\CertificateService;
use App\Modules\ComplianceEngine\Security\VaultKeyOperator;
use App\Modules\Platform\Contracts\SecretVault;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\Tenancy\Domain\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestSigningKeys;

/**
 * An active EGS unit with a test key in the real vault and a self-signed certificate
 * standing in for a production CSID (onboarding arrives in Phase 11).
 */
trait ProvisionsEgsUnits
{
    protected function provisionEgsUnit(Organization $organization, string $environment = 'sandbox'): string
    {
        [$privatePem, $certificatePem] = TestSigningKeys::keyAndCertificate();
        $certificate = app(CertificateService::class)->parse($certificatePem);

        return app(TenantContext::class)->run($organization->id, function () use ($organization, $environment, $privatePem, $certificatePem, $certificate) {
            $vault = app(SecretVault::class);
            $profileId = (string) Str::uuid7();
            DB::table('zatca_api_profiles')->insert([
                'id' => $profileId, 'code' => "test-{$environment}-".Str::random(6), 'environment' => $environment,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            $egsId = (string) Str::uuid7();
            DB::table('egs_units')->insert([
                'id' => $egsId,
                'organization_id' => $organization->id,
                'zatca_api_profile_id' => $profileId,
                'name' => 'EGS '.Str::random(4),
                'environment' => $environment,
                'signing_key_ref' => $vault->put($environment, VaultKeyOperator::PURPOSE, $privatePem),
                'status' => 'active',
                'activated_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $credentialId = (string) Str::uuid7();
            DB::table('zatca_credentials')->insert([
                'id' => $credentialId,
                'organization_id' => $organization->id,
                'egs_unit_id' => $egsId,
                'kind' => 'production',
                'vault_ref' => $vault->put($environment, 'csid_secret', 'test-secret'),
                'status' => 'active',
                'issued_at' => now(),
                'expires_at' => $certificate->notAfter,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('certificates')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $organization->id,
                'zatca_credential_id' => $credentialId,
                'certificate_pem' => $certificatePem,
                'serial' => $certificate->serialNumber,
                'issuer' => $certificate->issuerName,
                'subject' => $certificate->subject,
                'fingerprint_sha256' => hash('sha256', base64_decode($certificate->base64)),
                'not_before' => $certificate->notBefore,
                'not_after' => $certificate->notAfter,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $egsId;
        });
    }
}
