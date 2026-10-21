<?php

namespace App\Modules\ComplianceEngine\Contracts\Xml;

use InvalidArgumentException;

/**
 * Position of a document in its EGS unit's chain: the invoice counter value (KSA-16) and
 * the previous invoice hash (KSA-13). Assigned under the EGS row lock at signing time.
 */
final readonly class ChainContext
{
    /**
     * Previous invoice hash for the first document of a chain: base64 of the SHA-256 hex
     * digest of "0". XML Implementation Standard v1.2, BR-KSA-26.
     */
    public const FIRST_PREVIOUS_INVOICE_HASH = 'NWZlY2ViNjZmZmM4NmYzOGQ5NTI3ODZjNmQ2OTZjNzljMmRiYzIzOWRkNGU5MWI0NjcyOWQ3M2EyN2ZiNTdlOQ==';

    public function __construct(
        public int $invoiceCounter,
        public string $previousInvoiceHash,
    ) {
        if ($invoiceCounter < 1) {
            throw new InvalidArgumentException('The invoice counter value starts at 1.');
        }
    }

    public static function first(): self
    {
        return new self(1, self::FIRST_PREVIOUS_INVOICE_HASH);
    }
}
