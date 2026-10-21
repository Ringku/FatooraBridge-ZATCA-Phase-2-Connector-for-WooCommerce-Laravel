<?php

namespace App\Modules\Tenancy\Exceptions;

use LogicException;

/**
 * Thrown when tenant-scoped code runs without an organization context. This is a
 * programming error, never a client error, so it renders as a 500.
 */
class TenantContextMissing extends LogicException
{
    public function __construct()
    {
        parent::__construct('No organization context is set for tenant-scoped work.');
    }
}
