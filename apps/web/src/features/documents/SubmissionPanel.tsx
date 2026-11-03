import type { UseQueryResult } from '@tanstack/react-query'
import { useTranslation } from 'react-i18next'
import { Badge } from '../../components/ui/Badge'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { Skeleton } from '../../components/ui/Feedback'
import { DataList, Panel } from '../../components/ui/Panel'
import { useLocale } from '../../i18n'
import { formatDateTime } from '../../lib/format'
import type { SubmissionReport, ZatcaMessage } from '../../lib/types'
import { CheckBadge } from './status'

/** Reporting/clearance attempts with ZATCA's messages kept verbatim next to our explanation. */
export function SubmissionPanel({ query }: { query: UseQueryResult<SubmissionReport> }) {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const report = query.data

  return (
    <Panel title={t('document.submissionTitle')}>
      {query.isError ? (
        <ErrorNotice error={query.error} />
      ) : !report ? (
        <Skeleton className="h-20" />
      ) : !report.submission ? (
        <p className="text-[0.8125rem] text-ink-3">{t('document.noSubmission')}</p>
      ) : (
        <div className="space-y-5">
          <DataList
            columns={4}
            items={[
              { label: t('document.channel'), value: report.submission.channel === 'clearance' ? t('document.channelClearance') : t('document.channelReporting') },
              { label: t('document.checkZatca'), value: <CheckBadge value={report.zatca_status} /> },
              { label: t('document.attempts'), value: <span className="num">{report.submission.attempts}</span> },
              {
                label: report.submission.next_attempt_at ? t('document.nextAttempt') : t('document.issued'),
                value: <span className="num">{formatDateTime(report.submission.next_attempt_at ?? report.submission.submitted_at, locale)}</span>,
              },
            ]}
          />

          {report.attempts.length > 0 && (
            <ol className="space-y-3">
              {[...report.attempts].reverse().map((attempt) => (
                <li key={attempt.attempt_no} className="rounded-md border border-line">
                  <div className="flex flex-wrap items-center gap-x-4 gap-y-1 border-b border-line bg-sunken px-4 py-2.5 text-[0.8125rem]">
                    <span className="font-medium text-ink">{t('document.attempt', { no: attempt.attempt_no })}</span>
                    <span className="num text-ink-3">{formatDateTime(attempt.started_at, locale)}</span>
                    {attempt.http_status !== null && (
                      <span className="text-ink-3">
                        {t('document.httpStatus')}: <span className="num text-ink-2">{attempt.http_status}</span>
                      </span>
                    )}
                    {attempt.duration_ms !== null && <span className="num text-ink-3" dir="ltr">{`${attempt.duration_ms} ms`}</span>}
                    <span className="ms-auto">
                      <CheckBadge value={attempt.zatca_status ?? attempt.outcome} />
                    </span>
                  </div>
                  <div className="space-y-3 px-4 py-3">
                    {attempt.error && (
                      <p className="font-mono text-[0.75rem] text-bad" dir="ltr">
                        {attempt.error}
                      </p>
                    )}
                    {attempt.messages.length === 0 && !attempt.error && <p className="text-[0.8125rem] text-ink-3">—</p>}
                    {attempt.messages.map((message, index) => (
                      <ZatcaMessageItem key={index} message={message} />
                    ))}
                  </div>
                </li>
              ))}
            </ol>
          )}
        </div>
      )}
    </Panel>
  )
}

function ZatcaMessageItem({ message }: { message: ZatcaMessage }) {
  const { t } = useTranslation()
  const type = (message.type ?? '').toLowerCase()
  const explanation = message.explanation

  return (
    <div className="text-[0.8125rem]">
      <div className="flex flex-wrap items-center gap-2">
        <Badge tone={type.startsWith('error') ? 'bad' : type.startsWith('warn') ? 'warn' : 'info'}>{message.type ?? 'INFO'}</Badge>
        {message.code && (
          <code className="font-mono text-[0.75rem] text-ink-2" dir="ltr">
            {message.code}
          </code>
        )}
      </div>
      {message.message && (
        <p className="mt-1.5 text-ink" dir="ltr" lang="en">
          {message.message}
        </p>
      )}
      {explanation && (
        <div className="mt-2.5 rounded-md border border-line bg-sunken px-3.5 py-3">
          <p className="font-semibold text-ink" dir="auto">
            {explanation.title}
          </p>
          {explanation.cause && (
            <p className="mt-1.5 text-ink-2" dir="auto">
              <span className="font-medium text-ink">{t('document.explanationWhy')}: </span>
              {explanation.cause}
            </p>
          )}
          {explanation.fix && (
            <p className="mt-1 text-ink-2" dir="auto">
              <span className="font-medium text-ink">{t('document.explanationFix')}: </span>
              {explanation.fix}
            </p>
          )}
          {!explanation.verified && <p className="mt-2 text-2xs text-ink-3">{t('document.interpretation')}</p>}
        </div>
      )}
    </div>
  )
}
