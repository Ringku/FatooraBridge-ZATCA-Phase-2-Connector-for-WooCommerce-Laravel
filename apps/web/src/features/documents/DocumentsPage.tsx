import { FilesIcon, MagnifyingGlassIcon } from '@phosphor-icons/react'
import { keepPreviousData, useInfiniteQuery } from '@tanstack/react-query'
import { useNavigate, useSearch } from '@tanstack/react-router'
import { clsx } from 'clsx'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey, useSession } from '../../auth/session'
import { Button } from '../../components/ui/Button'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { EmptyState, Skeleton } from '../../components/ui/Feedback'
import { Input, Select } from '../../components/ui/Field'
import { PageHeader, Panel } from '../../components/ui/Panel'
import { api } from '../../lib/api'
import type { Document } from '../../lib/types'
import { DocumentTable } from './DocumentTable'
import { statusGroups } from './status'

export type DocumentsSearch = { type?: string; status?: string; kind?: string; number?: string; from?: string; to?: string }

const groupValues = Object.fromEntries(Object.entries(statusGroups).map(([key, statuses]) => [key, statuses.join(',')])) as Record<keyof typeof statusGroups, string>

export function DocumentsPage() {
  const { t } = useTranslation()
  const search = useSearch({ from: '/app/documents' })
  const navigate = useNavigate({ from: '/documents' })
  const { environment } = useSession()
  const [number, setNumber] = useState(search.number ?? '')
  // Keep the search box in step when the URL changes (back button, "clear").
  const [urlNumber, setUrlNumber] = useState(search.number)
  if (urlNumber !== search.number) {
    setUrlNumber(search.number)
    setNumber(search.number ?? '')
  }

  const update = (patch: Partial<DocumentsSearch>) => void navigate({ search: (prev) => ({ ...prev, ...patch }), replace: true })

  const query = useInfiniteQuery({
    queryKey: useOrgKey('documents', environment, search),
    queryFn: ({ pageParam, signal }) =>
      api.page<Document>(
        '/app/documents',
        {
          limit: 25,
          cursor: pageParam,
          'filter[environment]': environment,
          'filter[type]': search.type,
          'filter[status]': search.status,
          'filter[kind]': search.kind,
          'filter[number]': search.number,
          'filter[from]': search.from,
          'filter[to]': search.to,
        },
        signal,
      ),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.meta.next_cursor ?? undefined,
    placeholderData: keepPreviousData,
  })

  const documents = query.data?.pages.flatMap((page) => page.data) ?? []
  const filtered = Boolean(search.type || search.status || search.kind || search.number || search.from || search.to)
  const activeGroup = (Object.keys(groupValues) as (keyof typeof groupValues)[]).find((key) => groupValues[key] === search.status)

  const onSearch = (event: FormEvent) => {
    event.preventDefault()
    update({ number: number.trim() || undefined })
  }

  return (
    <>
      <PageHeader title={t('documents.title')} lead={t('documents.lead')} />

      <Panel flush>
        <div className="space-y-3 border-b border-line px-4 py-3.5">
          <div role="tablist" aria-label={t('documents.filterStatus')} className="-mx-1 flex flex-wrap gap-1">
            {(
              [
                ['all', undefined],
                ['accepted', groupValues.accepted],
                ['attention', groupValues.attention],
                ['progress', groupValues.progress],
              ] as const
            ).map(([key, value]) => {
              const active = key === 'all' ? !search.status : activeGroup === key
              return (
                <button
                  key={key}
                  type="button"
                  role="tab"
                  aria-selected={active}
                  onClick={() => update({ status: value })}
                  className={clsx('h-8 rounded-md px-3 text-[0.8125rem] font-medium transition-colors', active ? 'bg-brand-700 text-white' : 'text-ink-2 hover:bg-ink/[0.05] hover:text-ink')}
                >
                  {t(`documents.statusGroups.${key}`)}
                </button>
              )
            })}
          </div>

          <div className="grid grid-cols-2 gap-2.5 md:grid-cols-3 xl:grid-cols-[minmax(0,1.4fr)_repeat(4,minmax(0,1fr))]">
            <form onSubmit={onSearch} className="relative col-span-2 md:col-span-3 xl:col-span-1">
              <label htmlFor="doc-number" className="sr-only">
                {t('documents.searchNumber')}
              </label>
              <MagnifyingGlassIcon aria-hidden className="pointer-events-none absolute inset-y-0 start-3 my-auto size-4 text-ink-3" />
              <Input
                id="doc-number"
                value={number}
                onChange={(e) => setNumber(e.target.value)}
                onBlur={() => number.trim() !== (search.number ?? '') && update({ number: number.trim() || undefined })}
                placeholder={`${t('documents.searchNumber')} — ${t('documents.searchPlaceholder')}`}
                className="ps-9"
                type="search"
              />
            </form>
            <Select aria-label={t('documents.filterType')} value={search.type ?? ''} onChange={(e) => update({ type: e.target.value || undefined })}>
              <option value="">
                {t('documents.filterType')}: {t('common.all')}
              </option>
              {(['invoice', 'credit_note', 'debit_note'] as const).map((type) => (
                <option key={type} value={type}>
                  {t(`docType.${type}`)}
                </option>
              ))}
            </Select>
            <Select aria-label={t('documents.filterKind')} value={search.kind ?? ''} onChange={(e) => update({ kind: e.target.value || undefined })}>
              <option value="">
                {t('documents.filterKind')}: {t('common.all')}
              </option>
              <option value="standard">{t('kind.standardLong')}</option>
              <option value="simplified">{t('kind.simplifiedLong')}</option>
            </Select>
            <label className="col-span-2 flex min-w-0 items-center gap-2 md:col-span-1">
              <span className="shrink-0 text-[0.8125rem] text-ink-3">{t('common.from')}</span>
              <Input type="date" aria-label={t('documents.filterFrom')} value={search.from ?? ''} max={search.to} onChange={(e) => update({ from: e.target.value || undefined })} ltr />
            </label>
            <label className="col-span-2 flex min-w-0 items-center gap-2 md:col-span-1">
              <span className="shrink-0 text-[0.8125rem] text-ink-3">{t('common.to')}</span>
              <Input type="date" aria-label={t('documents.filterTo')} value={search.to ?? ''} min={search.from} onChange={(e) => update({ to: e.target.value || undefined })} ltr />
            </label>
          </div>

          {filtered && (
            <div className="flex justify-end">
              <Button
                variant="quiet"
                size="sm"
                onClick={() => {
                  setNumber('')
                  void navigate({ search: {}, replace: true })
                }}
              >
                {t('common.clear')}
              </Button>
            </div>
          )}
        </div>

        {query.isError ? (
          <div className="p-4">
            <ErrorNotice error={query.error} onRetry={() => void query.refetch()} />
          </div>
        ) : query.isPending ? (
          <div className="space-y-3 p-4" aria-busy="true">
            {Array.from({ length: 8 }, (_, i) => (
              <Skeleton key={i} className="h-9" />
            ))}
          </div>
        ) : documents.length === 0 ? (
          <EmptyState icon={<FilesIcon className="size-5" />} title={filtered ? t('documents.emptyFiltered') : t('documents.empty')}>
            {!filtered && t('documents.emptyLead')}
          </EmptyState>
        ) : (
          <div className={clsx(query.isFetching && !query.isFetchingNextPage && 'opacity-60 transition-opacity')}>
            <DocumentTable documents={documents} />
            <div className="flex items-center justify-between border-t border-line px-4 py-3 text-[0.8125rem] text-ink-3">
              <span className="num">{t('documents.showing', { count: documents.length })}</span>
              {query.hasNextPage && (
                <Button size="sm" onClick={() => void query.fetchNextPage()} loading={query.isFetchingNextPage}>
                  {t('documents.loadMore')}
                </Button>
              )}
            </div>
          </div>
        )}
      </Panel>
    </>
  )
}
