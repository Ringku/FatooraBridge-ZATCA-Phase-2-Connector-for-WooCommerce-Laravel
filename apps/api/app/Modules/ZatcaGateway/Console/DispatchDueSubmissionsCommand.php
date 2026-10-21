<?php

namespace App\Modules\ZatcaGateway\Console;

use App\Modules\ZatcaGateway\Application\Jobs\SubmitDocumentJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Scheduler entry point (every minute) and reconciliation: queues submissions whose retry is
 * due, stale claims of crashed workers, and signed documents whose submit job was lost. The
 * job itself re-checks under row locks, so dispatching twice is harmless.
 */
class DispatchDueSubmissionsCommand extends Command
{
    protected $signature = 'fatoora:submissions:dispatch {--limit=500}';

    protected $description = 'Queue ZATCA submissions that are due (retries, stale claims, lost jobs)';

    public function handle(): int
    {
        $staleBefore = now()->subSeconds((int) config('fatoora.submission.stale_after_seconds', 600));
        $due = DB::select('SELECT organization_id, document_id FROM fb_due_submissions(?, ?, ?)', [now(), $staleBefore, (int) $this->option('limit')]);

        foreach ($due as $row) {
            SubmitDocumentJob::dispatch($row->organization_id, $row->document_id);
        }
        $this->info(count($due).' submission(s) queued.');

        return self::SUCCESS;
    }
}
