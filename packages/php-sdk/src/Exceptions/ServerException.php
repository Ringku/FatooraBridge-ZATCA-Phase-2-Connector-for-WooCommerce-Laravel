<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

/**
 * The API failed on its side (5xx); safe to retry requests that carry an idempotency key.
 */
class ServerException extends FatooraBridgeException {}
