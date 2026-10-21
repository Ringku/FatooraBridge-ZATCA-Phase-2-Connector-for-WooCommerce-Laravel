<?php

namespace App\Modules\ZatcaGateway\Contracts;

use App\Modules\ComplianceEngine\Contracts\Security\SigningCredential;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The per-EGS-unit invoice chain (ICV and previous invoice hash).
 *
 * lock() must run inside a database transaction: it takes a row lock on the EGS unit, so
 * documents of one unit are signed strictly one after another (docs/architecture/05 §2).
 * advance() moves the chain forward in the same transaction; on rollback nothing moves.
 */
final class EgsChain
{
    /** Document environment -> EGS environments that may sign it. Test never reaches production. */
    private const ENVIRONMENTS = [
        'test' => ['sandbox', 'simulation'],
        'live' => ['production'],
    ];

    /** Locks the unit that signs documents of this environment, or returns null when none is ready. */
    public function lock(string $documentEnvironment): ?EgsSigningContext
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('EgsChain::lock() must run inside a transaction.');
        }

        $unit = DB::table('egs_units')
            ->where('status', 'active')
            ->whereIn('environment', self::ENVIRONMENTS[$documentEnvironment] ?? [])
            ->whereNotNull('signing_key_ref')
            ->orderBy('activated_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
        if ($unit === null) {
            return null;
        }

        $certificate = DB::table('zatca_credentials as c')
            ->join('certificates as cert', 'cert.zatca_credential_id', '=', 'c.id')
            ->where('c.egs_unit_id', $unit->id)
            ->where('c.kind', 'production')
            ->where('c.status', 'active')
            ->whereNull('c.revoked_at')
            ->where('cert.not_after', '>', now())
            ->orderByDesc('cert.not_after')
            ->value('cert.certificate_pem');
        if ($certificate === null) {
            return null;
        }

        return new EgsSigningContext(
            egsUnitId: $unit->id,
            chain: new ChainContext((int) $unit->last_icv + 1, $unit->last_invoice_hash ?? ChainContext::FIRST_PREVIOUS_INVOICE_HASH),
            credential: new SigningCredential($unit->signing_key_ref, $unit->environment, $certificate),
        );
    }

    public function advance(EgsSigningContext $context, string $invoiceHash): void
    {
        $updated = DB::table('egs_units')
            ->where('id', $context->egsUnitId)
            ->where('last_icv', $context->chain->invoiceCounter - 1)
            ->update([
                'last_icv' => $context->chain->invoiceCounter,
                'last_invoice_hash' => $invoiceHash,
                'updated_at' => now(),
            ]);

        if ($updated !== 1) {
            throw new LogicException('The EGS chain moved while it was locked.');
        }
    }
}
