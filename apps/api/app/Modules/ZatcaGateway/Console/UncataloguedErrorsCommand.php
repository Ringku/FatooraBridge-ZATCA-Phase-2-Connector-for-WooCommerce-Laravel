<?php

namespace App\Modules\ZatcaGateway\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Admin work list (docs/architecture/05 §8): ZATCA codes received in submissions that have
 * no catalog explanation yet. Merchants see ZATCA's raw message for these meanwhile.
 * Needs the owner connection, as it looks across organizations.
 */
class UncataloguedErrorsCommand extends Command
{
    protected $signature = 'fatoora:errors:uncatalogued {--database=pgsql_owner}';

    protected $description = 'List ZATCA error/warning codes that the error catalog does not explain yet';

    public function handle(): int
    {
        $rows = DB::connection((string) $this->option('database'))
            ->table('validation_errors as e')
            ->leftJoin('zatca_error_catalog as c', fn ($join) => $join->on('c.code', '=', 'e.code')->where('c.source', '=', 'zatca_api'))
            ->where('e.source', 'zatca_api')
            ->whereIn('e.severity', ['error', 'warning'])
            ->whereNull('c.id')
            ->groupBy('e.code', 'e.severity')
            ->orderByDesc(DB::raw('count(*)'))
            ->get(['e.code', 'e.severity', DB::raw('count(*) as occurrences'), DB::raw('min(e.message) as sample_message')]);

        if ($rows->isEmpty()) {
            $this->info('Every ZATCA code received so far is in the catalog.');

            return self::SUCCESS;
        }

        $this->table(['code', 'severity', 'occurrences', 'sample message'], $rows->map(fn ($row) => (array) $row)->all());

        return self::SUCCESS;
    }
}
