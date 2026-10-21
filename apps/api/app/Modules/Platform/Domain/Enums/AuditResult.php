<?php

namespace App\Modules\Platform\Domain\Enums;

enum AuditResult: string
{
    case Success = 'success';
    case Failure = 'failure';
    case Denied = 'denied';
}
