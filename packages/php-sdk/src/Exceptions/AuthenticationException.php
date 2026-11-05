<?php

declare(strict_types=1);

namespace FatooraBridge\Sdk\Exceptions;

/**
 * The API key is missing, wrong, revoked or expired (401).
 */
class AuthenticationException extends FatooraBridgeException {}
