import { clsx } from 'clsx'
import { useTranslation } from 'react-i18next'
import { useLocale } from '../../i18n'
import { formatDateTime } from '../../lib/format'
import type { DocumentStatus, TimelineEvent } from '../../lib/types'
import { statusTone } from './status'

const dotTone = { ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-bad', info: 'bg-info', brand: 'bg-brand-500', neutral: 'bg-ink-4', gold: 'bg-gold-600' } as const

/** Every recorded step of the document, newest first. */
export function Timeline({ events }: { events: TimelineEvent[] }) {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const ordered = [...events].reverse()

  if (ordered.length === 0) return <p className="text-[0.8125rem] text-ink-3">—</p>

  return (
    <ol className="relative space-y-4">
      <span aria-hidden className="absolute inset-y-1.5 start-[5px] w-px bg-line" />
      {ordered.map((event, index) => {
        const to = event.to_status as DocumentStatus | null
        const tone = to ? (statusTone[to] ?? 'neutral') : 'neutral'
        return (
          <li key={`${event.occurred_at}-${index}`} className="relative flex gap-3 ps-0">
            <span aria-hidden className={clsx('relative mt-1.5 size-[11px] shrink-0 rounded-full border-2 border-surface', dotTone[tone])} />
            <div className="min-w-0 text-[0.8125rem]">
              <p className="font-medium text-ink">{t(`document.events.${event.type}`, { defaultValue: event.type.replace(/_/g, ' ') })}</p>
              {to && event.from_status !== to && <p className="text-ink-3">{t(`status.${to}`, { defaultValue: to })}</p>}
              <p className="num mt-0.5 text-2xs text-ink-3">{formatDateTime(event.occurred_at, locale)}</p>
            </div>
          </li>
        )
      })}
    </ol>
  )
}
