<?php

namespace App\Modules\Platform\Contracts;

/**
 * Storage for secrets that must be recoverable (signing keys, CSID secrets). Business code
 * only ever holds the returned reference. Implementations can move to a cloud KMS or vault
 * without changing callers (Decision D7).
 */
interface SecretVault
{
    /** Stores a secret for the current organization and returns its reference. */
    public function put(string $environment, string $purpose, string $plaintext): string;

    /**
     * Returns the plaintext. Fails unless the environment and purpose match what the
     * secret was stored with, so a sandbox secret can never be used in production.
     */
    public function get(string $reference, string $environment, string $purpose): string;

    /** Irreversibly removes the secret material, keeping the record for audit. */
    public function destroy(string $reference): void;
}
