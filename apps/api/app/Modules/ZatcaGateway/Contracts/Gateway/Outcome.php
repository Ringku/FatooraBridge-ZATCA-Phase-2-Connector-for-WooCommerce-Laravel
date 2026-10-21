<?php

namespace App\Modules\ZatcaGateway\Contracts\Gateway;

/**
 * What a ZATCA call meant, independent of the HTTP details (Sandbox API 2.1.0).
 */
enum Outcome: string
{
    case Accepted = 'accepted';                       // 200
    case AcceptedWithWarnings = 'accepted_with_warnings'; // 202
    case Rejected = 'rejected';                       // 400 with validation errors
    case AlreadySubmitted = 'already_submitted';      // 409 (reporting) / 208 (clearance)
    case ClearanceDisabled = 'clearance_disabled';    // 303: report the standard document instead
    case ComplianceRequired = 'compliance_required';  // 428 on renewal
    case Unauthorized = 'unauthorized';               // 401: credential problem
    case NotAcceptable = 'not_acceptable';            // 406: Accept-Version wrong
    case ServerError = 'server_error';                // 5xx / 429
    case TransportError = 'transport_error';          // no response (timeout, DNS, connection)
    case Unexpected = 'unexpected';

    /** How the submission pipeline should react (docs/architecture/05 §4). */
    public function failureClass(): ?string
    {
        return match ($this) {
            self::Accepted, self::AcceptedWithWarnings, self::AlreadySubmitted => null,
            self::ServerError, self::TransportError => 'transient',
            self::Unauthorized => 'credential',
            self::Rejected, self::NotAcceptable, self::ComplianceRequired, self::ClearanceDisabled => 'permanent',
            self::Unexpected => 'unknown',
        };
    }

    public function isSuccess(): bool
    {
        return in_array($this, [self::Accepted, self::AcceptedWithWarnings, self::AlreadySubmitted], true);
    }
}
