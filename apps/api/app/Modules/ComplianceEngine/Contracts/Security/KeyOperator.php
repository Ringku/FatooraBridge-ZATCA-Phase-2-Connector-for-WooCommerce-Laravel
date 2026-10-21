<?php

namespace App\Modules\ComplianceEngine\Contracts\Security;

/**
 * Private-key operations behind a reference. The key material never leaves the
 * implementation; callers only see signatures and public keys.
 */
interface KeyOperator
{
    /**
     * Creates an ECDSA key pair on the curve ZATCA certificates use and stores the private
     * key. Returns [reference, public key PEM].
     *
     * @return array{0: string, 1: string}
     */
    public function generate(string $environment): array;

    /** ECDSA-SHA256 signature (DER) over $data. */
    public function sign(string $reference, string $environment, string $data): string;
}
