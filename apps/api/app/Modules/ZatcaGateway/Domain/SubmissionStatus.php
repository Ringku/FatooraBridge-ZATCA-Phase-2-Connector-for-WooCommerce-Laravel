<?php

namespace App\Modules\ZatcaGateway\Domain;

/**
 * State of the one submission a signed document has (submissions.status).
 */
enum SubmissionStatus: string
{
    case Pending = 'pending';
    /** Claimed by a worker; the HTTP call may be under way. */
    case InFlight = 'in_flight';
    case RetryScheduled = 'retry_scheduled';
    /** Credential problem: waits for the EGS unit to be fixed, no retries are burnt. */
    case Paused = 'paused';
    case Succeeded = 'succeeded';
    case Rejected = 'rejected';
    case Failed = 'failed';
}
