<?php

namespace App\Modules\ZatcaGateway\Application\Jobs;

use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\ZatcaGateway\Application\Actions\SubmitDocument;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends one signed document to ZATCA. Retries are scheduled by SubmitDocument itself (with
 * backoff and failure classes), never by the queue: a crashed run leaves a stale claim that
 * the dispatcher picks up again (fatoora:submissions:dispatch).
 */
class SubmitDocumentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(
        public readonly string $organizationId,
        public readonly string $documentId,
    ) {
        $this->onQueue('submission');
    }

    public function handle(TenantContext $tenant, SubmitDocument $submit): void
    {
        $tenant->run($this->organizationId, function () use ($submit) {
            $document = Document::query()->find($this->documentId);
            if ($document !== null) {
                $submit->handle($document);
            }
        });
    }
}
