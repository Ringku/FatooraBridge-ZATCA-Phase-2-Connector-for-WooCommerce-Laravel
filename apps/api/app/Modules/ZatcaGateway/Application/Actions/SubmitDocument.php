<?php

namespace App\Modules\ZatcaGateway\Application\Actions;

use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\ComplianceEngine\Contracts\Validation\LayerStatus;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationLayer;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Domain\Services\DocumentStateMachine;
use App\Modules\Documents\Domain\Services\DocumentTimeline;
use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\ZatcaGateway\Application\Jobs\SubmitDocumentJob;
use App\Modules\ZatcaGateway\Contracts\EgsCredentials;
use App\Modules\ZatcaGateway\Contracts\ErrorCatalog;
use App\Modules\ZatcaGateway\Contracts\Gateway\CredentialUnavailable;
use App\Modules\ZatcaGateway\Contracts\Gateway\GatewayResponse;
use App\Modules\ZatcaGateway\Contracts\Gateway\Outcome;
use App\Modules\ZatcaGateway\Contracts\Gateway\ZatcaClient;
use App\Modules\ZatcaGateway\Domain\SubmissionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sends a signed document to ZATCA (reporting or clearance) and records what happened
 * (docs/architecture/05 §4).
 *
 * 1. Claim: under row locks, the submission becomes `in_flight` and the document SUBMITTED.
 *    Only a due submission can be claimed, so two workers never send the same document.
 * 2. Call ZATCA outside any transaction, always with the identical stored signed XML; a
 *    resend after a timeout is therefore answered as a duplicate (register Z-API-09).
 * 3. Every HTTP exchange is written as an append-only attempt with ZATCA's response.
 * 4. Conclude: accepted, rejected (permanent), retry with backoff (transient), pause the EGS
 *    unit (credential) or fail for admin review (unknown).
 */
final class SubmitDocument
{
    public const NOT_DUE = 'not_due';

    public function __construct(
        private readonly EgsCredentials $credentials,
        private readonly ArtifactStore $artifacts,
        private readonly DocumentStateMachine $stateMachine,
        private readonly DocumentTimeline $timeline,
        private readonly ErrorCatalog $catalog,
    ) {}

    /** Returns the submission status after this run, or NOT_DUE when there was nothing to send. */
    public function handle(Document $document): string
    {
        $claimed = $this->claim($document);
        if ($claimed === null) {
            return self::NOT_DUE;
        }
        [$document, $submission] = $claimed;

        try {
            [$profile, $credential] = $this->credentials->production($document->egs_unit_id);
        } catch (CredentialUnavailable $e) {
            return DB::transaction(fn () => $this->pause($this->lockDocument($document), $submission->id, $e->getMessage()));
        }

        $xml = $this->artifacts->get($document, 'signed_xml') ?? throw new RuntimeException("Signed XML of document {$document->id} is missing.");
        $hash = (string) DB::table('document_hashes')->where('document_id', $document->id)->value('invoice_hash');
        $client = new ZatcaClient($profile, (int) config('fatoora.submission.timeout_seconds', 30));

        $channel = $submission->channel;
        if ($channel === 'clearance') {
            $started = CarbonImmutable::now();
            $response = $client->clear($credential, $xml, $hash, $document->zatca_uuid);
            $this->recordAttempt($document, $submission->id, 'clearance', $response, $started, $profile->code);

            if ($response->outcome === Outcome::ClearanceDisabled) {
                // ZATCA switched clearance off: the standard document is reported instead (Z-API-07).
                $channel = 'reporting';
                DB::table('submissions')->where('id', $submission->id)->update(['channel' => $channel, 'updated_at' => now()]);
                $this->timeline->record($document, 'clearance_disabled', data: ['message' => $response->errors()[0]['message'] ?? null]);
            }
        }
        if ($channel === 'reporting') {
            $started = CarbonImmutable::now();
            $clearanceEnabled = $document->invoice_kind === InvoiceKind::Simplified;
            $response = $client->report($credential, $xml, $hash, $document->zatca_uuid, $clearanceEnabled);
            $this->recordAttempt($document, $submission->id, 'reporting', $response, $started, $profile->code);
        }

        return DB::transaction(fn () => $this->conclude($this->lockDocument($document), $submission->id, $channel, $response, $profile->code));
    }

    /** @return array{0: Document, 1: object}|null */
    private function claim(Document $document): ?array
    {
        return DB::transaction(function () use ($document) {
            $document = $this->lockDocument($document);
            $submission = DB::table('submissions')->where('document_id', $document->id)->lockForUpdate()->first();

            if ($submission === null) {
                if ($document->status !== DocumentStatus::Signed) {
                    return null;
                }
                DB::table('submissions')->insert([
                    'id' => (string) Str::uuid7(),
                    'organization_id' => $document->organization_id,
                    'document_id' => $document->id,
                    'egs_unit_id' => $document->egs_unit_id,
                    'channel' => $this->channelFor($document),
                    'status' => SubmissionStatus::Pending->value,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $submission = DB::table('submissions')->where('document_id', $document->id)->lockForUpdate()->first();
            }

            $staleBefore = now()->subSeconds((int) config('fatoora.submission.stale_after_seconds', 600));
            $due = match (SubmissionStatus::from($submission->status)) {
                SubmissionStatus::Pending => true,
                SubmissionStatus::RetryScheduled => $submission->next_attempt_at === null || CarbonImmutable::parse($submission->next_attempt_at)->lte(now()),
                SubmissionStatus::InFlight => $submission->claimed_at !== null && CarbonImmutable::parse($submission->claimed_at)->lt($staleBefore),
                default => false,
            };
            if (! $due || ! in_array($document->status, [DocumentStatus::Signed, DocumentStatus::Retrying, DocumentStatus::Submitted], true)) {
                return null;
            }

            if ($submission->status === SubmissionStatus::InFlight->value) {
                $this->timeline->record($document, 'submission_reconciled', data: ['claimed_at' => $submission->claimed_at]);
            }
            DB::table('submissions')->where('id', $submission->id)->update([
                'status' => SubmissionStatus::InFlight->value,
                'claimed_at' => now(),
                'next_attempt_at' => null,
                'updated_at' => now(),
            ]);
            $document->forceFill(['zatca_status' => 'submitting'])->save();
            if ($document->status !== DocumentStatus::Submitted) {
                $this->stateMachine->transition($document, DocumentStatus::Submitted, ['channel' => $submission->channel]);
            }

            return [$document, $submission];
        });
    }

    private function recordAttempt(Document $document, string $submissionId, string $endpoint, GatewayResponse $response, CarbonImmutable $started, string $profileCode): void
    {
        DB::transaction(function () use ($document, $submissionId, $endpoint, $response, $started, $profileCode) {
            $submission = DB::table('submissions')->where('id', $submissionId)->lockForUpdate()->first();
            $attemptNo = $submission->attempt_count + 1;
            $attemptId = (string) Str::uuid7();

            DB::table('submission_attempts')->insert([
                'id' => $attemptId,
                'organization_id' => $document->organization_id,
                'submission_id' => $submissionId,
                'attempt_no' => $attemptNo,
                'endpoint' => $endpoint,
                'request_id' => $response->body['requestID'] ?? null,
                'http_status' => $response->httpStatus,
                'outcome' => $response->outcome->value,
                'duration_ms' => $response->durationMs,
                'failure_class' => $response->outcome->failureClass(),
                'error_message' => $response->transportError ?? ($response->errors()[0]['message'] ?? null),
                'started_at' => $started,
                'finished_at' => now(),
            ]);

            // The body never contains a secret here; the client redacts one if present anyway.
            $rawKey = $response->body === null ? null : $this->artifacts->putRaw(
                $document,
                "zatca/attempt-{$attemptNo}-{$endpoint}.json",
                (string) json_encode($response->body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            );
            DB::table('zatca_responses')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $document->organization_id,
                'submission_attempt_id' => $attemptId,
                'status_value' => $response->status,
                'validation_results' => $response->messages === [] ? null : json_encode($response->messages, JSON_UNESCAPED_UNICODE),
                'raw_storage_key' => $rawKey,
                'received_at' => now(),
            ]);

            DB::table('submissions')->where('id', $submissionId)->update([
                'attempt_count' => $attemptNo,
                'last_outcome' => $response->outcome->value,
                'submitted_at' => $submission->submitted_at ?? ($response->httpStatus !== null ? now() : null),
                'updated_at' => now(),
            ]);

            // A duplicate answer describes the earlier submission, and a 303 is a routing hint:
            // neither says anything about this document's content.
            if ($response->messages !== [] && ! in_array($response->outcome, [Outcome::ClearanceDisabled, Outcome::AlreadySubmitted], true)) {
                $this->storeMessages($document, $response, $profileCode);
            }
        });
    }

    private function conclude(Document $document, string $submissionId, string $channel, GatewayResponse $response, string $profileCode): string
    {
        $outcome = $response->outcome;

        if ($outcome->isSuccess()) {
            if ($channel === 'clearance') {
                $cleared = $response->clearedXml;
                if ($cleared === null || ! str_contains($cleared, "<cbc:UUID>{$document->zatca_uuid}</cbc:UUID>")) {
                    return $this->fail($document, $submissionId, 'unknown', 'ZATCA accepted the clearance without returning the cleared invoice.');
                }
                if (! $this->artifacts->has($document, 'cleared_xml')) {
                    $this->artifacts->put($document, 'cleared_xml', $cleared, 'application/xml', 'xml');
                }
            }

            $status = match (true) {
                $channel === 'clearance' && $outcome === Outcome::AcceptedWithWarnings => DocumentStatus::ClearedWithWarnings,
                $channel === 'clearance' => DocumentStatus::Cleared,
                $outcome === Outcome::AcceptedWithWarnings => DocumentStatus::ReportedWithWarnings,
                default => DocumentStatus::Reported,
            };
            $this->finish($submissionId, SubmissionStatus::Succeeded, null);
            $document->forceFill(['zatca_status' => strtolower($status->value)])->save();
            $this->stateMachine->transition($document, $status, [
                'channel' => $channel,
                'http_status' => $response->httpStatus,
                'zatca_status' => $response->status,
                'duplicate' => $outcome === Outcome::AlreadySubmitted,
                'warnings' => count($response->warnings()),
            ]);

            return SubmissionStatus::Succeeded->value;
        }

        return match ($outcome->failureClass()) {
            'transient' => $this->retryLater($document, $submissionId, $response),
            'credential' => $this->pause($document, $submissionId, 'ZATCA refused the EGS unit\'s credentials (HTTP '.$response->httpStatus.').'),
            default => $outcome === Outcome::Rejected
                ? $this->reject($document, $submissionId, $response)
                : $this->fail($document, $submissionId, $outcome->failureClass() ?? 'unknown', "Unexpected ZATCA answer ({$outcome->value}, HTTP {$response->httpStatus}).", $profileCode),
        };
    }

    private function reject(Document $document, string $submissionId, GatewayResponse $response): string
    {
        $this->finish($submissionId, SubmissionStatus::Rejected, 'permanent');
        $document->forceFill(['zatca_status' => 'rejected'])->save();
        $this->stateMachine->transition($document, DocumentStatus::Rejected, [
            'http_status' => $response->httpStatus,
            'zatca_status' => $response->status,
            'codes' => array_values(array_unique(array_filter(array_column($response->errors(), 'code')))),
        ]);

        return SubmissionStatus::Rejected->value;
    }

    private function retryLater(Document $document, string $submissionId, GatewayResponse $response): string
    {
        $submission = DB::table('submissions')->where('id', $submissionId)->first();
        $used = $submission->attempt_count - $submission->round_started_at_attempt;
        if ($used >= (int) config('fatoora.submission.max_attempts', 8)) {
            return $this->fail($document, $submissionId, 'transient', "No answer from ZATCA after {$used} attempts.");
        }

        $nextAt = now()->addSeconds($this->backoff($used));
        DB::table('submissions')->where('id', $submissionId)->update([
            'status' => SubmissionStatus::RetryScheduled->value,
            'last_failure_class' => 'transient',
            'next_attempt_at' => $nextAt,
            'claimed_at' => null,
            'updated_at' => now(),
        ]);
        $document->forceFill(['zatca_status' => 'retrying'])->save();
        $this->stateMachine->transition($document, DocumentStatus::Retrying, [
            'reason' => $response->transportError !== null ? 'transport_error' : "http_{$response->httpStatus}",
            'next_attempt_at' => $nextAt->toIso8601String(),
        ]);

        SubmitDocumentJob::dispatch($document->organization_id, $document->id)->delay($nextAt)->afterCommit();

        return SubmissionStatus::RetryScheduled->value;
    }

    /** Credential problems stop the EGS unit instead of burning retries; see ResumeEgsSubmissions. */
    private function pause(Document $document, string $submissionId, string $reason): string
    {
        DB::table('submissions')->where('id', $submissionId)->update([
            'status' => SubmissionStatus::Paused->value,
            'last_failure_class' => 'credential',
            'next_attempt_at' => null,
            'claimed_at' => null,
            'updated_at' => now(),
        ]);
        DB::table('egs_units')->where('id', $document->egs_unit_id)->where('status', 'active')
            ->update(['status' => 'credential_error', 'updated_at' => now()]);

        $document->forceFill(['zatca_status' => 'paused_credentials'])->save();
        $this->stateMachine->transition($document, DocumentStatus::Retrying, ['reason' => 'credential', 'message' => $reason]);
        Log::warning('zatca.submission.paused', ['document_id' => $document->id, 'egs_unit_id' => $document->egs_unit_id, 'reason' => $reason]);

        return SubmissionStatus::Paused->value;
    }

    private function fail(Document $document, string $submissionId, string $class, string $reason, ?string $profileCode = null): string
    {
        $this->finish($submissionId, SubmissionStatus::Failed, $class);
        $document->forceFill(['zatca_status' => 'failed'])->save();
        $this->stateMachine->transition($document, DocumentStatus::Failed, ['failure_class' => $class, 'message' => $reason]);
        Log::warning('zatca.submission.failed', ['document_id' => $document->id, 'failure_class' => $class, 'reason' => $reason, 'profile' => $profileCode]);

        return SubmissionStatus::Failed->value;
    }

    private function finish(string $submissionId, SubmissionStatus $status, ?string $failureClass): void
    {
        DB::table('submissions')->where('id', $submissionId)->update([
            'status' => $status->value,
            'last_failure_class' => $failureClass,
            'next_attempt_at' => null,
            'claimed_at' => null,
            'finalized_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** ZATCA's messages as a "submission" validation layer, with catalog explanations where known. */
    private function storeMessages(Document $document, GatewayResponse $response, string $profileCode): void
    {
        $resultId = (string) Str::uuid7();
        DB::table('validation_results')->insert([
            'id' => $resultId,
            'organization_id' => $document->organization_id,
            'document_id' => $document->id,
            'layer' => ValidationLayer::Submission->value,
            'status' => ($response->errors() === [] ? LayerStatus::Passed : LayerStatus::Failed)->value,
            'validator_version' => $profileCode,
            'compliance_version_id' => $document->compliance_version_id,
            'duration_ms' => $response->durationMs,
            'note' => $response->status,
            'created_at' => now(),
        ]);

        DB::table('validation_errors')->insert(array_map(function (array $message) use ($document, $resultId) {
            $explained = $this->catalog->explain('zatca_api', $message['code']);

            return [
                'id' => (string) Str::uuid7(),
                'organization_id' => $document->organization_id,
                'validation_result_id' => $resultId,
                'code' => $message['code'] ?? 'ZATCA_'.$message['type'],
                'field' => $message['category'],
                'severity' => strtolower($message['type']),
                'message' => $message['message'],
                'solution' => $explained['fix'] ?? null,
                'source' => 'zatca_api',
                'reference' => $explained['reference'] ?? null,
            ];
        }, $response->messages));
    }

    private function channelFor(Document $document): string
    {
        return config('fatoora.submission.channels')[$document->invoice_kind->value]
            ?? throw new RuntimeException("No submission channel for {$document->invoice_kind->value} documents.");
    }

    /** Seconds before the next attempt, with jitter so retries of many documents spread out. */
    private function backoff(int $attemptsUsed): int
    {
        $schedule = (array) config('fatoora.submission.backoff_seconds', [60]);
        $base = (int) ($schedule[min($attemptsUsed - 1, count($schedule) - 1)] ?? 60);
        $jitter = (int) round($base * (int) config('fatoora.submission.jitter_percent', 0) / 100);

        return max(1, $base + random_int(-$jitter, $jitter));
    }

    private function lockDocument(Document $document): Document
    {
        return Document::query()->lockForUpdate()->findOrFail($document->getKey());
    }
}
