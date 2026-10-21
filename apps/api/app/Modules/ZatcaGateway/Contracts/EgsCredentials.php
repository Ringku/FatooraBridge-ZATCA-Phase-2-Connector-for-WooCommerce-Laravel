<?php

namespace App\Modules\ZatcaGateway\Contracts;

use App\Modules\Platform\Contracts\SecretVault;
use App\Modules\ZatcaGateway\Contracts\Gateway\ApiProfile;
use App\Modules\ZatcaGateway\Contracts\Gateway\CredentialUnavailable;
use App\Modules\ZatcaGateway\Contracts\Gateway\GatewayCredential;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The API profile and production CSID an EGS unit uses to talk to ZATCA. The secret is read
 * from the vault only for the duration of a call and never leaves the gateway.
 */
final class EgsCredentials
{
    /** Vault purpose of CSID secrets (compliance and production). */
    public const CSID_SECRET_PURPOSE = 'csid_secret';

    public function __construct(private readonly SecretVault $vault) {}

    /**
     * @return array{0: ApiProfile, 1: GatewayCredential}
     *
     * @throws CredentialUnavailable
     */
    public function production(string $egsUnitId): array
    {
        try {
            $profile = ApiProfile::forEgsUnit($egsUnitId);

            // Same choice as EgsChain::lock(), so the CSID that authenticates is the one that signed.
            $row = DB::table('zatca_credentials as c')
                ->join('certificates as cert', 'cert.zatca_credential_id', '=', 'c.id')
                ->join('egs_units as e', 'e.id', '=', 'c.egs_unit_id')
                ->where('c.egs_unit_id', $egsUnitId)
                ->where('c.kind', 'production')
                ->where('c.status', 'active')
                ->whereNull('c.revoked_at')
                ->where('cert.not_after', '>', now())
                ->orderByDesc('cert.not_after')
                ->first(['c.vault_ref', 'cert.certificate_pem', 'e.environment']);
            if ($row === null) {
                throw new CredentialUnavailable('The EGS unit has no active production CSID.');
            }

            return [$profile, new GatewayCredential(
                self::binarySecurityToken($row->certificate_pem),
                $this->vault->get($row->vault_ref, $row->environment, self::CSID_SECRET_PURPOSE),
            )];
        } catch (QueryException $e) {
            throw $e;
        } catch (CredentialUnavailable $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new CredentialUnavailable($e->getMessage(), previous: $e);
        }
    }

    /** ZATCA's binarySecurityToken: base64 of the certificate's base64 text (register Z-API-10). */
    public static function binarySecurityToken(string $certificatePem): string
    {
        return base64_encode((string) preg_replace('/-----[^-]+-----|\s+/', '', $certificatePem));
    }
}
