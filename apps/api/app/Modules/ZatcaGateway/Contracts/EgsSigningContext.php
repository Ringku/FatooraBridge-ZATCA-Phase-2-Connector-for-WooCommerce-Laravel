<?php

namespace App\Modules\ZatcaGateway\Contracts;

use App\Modules\ComplianceEngine\Contracts\Security\SigningCredential;
use App\Modules\ComplianceEngine\Contracts\Xml\ChainContext;

/**
 * A locked EGS unit ready to sign the next document in its chain.
 */
final readonly class EgsSigningContext
{
    public function __construct(
        public string $egsUnitId,
        public ChainContext $chain,
        public SigningCredential $credential,
    ) {}
}
