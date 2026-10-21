<?php

namespace App\Modules\Documents\Application\Jobs;

use App\Modules\Documents\Application\Actions\SignDocument;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\ZatcaGateway\Application\Jobs\SubmitDocumentJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Signs a validated document. Runs on its own queue; signing for one EGS unit is serialized
 * by the row lock in EgsChain, so several workers can share the queue safely. A signed document
 * goes straight on to ZATCA unless submission is switched off for it.
 */
class SignDocumentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public readonly string $organizationId,
        public readonly string $documentId,
    ) {
        $this->onQueue('signing');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30];
    }

    public function handle(TenantContext $tenant, SignDocument $sign): void
    {
        $tenant->run($this->organizationId, function () use ($sign) {
            $document = Document::query()->find($this->documentId);
            if ($document !== null && $sign->handle($document) === SignDocument::SIGNED
                && $document->auto_submit && config('fatoora.submission.auto')) {
                SubmitDocumentJob::dispatch($this->organizationId, $this->documentId);
            }
        });
    }
}
