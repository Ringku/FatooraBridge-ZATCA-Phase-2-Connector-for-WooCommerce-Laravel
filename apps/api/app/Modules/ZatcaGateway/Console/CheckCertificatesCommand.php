<?php

namespace App\Modules\ZatcaGateway\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Daily certificate monitoring: production CSIDs that expire soon or have expired. An expired
 * certificate stops signing for its unit (EgsChain ignores it), so renewal must happen first.
 * Needs the owner connection, as it looks across organizations.
 */
class CheckCertificatesCommand extends Command
{
    protected $signature = 'fatoora:certificates:check {--days= : Warn this many days ahead} {--database=pgsql_owner}';

    protected $description = 'Report production CSID certificates that expire soon or have expired';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('fatoora.onboarding.certificate_warning_days', 30));

        $rows = DB::connection((string) $this->option('database'))
            ->table('zatca_credentials as c')
            ->join('certificates as cert', 'cert.zatca_credential_id', '=', 'c.id')
            ->join('egs_units as e', 'e.id', '=', 'c.egs_unit_id')
            ->where('c.kind', 'production')
            ->where('c.status', 'active')
            ->whereNull('c.revoked_at')
            ->where('cert.not_after', '<=', now()->addDays($days))
            ->orderBy('cert.not_after')
            ->get(['c.organization_id', 'e.id as egs_unit_id', 'e.name', 'e.environment', 'cert.serial', 'cert.not_after']);

        foreach ($rows as $row) {
            $expired = now()->gte($row->not_after);
            Log::warning($expired ? 'zatca.certificate.expired' : 'zatca.certificate.expiring', [
                'organization_id' => $row->organization_id,
                'egs_unit_id' => $row->egs_unit_id,
                'environment' => $row->environment,
                'not_after' => $row->not_after,
            ]);
        }

        if ($rows->isEmpty()) {
            $this->info("No production certificate expires within {$days} days.");
        } else {
            $this->table(['organization', 'EGS unit', 'environment', 'serial', 'not after'], $rows->map(fn ($r) => [$r->organization_id, $r->name, $r->environment, $r->serial, $r->not_after])->all());
        }

        return self::SUCCESS;
    }
}
