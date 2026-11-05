<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

/**
 * Duplicate number or external reference, or an idempotency key reused with a different body (409).
 */
class ConflictException extends FatooraBridgeException {}
