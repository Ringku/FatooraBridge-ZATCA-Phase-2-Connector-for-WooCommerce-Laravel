<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

/**
 * The API key lacks the scope for this request, or the address is not allowed (403).
 */
class AuthorizationException extends FatooraBridgeException {}
