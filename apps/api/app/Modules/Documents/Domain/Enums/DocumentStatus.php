<?php

namespace App\Modules\Documents\Domain\Enums;

/**
 * Document lifecycle (docs/architecture/05-zatca-integration.md §4).
 */
enum DocumentStatus: string
{
    case Draft = 'DRAFT';
    case Queued = 'QUEUED';
    case ValidationFailed = 'VALIDATION_FAILED';
    case Signed = 'SIGNED';
    case Submitted = 'SUBMITTED';
    case Reported = 'REPORTED';
    case ReportedWithWarnings = 'REPORTED_WITH_WARNINGS';
    case Cleared = 'CLEARED';
    case ClearedWithWarnings = 'CLEARED_WITH_WARNINGS';
    case Rejected = 'REJECTED';
    case Retrying = 'RETRYING';
    case Failed = 'FAILED';
    case PartiallyProcessed = 'PARTIALLY_PROCESSED';
    case Cancelled = 'CANCELLED';

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Queued, self::Cancelled],
            self::Queued => [self::ValidationFailed, self::Signed, self::Cancelled],
            self::ValidationFailed => [self::Queued, self::Cancelled],
            self::Signed => [self::Submitted, self::PartiallyProcessed],
            self::Submitted => [
                self::Reported, self::ReportedWithWarnings, self::Cleared, self::ClearedWithWarnings,
                self::Rejected, self::Retrying, self::Failed,
            ],
            self::Retrying => [self::Submitted, self::Failed],
            self::Failed => [self::Retrying],
            self::PartiallyProcessed => [self::Submitted],
            self::Reported, self::ReportedWithWarnings, self::Cleared, self::ClearedWithWarnings,
            self::Rejected, self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->allowedTransitions(), true);
    }

    public function isTerminal(): bool
    {
        return $this->allowedTransitions() === [];
    }

    /** Before signing, a document is not yet part of the hash chain and can still be corrected. */
    public function isEditable(): bool
    {
        return in_array($this, [self::Draft, self::Queued, self::ValidationFailed], true);
    }
}
