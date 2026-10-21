<?php

namespace App\Modules\Documents\Application\Jobs;

use App\Modules\Documents\Application\Actions\ValidateDocument;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Tenancy\Contracts\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Validates a newly created document in the background. Carries the organization id and
 * runs inside its tenant context, so row-level security applies to the worker too.
 */
class ValidateDocumentJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** The SDK starts a JVM per run; allow for it. */
    public int $timeout = 180;

    public function __construct(
        public readonly string $organizationId,
        public readonly string $documentId,
        public readonly bool $withSdk,
    ) {
        $this->onQueue('validation');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(TenantContext $tenant, ValidateDocument $validate): void
    {
        $tenant->run($this->organizationId, function () use ($validate) {
            $document = Document::query()->find($this->documentId);
            if ($document !== null) {
                $validate->handle($document, $this->withSdk);
            }
        });
    }
}
