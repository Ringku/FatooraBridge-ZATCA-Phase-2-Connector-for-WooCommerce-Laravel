<?php

namespace App\Modules\Documents\Domain\Services;

use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Models\DocumentEvent;
use App\Modules\Platform\Contracts\CurrentActor;
use Illuminate\Support\Facades\Context;

/**
 * Writes the per-document technical timeline used by support and the dashboard.
 */
final class DocumentTimeline
{
    public function __construct(private readonly CurrentActor $actor) {}

    /** @param  array<string, mixed>|null  $data */
    public function record(Document $document, string $type, ?string $fromStatus = null, ?string $toStatus = null, ?array $data = null): DocumentEvent
    {
        [$actorType, $actorId] = $this->actor->resolve();

        return DocumentEvent::create([
            'organization_id' => $document->organization_id,
            'document_id' => $document->id,
            'type' => $type,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'data' => $data,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'request_id' => Context::get('request_id'),
            'occurred_at' => now(),
        ]);
    }
}
