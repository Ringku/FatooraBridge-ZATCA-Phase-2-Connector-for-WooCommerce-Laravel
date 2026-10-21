<?php

namespace App\Modules\ZatcaGateway\Contracts\Gateway;

use RuntimeException;

/**
 * The EGS unit cannot call ZATCA right now: no active production CSID, its secret cannot be
 * read, or its API profile is not usable. Treated like a 401: pause, do not burn retries.
 */
final class CredentialUnavailable extends RuntimeException {}
