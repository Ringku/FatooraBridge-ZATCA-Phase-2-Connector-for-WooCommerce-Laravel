<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Data;

/**
 * Payment means codes ZATCA accepts (UNTDID 4461 subset, XML Implementation Standard v1.2 BR-KSA-16).
 */
final class PaymentMeans
{
    public const NOT_DEFINED = '1';

    public const CASH = '10';

    public const CREDIT_TRANSFER = '30';

    public const BANK_ACCOUNT = '42';

    public const CARD = '48';
}
