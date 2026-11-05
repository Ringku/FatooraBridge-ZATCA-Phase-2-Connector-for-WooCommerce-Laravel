import { ArrowClockwiseIcon, ArrowRightIcon, DownloadSimpleIcon, FilePdfIcon, PaperPlaneTiltIcon } from '@phosphor-icons/react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useParams } from '@tanstack/react-router'
import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey, useSession } from '../../auth/session'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CopyButton } from '../../components/ui/CopyButton'
import { ErrorNotice, useErrorMessage } from '../../components/ui/ErrorNotice'
import { Notice, Skeleton } from '../../components/ui/Feedback'
import { Money } from '../../components/ui/Money'
import { DataList, Panel } from '../../components/ui/Panel'
import { useLocale } from '../../i18n'
import { api } from '../../lib/api'
import { formatDate, formatHijri } from '../../lib/format'
import type { Document, SubmissionReport, TimelineEvent, ValidationReport } from '../../lib/types'
import { LinesTable, PartyCard, TotalsTable } from './DocumentParts'
import { CheckBadge, StatusBadge } from './status'
import { SubmissionPanel } from './SubmissionPanel'
import { Timeline } from './Timeline'

const UNSIGNED = new Set(['DRAFT', 'QUEUED', 'VALIDATION_FAILED', 'CANCELLED'])

export function DocumentDetailPage() {
  const { id } = useParams({ from: '/app/documents/$id' })
  const base = useOrgKey('document', id)
  const document = useQuery({ queryKey: base, queryFn: ({ signal }) => api.get<Document>(`/app/documents/${id}`, undefined, signal) })

  if (document.isError) {
    return (
      <>
        <BackLink />
        <ErrorNotice error={document.error} onRetry={() => void document.refetch()} />
      </>
    )
  }
  if (!document.data) return <DetailSkeleton />
  return <DocumentView document={document.data} />
}

function BackLink() {
  const { t } = useTranslation()
  return (
    <Link to="/documents" className="mb-4 inline-flex items-center gap-1.5 text-[0.8125rem] text-ink-3 hover:text-ink">
      <ArrowRightIcon className="size-3.5 ltr:rotate-180" />
      {t('document.back')}
    </Link>
  )
}

function DocumentView({ document }: { document: Document }) {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const { can } = useSession()
  const queryClient = useQueryClient()
  const errorMessage = useErrorMessage()
  const docKey = useOrgKey('document', document.id)
  const signed = !UNSIGNED.has(document.status)
  const [notice, setNotice] = useState<string | null>(null)

  const submission = useQuery({
    queryKey: [...docKey, 'submission'],
    queryFn: ({ signal }) => api.get<SubmissionReport>(`/app/documents/${document.id}/submission`, undefined, signal),
    // Poll while ZATCA has not answered yet.
    refetchInterval: ['SUBMITTED', 'RETRYING', 'SIGNED', 'QUEUED'].includes(document.status) ? 5_000 : false,
  })
  const validation = useQuery({ queryKey: [...docKey, 'validation'], queryFn: ({ signal }) => api.get<ValidationReport>(`/app/documents/${document.id}/validation`, undefined, signal) })
  const timeline = useQuery({ queryKey: [...docKey, 'timeline'], queryFn: ({ signal }) => api.get<TimelineEvent[]>(`/app/documents/${document.id}/timeline`, undefined, signal) })

  // Refresh the document itself when the submission status moves on.
  const latestStatus = submission.data?.document_status
  useEffect(() => {
    if (latestStatus && latestStatus !== document.status) void queryClient.invalidateQueries({ queryKey: docKey })
  }, [latestStatus, document.status, queryClient, docKey])

  const refreshAll = () => queryClient.invalidateQueries({ queryKey: docKey })
  const submit = useMutation({
    mutationFn: () => api.post(`/app/documents/${document.id}/submit`),
    onSuccess: () => {
      setNotice(t('document.submitted'))
      void refreshAll()
    },
  })
  const retry = useMutation({
    mutationFn: () => api.post(`/app/documents/${document.id}/retry`),
    onSuccess: () => {
      setNotice(t('document.submitted'))
      void refreshAll()
    },
  })
  const download = useMutation({ mutationFn: (file: 'pdf' | 'xml') => downloadFile(document, file) })
  const actionError = submit.error ?? retry.error ?? download.error

  return (
    <>
      <BackLink />

      <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
        <div className="min-w-0">
          <p className="mb-1.5 text-[0.8125rem] text-ink-3">
            {t(`docType.${document.type}`)} · {t(document.kind === 'standard' ? 'kind.standardLong' : 'kind.simplifiedLong')}
          </p>
          <div className="flex flex-wrap items-center gap-3">
            <h1 className="num text-[1.375rem] leading-tight font-semibold tracking-tight text-ink" dir="ltr">
              {document.number}
            </h1>
            <StatusBadge status={document.status} />
            <Badge tone={document.environment === 'test' ? 'gold' : 'brand'} dot={false}>
              {t(`env.${document.environment}`)}
            </Badge>
          </div>
        </div>
        <div className="flex flex-wrap gap-2">
          {signed && (
            <>
              <Button icon={<FilePdfIcon className="size-4" />} onClick={() => download.mutate('pdf')} loading={download.isPending && download.variables === 'pdf'}>
                {t('document.downloadPdf')}
              </Button>
              <Button icon={<DownloadSimpleIcon className="size-4" />} onClick={() => download.mutate('xml')} loading={download.isPending && download.variables === 'xml'}>
                {t('document.downloadXml')}
              </Button>
            </>
          )}
          {can('documents.submit') && document.status === 'SIGNED' && (
            <Button variant="primary" icon={<PaperPlaneTiltIcon className="size-4 flip-rtl" />} onClick={() => submit.mutate()} loading={submit.isPending}>
              {t('document.submit')}
            </Button>
          )}
          {can('documents.submit') && document.status === 'FAILED' && (
            <Button variant="primary" icon={<ArrowClockwiseIcon className="size-4" />} onClick={() => retry.mutate()} loading={retry.isPending}>
              {t('document.retry')}
            </Button>
          )}
        </div>
      </div>

      {notice && !actionError && (
        <Notice tone="ok" className="mb-6">
          {notice}
        </Notice>
      )}
      {actionError && <ErrorNotice error={actionError} className="mb-6" />}

      <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
        <div className="min-w-0 space-y-6">
          <Panel title={t('document.checksTitle')} lead={t('document.checksLead')} flush>
            <div className="grid divide-y divide-line sm:grid-cols-3 sm:divide-x sm:divide-y-0 sm:rtl:divide-x-reverse">
              {(
                [
                  ['checkLocal', 'checkLocalHint', document.statuses.local_validation],
                  ['checkSdk', 'checkSdkHint', document.statuses.sdk_validation],
                  ['checkZatca', 'checkZatcaHint', document.statuses.zatca],
                ] as const
              ).map(([label, hint, value]) => (
                <div key={label} className="px-5 py-4">
                  <p className="text-[0.8125rem] font-medium text-ink">{t(`document.${label}`)}</p>
                  <p className="mb-2.5 text-2xs text-ink-3">{t(`document.${hint}`)}</p>
                  <CheckBadge value={value} />
                </div>
              ))}
            </div>
          </Panel>

          <div className="grid gap-6 md:grid-cols-2">
            <PartyCard title={t('document.seller')} party={document.seller} />
            <PartyCard title={t('document.buyer')} party={document.buyer} empty={t('document.noBuyer')} />
          </div>

          <Panel title={t('document.lines')} flush>
            <LinesTable document={document} />
            <div className="flex justify-end border-t border-line bg-sunken px-5 py-4">
              <TotalsTable document={document} />
            </div>
          </Panel>

          <SubmissionPanel query={submission} />

          <ValidationIssues report={validation.data} error={validation.error ? errorMessage(validation.error) : null} />
        </div>

        <aside className="min-w-0 space-y-6">
          <Panel>
            <p className="text-[0.8125rem] text-ink-3">{t('document.totals.payable')}</p>
            <p className="mt-1 text-[1.75rem] leading-none font-semibold tracking-tight text-ink">
              <Money value={document.totals.payable} currency={document.currency} />
            </p>
            <p className="mt-2 text-[0.8125rem] text-ink-3">
              {t('document.totals.tax')}: <Money value={document.totals.tax} currency={document.currency} className="text-ink-2" />
            </p>
            <div className="my-5 h-px bg-line" />
            <DataList
              columns={1}
              items={[
                {
                  label: t('document.issued'),
                  value: (
                    <>
                      <bdi className="num">{formatDate(document.issue_date, locale)}</bdi>
                      <span className="mx-1.5 text-ink-4">·</span>
                      <bdi className="num text-ink-3" dir="ltr">
                        {document.issue_time.slice(0, 5)}
                      </bdi>
                      <span className="block text-[0.8125rem] text-ink-3">{formatHijri(document.issue_date, locale)}</span>
                    </>
                  ),
                },
                ...(document.supply_date ? [{ label: t('document.supplyDate'), value: <span className="num">{formatDate(document.supply_date, locale)}</span> }] : []),
                {
                  label: t('document.uuid'),
                  value: (
                    <span className="flex items-center gap-1">
                      <span className="truncate font-mono text-[0.75rem] text-ink-2" dir="ltr">
                        {document.uuid}
                      </span>
                      <CopyButton value={document.uuid} />
                    </span>
                  ),
                },
                ...(document.external_ref ? [{ label: t('document.externalRef'), value: <span dir="ltr">{document.external_ref}</span> }] : []),
                ...(document.source ? [{ label: t('document.source'), value: document.source }] : []),
              ]}
            />
          </Panel>

          <QrPanel document={document} signed={signed} />

          <Panel title={t('document.timeline')}>
            {timeline.data ? <Timeline events={timeline.data} /> : timeline.isError ? <ErrorNotice error={timeline.error} /> : <Skeleton className="h-32" />}
          </Panel>
        </aside>
      </div>
    </>
  )
}

function QrPanel({ document, signed }: { document: Document; signed: boolean }) {
  const { t } = useTranslation()
  const key = useOrgKey('document', document.id, 'qr')
  // The tenant header cannot ride on an <img src>, so the SVG is fetched and shown from a blob URL.
  const qr = useQuery({
    queryKey: key,
    enabled: signed,
    staleTime: Infinity,
    queryFn: async () => URL.createObjectURL(new Blob([(await api.text(`/app/documents/${document.id}/qr.svg`)).text], { type: 'image/svg+xml' })),
  })
  useEffect(() => () => void (qr.data && URL.revokeObjectURL(qr.data)), [qr.data])

  return (
    <Panel title={t('document.qrTitle')}>
      {!signed ? (
        <p className="text-[0.8125rem] text-ink-3">{t('document.qrUnavailable')}</p>
      ) : qr.data ? (
        <div className="mx-auto w-44 rounded-md border border-line bg-white p-3">
          <img src={qr.data} alt={t('document.qrTitle')} className="block size-full" />
        </div>
      ) : qr.isError ? (
        <ErrorNotice error={qr.error} />
      ) : (
        <Skeleton className="mx-auto size-44" />
      )}
    </Panel>
  )
}

function ValidationIssues({ report, error }: { report: ValidationReport | undefined; error: string | null }) {
  const { t } = useTranslation()
  const issues = (report?.layers ?? []).flatMap((layer) => layer.issues.map((issue) => ({ ...issue, layer: layer.layer })))

  return (
    <Panel title={t('document.issuesTitle')}>
      {error ? (
        <p className="text-[0.8125rem] text-bad">{error}</p>
      ) : !report ? (
        <Skeleton className="h-16" />
      ) : issues.length === 0 ? (
        <p className="text-[0.8125rem] text-ink-3">{t('document.noIssues')}</p>
      ) : (
        <ul className="divide-y divide-line">
          {issues.map((issue, index) => (
            <li key={`${issue.code}-${index}`} className="py-3 first:pt-0 last:pb-0">
              <div className="flex flex-wrap items-center gap-2">
                <Badge tone={issue.severity === 'error' ? 'bad' : issue.severity === 'warning' ? 'warn' : 'info'}>{t(`document.layers.${issue.layer}`, { defaultValue: issue.layer })}</Badge>
                <code className="font-mono text-[0.75rem] text-ink-2" dir="ltr">
                  {issue.code}
                </code>
                {issue.field && (
                  <code className="font-mono text-[0.75rem] text-ink-3" dir="ltr">
                    {issue.field}
                  </code>
                )}
              </div>
              <p className="mt-1.5 text-[0.8125rem] text-ink" dir="auto">
                {issue.message}
              </p>
              {issue.solution && (
                <p className="mt-1 text-[0.8125rem] text-ink-2" dir="auto">
                  <span className="font-medium text-ink">{t('document.fix')}: </span>
                  {issue.solution}
                </p>
              )}
              {issue.reference && (
                <p className="mt-1 text-2xs text-ink-3" dir="auto">
                  {t('document.reference')}: {issue.reference}
                </p>
              )}
            </li>
          ))}
        </ul>
      )}
    </Panel>
  )
}

async function downloadFile(document: Document, file: 'pdf' | 'xml'): Promise<void> {
  const { blob, headers } = await api.blob(`/app/documents/${document.id}/${file}`)
  const disposition = headers.get('Content-Disposition') ?? ''
  const name = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? `${document.number}.${file}`
  const url = URL.createObjectURL(blob)
  const link = window.document.createElement('a')
  link.href = url
  link.download = name
  link.click()
  setTimeout(() => URL.revokeObjectURL(url), 1_000)
}

function DetailSkeleton() {
  return (
    <div aria-busy="true">
      <Skeleton className="mb-4 h-4 w-32" />
      <Skeleton className="mb-6 h-8 w-72" />
      <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
        <div className="space-y-6">
          <Skeleton className="h-32 rounded-lg" />
          <Skeleton className="h-64 rounded-lg" />
        </div>
        <Skeleton className="h-96 rounded-lg" />
      </div>
    </div>
  )
}
