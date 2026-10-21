<?php

namespace App\Modules\ComplianceEngine\Contracts\Validation;

enum LayerStatus: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    /** Not run because an earlier layer failed or the layer does not apply yet. */
    case Skipped = 'skipped';
    /** The validator is not installed or configured; never to be read as "passed". */
    case Unavailable = 'unavailable';
}
