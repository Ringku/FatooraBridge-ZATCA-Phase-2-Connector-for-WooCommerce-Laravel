<?php

namespace App\Modules\Documents\Domain\Services;

use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Support\Http\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * The only way a document's status changes. Each transition is checked against the
 * lifecycle, applied under a row lock (so concurrent workers cannot race), and written
 * to the document timeline in the same transaction.
 */
final class DocumentStateMachine
{
    public function __construct(private readonly DocumentTimeline $timeline) {}

    /**
     * @param  array<string, mixed>|null  $context  reason or technical details for the timeline
     *
     * @throws ApiException INVALID_STATE_TRANSITION
     */
    public function transition(Document $document, DocumentStatus $to, ?array $context = null): Document
    {
        return DB::transaction(function () use ($document, $to, $context) {
            $locked = Document::query()->lockForUpdate()->findOrFail($document->getKey());
            $from = $locked->status;

            if (! $from->canTransitionTo($to)) {
                throw new ApiException(
                    'INVALID_STATE_TRANSITION',
                    "A document in status {$from->value} cannot move to {$to->value}.",
                    409,
                );
            }

            $locked->forceFill(['status' => $to])->save();
            $this->timeline->record($locked, 'status_changed', $from->value, $to->value, $context);

            $document->setRawAttributes($locked->getAttributes(), sync: true);

            return $document;
        });
    }
}
