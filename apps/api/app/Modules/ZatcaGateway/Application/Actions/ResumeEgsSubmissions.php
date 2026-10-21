<?php

namespace App\Modules\ZatcaGateway\Application\Actions;

use App\Modules\ZatcaGateway\Application\Jobs\SubmitDocumentJob;
use App\Modules\ZatcaGateway\Domain\SubmissionStatus;
use Illuminate\Support\Facades\DB;

/**
 * Re-activates an EGS unit after its credential problem was fixed (e.g. CSID renewed) and
 * reschedules the submissions paused because of it. Runs inside the tenant context.
 */
final class ResumeEgsSubmissions
{
    /** Returns the number of submissions rescheduled. */
    public function handle(string $egsUnitId): int
    {
        return DB::transaction(function () use ($egsUnitId) {
            DB::table('egs_units')->where('id', $egsUnitId)->where('status', 'credential_error')
                ->update(['status' => 'active', 'updated_at' => now()]);

            $paused = DB::table('submissions')
                ->where('egs_unit_id', $egsUnitId)
                ->where('status', SubmissionStatus::Paused->value)
                ->lockForUpdate()
                ->get(['id', 'organization_id', 'document_id']);

            foreach ($paused as $submission) {
                DB::table('submissions')->where('id', $submission->id)->update([
                    'status' => SubmissionStatus::RetryScheduled->value,
                    'next_attempt_at' => now(),
                    'updated_at' => now(),
                ]);
                SubmitDocumentJob::dispatch($submission->organization_id, $submission->document_id)->afterCommit();
            }

            return $paused->count();
        });
    }
}
