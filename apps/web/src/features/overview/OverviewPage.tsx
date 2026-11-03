import { ArrowLeftIcon, CertificateIcon, CpuIcon, FilesIcon } from '@phosphor-icons/react'
import { useQuery } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { clsx } from 'clsx'
import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey, useSession } from '../../auth/session'
import { buttonClass } from '../../components/ui/Button'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { EmptyState, Skeleton } from '../../components/ui/Feedback'
import { PageHeader, Panel } from '../../components/ui/Panel'
import { useLocale } from '../../i18n'
import { api } from '../../lib/api'
import { daysUntil, formatCount, formatDate, TIME_ZONE } from '../../lib/format'
import type { Summary } from '../../lib/types'
import { DocumentTable } from '../documents/DocumentTable'
import { HealthPanel } from './HealthPanel'
import { VolumeChart } from './VolumeChart'

function greetingKey(): 'morning' | 'evening' {
  const hour = Number(new Intl.DateTimeFormat('en-GB', { hour: 'numeric', hourCycle: 'h23', timeZone: TIME_ZONE }).format(new Date()))
  return hour >= 4 && hour < 12 ? 'morning' : 'evening'
}

export function OverviewPage() {
  const { t } = useTranslation()
  const { user, environment, can } = useSession()
  const key = useOrgKey('summary', environment)
  const summary = useQuery({
    queryKey: key,
    queryFn: ({ signal }) => api.get<Summary>('/app/dashboard/summary', { environment }, signal),
    refetchInterval: 60_000,
  })
  const firstName = user.name.split(/\s+/)[0] ?? user.name

  return (
    <>
      <PageHeader
        title={t('overview.hello', { greeting: t(`greeting.${greetingKey()}`), name: firstName })}
        lead={t('overview.lead')}
        actions={
          <Link to="/documents" className={buttonClass()}>
            <FilesIcon className="size-4" />
            {t('nav.documents')}
          </Link>
        }
      />

      {summary.isError ? (
        <ErrorNotice error={summary.error} onRetry={() => void summary.refetch()} />
      ) : !summary.data ? (
        <OverviewSkeleton />
      ) : (
        <div className="space-y-6">
          <HealthPanel health={summary.data.health} />
          <KpiStrip summary={summary.data} />

          <div className="grid gap-6 xl:grid-cols-3">
            <Panel title={t('overview.volume')} lead={t('overview.volumeLead')} className="xl:col-span-2">
              {summary.data.totals.all === 0 && summary.data.daily.every((d) => d.count === 0) ? (
                <p className="py-10 text-center text-[0.8125rem] text-ink-3">{t('overview.volumeEmpty')}</p>
              ) : (
                <VolumeChart days={summary.data.daily} />
              )}
            </Panel>
            <EgsPanel summary={summary.data} canOnboard={can('egs.onboard')} />
          </div>

          <Panel
            title={t('overview.attentionTitle')}
            flush
            actions={
              summary.data.totals.needs_attention > 0 && (
                <Link to="/documents" search={{ status: 'REJECTED,FAILED,VALIDATION_FAILED' }} className="inline-flex items-center gap-1 text-[0.8125rem] font-medium text-brand-700 hover:underline underline-offset-4">
                  {t('common.viewAll')}
                  <ArrowLeftIcon className="size-3.5 ltr:rotate-180" />
                </Link>
              )
            }
          >
            {summary.data.attention.length === 0 ? (
              <EmptyState title={t('overview.attentionEmpty')} className="py-10" />
            ) : (
              <DocumentTable documents={summary.data.attention} compact />
            )}
          </Panel>
        </div>
      )}
    </>
  )
}

function KpiStrip({ summary }: { summary: Summary }) {
  const { t } = useTranslation()
  const { totals } = summary
  const cells: { label: string; value: number; hint: ReactNode; tone?: 'bad' | 'ok' }[] = [
    { label: t('overview.kpi.thisMonth'), value: totals.this_month, hint: null },
    { label: t('overview.kpi.accepted'), value: totals.accepted, hint: t('overview.kpi.acceptedHint', { reported: formatCount(totals.reported), cleared: formatCount(totals.cleared) }), tone: 'ok' },
    { label: t('overview.kpi.inProgress'), value: totals.in_progress, hint: t('overview.kpi.inProgressHint') },
    { label: t('overview.kpi.attention'), value: totals.needs_attention, hint: t('overview.kpi.attentionHint'), tone: totals.needs_attention > 0 ? 'bad' : undefined },
  ]

  return (
    <dl className="grid grid-cols-2 overflow-hidden rounded-lg border border-line bg-surface shadow-card lg:grid-cols-4">
      {cells.map((cell, index) => (
        <div key={cell.label} className={clsx('min-w-0 px-5 py-4', index > 0 && 'border-line lg:border-s', index % 2 === 1 && 'border-s', index >= 2 && 'border-t lg:border-t-0')}>
          <dt className="text-[0.8125rem] text-ink-3">{cell.label}</dt>
          <dd className={clsx('num mt-1 text-[1.75rem] leading-none font-semibold tracking-tight', cell.tone === 'bad' ? 'text-bad' : 'text-ink')}>{formatCount(cell.value)}</dd>
          {cell.hint && <dd className="mt-2 truncate text-2xs text-ink-3">{cell.hint}</dd>}
        </div>
      ))}
    </dl>
  )
}

function EgsPanel({ summary, canOnboard }: { summary: Summary; canOnboard: boolean }) {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const { egs, by_type: byType } = summary
  const expiryDays = egs.next_certificate_expiry ? daysUntil(egs.next_certificate_expiry) : null

  return (
    <Panel
      title={t('overview.egsTitle')}
      actions={
        <Link to="/egs" className="text-[0.8125rem] font-medium text-brand-700 hover:underline underline-offset-4">
          {t('common.viewAll')}
        </Link>
      }
    >
      {egs.units === 0 ? (
        <div className="py-2 text-center">
          <div className="mx-auto mb-3 grid size-10 place-items-center rounded-full border border-line bg-sunken text-ink-3">
            <CpuIcon className="size-5" />
          </div>
          <p className="text-[0.8125rem] text-ink-2">{t('overview.egsNone')}</p>
          {canOnboard && (
            <Link to="/egs/new" className={buttonClass('primary', 'sm', 'mt-4')}>
              {t('overview.egsStart')}
            </Link>
          )}
        </div>
      ) : (
        <div className="space-y-4">
          <div className="grid grid-cols-2 gap-3">
            <div className="rounded-md bg-sunken px-3 py-2.5">
              <p className="text-2xs text-ink-3">{t('overview.egsActive')}</p>
              <p className="num mt-0.5 text-xl font-semibold text-ink">{formatCount(egs.active)}</p>
            </div>
            <div className="rounded-md bg-sunken px-3 py-2.5">
              <p className="text-2xs text-ink-3">{t('overview.egsOnboarding')}</p>
              <p className="num mt-0.5 text-xl font-semibold text-ink">{formatCount(egs.onboarding)}</p>
            </div>
          </div>
          {egs.next_certificate_expiry && (
            <div className="flex items-start gap-2.5 text-[0.8125rem]">
              <CertificateIcon className={clsx('mt-0.5 size-4 shrink-0', expiryDays !== null && expiryDays <= 30 ? 'text-warn' : 'text-ink-3')} />
              <div>
                <p className="text-ink-3">{t('overview.nextExpiry')}</p>
                <p className="num font-medium text-ink">{formatDate(egs.next_certificate_expiry, locale)}</p>
              </div>
            </div>
          )}
        </div>
      )}

      <div className="mt-5 border-t border-line pt-4">
        <p className="mb-2.5 text-2xs font-medium tracking-wide text-ink-3">{t('overview.byType')}</p>
        <ul className="space-y-2 text-[0.8125rem]">
          {(['invoice', 'credit_note', 'debit_note'] as const).map((type) => (
            <li key={type} className="flex items-center justify-between">
              <span className="text-ink-2">{t(`docType.${type}`)}</span>
              <span className="num font-medium text-ink">{formatCount(byType[type] ?? 0)}</span>
            </li>
          ))}
        </ul>
      </div>
    </Panel>
  )
}

function OverviewSkeleton() {
  return (
    <div className="space-y-6" aria-busy="true">
      <Skeleton className="h-[118px] rounded-lg" />
      <Skeleton className="h-[104px] rounded-lg" />
      <div className="grid gap-6 xl:grid-cols-3">
        <Skeleton className="h-[290px] rounded-lg xl:col-span-2" />
        <Skeleton className="h-[290px] rounded-lg" />
      </div>
    </div>
  )
}
