<?php

namespace App\Modules\Documents\Http\Queries;

use App\Modules\ComplianceEngine\Contracts\Canonical\DocumentType;
use App\Modules\ComplianceEngine\Contracts\Canonical\InvoiceKind;
use App\Modules\Documents\Domain\Enums\DocumentStatus;
use App\Modules\Documents\Domain\Models\Document;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Filtering, sorting and cursor pagination shared by the public and dashboard lists.
 * Only allow-listed filters and sort columns are accepted.
 */
final class DocumentListQuery
{
    private const SORTABLE = ['created_at', 'issue_date', 'number'];

    /** @return CursorPaginator<int, Document> */
    public static function paginate(Request $request, ?DocumentType $type = null): CursorPaginator
    {
        $input = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'sort' => ['nullable', Rule::in([...self::SORTABLE, ...array_map(fn ($c) => "-{$c}", self::SORTABLE)])],
            'filter' => ['nullable', 'array'],
            'filter.type' => ['nullable', Rule::enum(DocumentType::class)],
            'filter.status' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                foreach (explode(',', (string) $value) as $status) {
                    if (DocumentStatus::tryFrom($status) === null) {
                        $fail("Unknown status '{$status}'.");
                    }
                }
            }],
            'filter.kind' => ['nullable', Rule::enum(InvoiceKind::class)],
            'filter.environment' => ['nullable', Rule::in(['test', 'live'])],
            'filter.number' => ['nullable', 'string', 'max:64'],
            'filter.external_ref' => ['nullable', 'string', 'max:255'],
            'filter.from' => ['nullable', 'date_format:Y-m-d'],
            'filter.to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:filter.from'],
        ]);
        $filter = $input['filter'] ?? [];

        $sort = $input['sort'] ?? '-created_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';

        return Document::query()
            ->when($type ?? (isset($filter['type']) ? DocumentType::from($filter['type']) : null), fn ($q, $t) => $q->where('document_type', $t))
            ->when($filter['status'] ?? null, fn ($q, $s) => $q->whereIn('status', explode(',', $s)))
            ->when($filter['kind'] ?? null, fn ($q, $k) => $q->where('invoice_kind', $k))
            ->when($filter['environment'] ?? null, fn ($q, $e) => $q->where('environment', $e))
            ->when($filter['number'] ?? null, fn ($q, $n) => $q->where('number', $n))
            ->when($filter['external_ref'] ?? null, fn ($q, $r) => $q->where('external_ref', $r))
            ->when($filter['from'] ?? null, fn ($q, $d) => $q->where('issue_date', '>=', $d))
            ->when($filter['to'] ?? null, fn ($q, $d) => $q->where('issue_date', '<=', $d))
            ->orderBy(ltrim($sort, '-'), $direction)
            ->orderBy('id', $direction)
            ->cursorPaginate((int) ($input['limit'] ?? 25))
            ->withQueryString();
    }
}
