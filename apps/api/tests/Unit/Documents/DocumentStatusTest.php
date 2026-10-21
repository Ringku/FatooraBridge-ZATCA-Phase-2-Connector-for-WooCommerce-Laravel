<?php

namespace Tests\Unit\Documents;

use App\Modules\Documents\Domain\Enums\DocumentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DocumentStatusTest extends TestCase
{
    #[Test]
    public function final_outcomes_are_terminal(): void
    {
        foreach ([DocumentStatus::Reported, DocumentStatus::ReportedWithWarnings, DocumentStatus::Cleared,
            DocumentStatus::ClearedWithWarnings, DocumentStatus::Rejected, DocumentStatus::Cancelled] as $status) {
            $this->assertTrue($status->isTerminal(), $status->value);
        }
        $this->assertFalse(DocumentStatus::Failed->isTerminal(), 'FAILED can be retried by an admin');
    }

    /** @return iterable<string, array{DocumentStatus, DocumentStatus}> */
    public static function forbiddenTransitions(): iterable
    {
        yield 'signed documents cannot be edited again' => [DocumentStatus::Signed, DocumentStatus::Queued];
        yield 'signed documents cannot be cancelled' => [DocumentStatus::Signed, DocumentStatus::Cancelled];
        yield 'signing cannot be skipped' => [DocumentStatus::Queued, DocumentStatus::Submitted];
        yield 'rejected is final' => [DocumentStatus::Rejected, DocumentStatus::Retrying];
        yield 'reported is final' => [DocumentStatus::Reported, DocumentStatus::Submitted];
        yield 'retry gives up only via FAILED' => [DocumentStatus::Retrying, DocumentStatus::Rejected];
    }

    #[Test]
    #[DataProvider('forbiddenTransitions')]
    public function forbidden_transitions_are_refused(DocumentStatus $from, DocumentStatus $to): void
    {
        $this->assertFalse($from->canTransitionTo($to));
    }

    #[Test]
    public function only_unsigned_states_are_editable(): void
    {
        $editable = array_filter(DocumentStatus::cases(), fn (DocumentStatus $s) => $s->isEditable());

        $this->assertEqualsCanonicalizing(
            [DocumentStatus::Draft, DocumentStatus::Queued, DocumentStatus::ValidationFailed],
            array_values($editable),
        );
    }

    #[Test]
    public function every_non_terminal_status_can_reach_a_terminal_one(): void
    {
        foreach (DocumentStatus::cases() as $start) {
            $seen = [];
            $queue = [$start];
            $reachesTerminal = false;
            while ($queue !== []) {
                $status = array_shift($queue);
                if ($status->isTerminal()) {
                    $reachesTerminal = true;
                    break;
                }
                foreach ($status->allowedTransitions() as $next) {
                    if (! isset($seen[$next->value])) {
                        $seen[$next->value] = true;
                        $queue[] = $next;
                    }
                }
            }
            $this->assertTrue($reachesTerminal, "{$start->value} has no path to a final state");
        }
    }
}
