<?php

namespace App\Modules\ZatcaGateway\Contracts\Gateway;

use SensitiveParameter;

/**
 * Basic-auth pair for the ZATCA APIs: the binarySecurityToken exactly as ZATCA returned it,
 * and its secret. Never logged; __debugInfo hides the secret.
 */
final readonly class GatewayCredential
{
    public function __construct(
        public string $binarySecurityToken,
        #[SensitiveParameter] public string $secret,
    ) {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['binarySecurityToken' => substr($this->binarySecurityToken, 0, 12).'…', 'secret' => '[REDACTED]'];
    }
}
