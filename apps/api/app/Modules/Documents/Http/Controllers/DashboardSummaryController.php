<?php

namespace App\Modules\Documents\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use App\Modules\Documents\Http\Resources\DocumentResource;
use App\Modules\Tenancy\Contracts\TenantContext;
use App\Modules\ZatcaGateway\Contracts\EgsStatusOverview;
use App\Support\Http\ApiResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * GET /app/dashboard/summary: document counts, 30-day volume, items needing attention and a
 * technical health level (green / amber / red) with machine-readable reasons the dashboard
 * explains. This is integration health, not a statement of legal compliance (prompt §32).
 */
class DashboardSummaryController extends Controller
{
    private const DAYS = 30;

    /** Documents a person has to act on. */
    private const ATTENTION = [DocumentStatus::Rejected, DocumentStatus::Failed, DocumentStatus::ValidationFailed, DocumentStatus::Retrying];

    public function __invoke(Request $request, TenantContext $tenant, EgsStatusOverview $egs): JsonResponse
    {
        Gate::authorize('documents.view');
        $environment = $request->validate(['environment' => ['nullable', Rule::in(['test', 'live'])]])['environment'] ?? 'test';

        $today = CarbonImmutable::now(config('fatoora.display_timezone', 'Asia/Riyadh'))->startOfDay();
        $since = $today->subDays(self::DAYS - 1);
        $documents = fn () => Document::query()->where('environment', $environment);

        $byStatus = $documents()->toBase()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status')->map(fn ($n) => (int) $n);
        $byType = $documents()->toBase()->selectRaw('document_type, count(*) as total')->groupBy('document_type')->pluck('total', 'document_type')->map(fn ($n) => (int) $n);
        $perDay = $documents()->toBase()->where('issue_date', '>=', $since->toDateString())
            ->selectRaw('issue_date, count(*) as total')->groupBy('issue_date')->pluck('total', 'issue_date')
            ->mapWithKeys(fn ($n, $date) => [substr((string) $date, 0, 10) => (int) $n]);

        $daily = [];
        for ($day = $since; $day->lte($today); $day = $day->addDay()) {
            $daily[] = ['date' => $day->toDateString(), 'count' => $perDay->get($day->toDateString(), 0)];
        }

        $attention = $documents()->whereIn('status', self::ATTENTION)->latest()->limit(6)->get();
        $units = $egs->for($tenant->require(), $environment);
        $count = fn (DocumentStatus ...$statuses) => array_sum(array_map(fn (DocumentStatus $s) => $byStatus->get($s->value, 0), $statuses));

        return ApiResponse::ok([
            'environment' => $environment,
            'totals' => [
                'all' => $byStatus->sum(),
                'this_month' => $documents()->where('issue_date', '>=', $today->startOfMonth()->toDateString())->count(),
                'accepted' => $count(DocumentStatus::Reported, DocumentStatus::ReportedWithWarnings, DocumentStatus::Cleared, DocumentStatus::ClearedWithWarnings),
                'reported' => $count(DocumentStatus::Reported, DocumentStatus::ReportedWithWarnings),
                'cleared' => $count(DocumentStatus::Cleared, DocumentStatus::ClearedWithWarnings),
                'with_warnings' => $count(DocumentStatus::ReportedWithWarnings, DocumentStatus::ClearedWithWarnings),
                'in_progress' => $count(DocumentStatus::Draft, DocumentStatus::Queued, DocumentStatus::Signed, DocumentStatus::Submitted, DocumentStatus::Retrying),
                'needs_attention' => $count(DocumentStatus::Rejected, DocumentStatus::Failed, DocumentStatus::ValidationFailed),
            ],
            'by_status' => $byStatus,
            'by_type' => $byType,
            'daily' => $daily,
            'attention' => $attention->map(fn (Document $document) => (new DocumentResource($document))->toArray($request))->all(),
            'egs' => $units,
            'health' => $this->health($units, $byStatus->all()),
        ]);
    }

    /**
     * @param  array<string, int>  $units
     * @param  array<string, int>  $byStatus
     * @return array{level: string, reasons: list<array{code: string, level: string, count?: int}>}
     */
    private function health(array $units, array $byStatus): array
    {
        $reasons = [];
        $add = function (string $code, string $level, int $count = 1) use (&$reasons) {
            if ($count > 0) {
                $reasons[] = ['code' => $code, 'level' => $level, 'count' => $count];
            }
        };

        $add('EGS_CREDENTIAL_ERROR', 'red', $units['credential_error']);
        $add('CERTIFICATE_EXPIRED', 'red', $units['certificates_expired']);
        $add('SUBMISSIONS_FAILED', 'red', $byStatus[DocumentStatus::Failed->value] ?? 0);
        $add('NO_ACTIVE_EGS_UNIT', 'amber', $units['active'] === 0 ? 1 : 0);
        $add('CERTIFICATE_EXPIRING', 'amber', $units['certificates_expiring']);
        $add('DOCUMENTS_REJECTED', 'amber', $byStatus[DocumentStatus::Rejected->value] ?? 0);
        $add('DOCUMENTS_INVALID', 'amber', $byStatus[DocumentStatus::ValidationFailed->value] ?? 0);
        $add('SUBMISSIONS_RETRYING', 'amber', $byStatus[DocumentStatus::Retrying->value] ?? 0);

        $levels = array_column($reasons, 'level');

        return [
            'level' => in_array('red', $levels, true) ? 'red' : (in_array('amber', $levels, true) ? 'amber' : 'green'),
            'reasons' => $reasons,
        ];
    }
}
