<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

/**
 * No HTTP response was received (DNS, connection, TLS, timeout).
 */
class NetworkException extends FatooraBridgeException
{
    public function __construct(string $message, int $status = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, 'NETWORK_ERROR', previous: $previous);
    }
}
