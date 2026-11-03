import { CheckCircleIcon, WarningCircleIcon, WarningOctagonIcon } from '@phosphor-icons/react'
import { clsx } from 'clsx'
import { useTranslation } from 'react-i18next'
import type { HealthLevel, Summary } from '../../lib/types'

const levelStyle: Record<HealthLevel, { rule: string; icon: React.ReactNode; title: string; dot: string }> = {
  green: { rule: 'bg-ok', icon: <CheckCircleIcon className="size-6 text-ok" weight="fill" />, title: 'text-ok', dot: 'bg-ok' },
  amber: { rule: 'bg-warn', icon: <WarningCircleIcon className="size-6 text-warn" weight="fill" />, title: 'text-warn', dot: 'bg-warn' },
  red: { rule: 'bg-bad', icon: <WarningOctagonIcon className="size-6 text-bad" weight="fill" />, title: 'text-bad', dot: 'bg-bad' },
}

/** Technical health of the ZATCA connection with plain-language reasons (prompt §23, §32). */
export function HealthPanel({ health }: { health: Summary['health'] }) {
  const { t } = useTranslation()
  const style = levelStyle[health.level]

  return (
    <section aria-labelledby="health-title" className="relative overflow-hidden rounded-lg border border-line bg-surface shadow-card">
      <span aria-hidden className={clsx('absolute inset-y-0 start-0 w-1', style.rule)} />
      <div className="flex flex-col gap-5 p-5 ps-6 md:flex-row md:items-start">
        <div className="flex min-w-0 flex-1 gap-3.5">
          <span className="mt-0.5 shrink-0">{style.icon}</span>
          <div className="min-w-0">
            <p className="text-2xs font-medium tracking-wide text-ink-3">{t('health.title')}</p>
            <h2 id="health-title" className={clsx('mt-0.5 text-lg font-semibold', style.title)}>
              {t(`health.${health.level}`)}
            </h2>
            <p className="mt-1 text-ink-2">{t(`health.${health.level}Lead`)}</p>
          </div>
        </div>

        {health.reasons.length > 0 && (
          <ul className="min-w-0 flex-1 space-y-2 border-line md:border-s md:ps-5">
            {health.reasons.map((reason) => (
              <li key={reason.code} className="flex gap-2.5 text-[0.8125rem] text-ink-2">
                <span aria-hidden className={clsx('mt-[0.55rem] size-1.5 shrink-0 rounded-full', levelStyle[reason.level].dot)} />
                <span>{t(`health.reasons.${reason.code}`, { count: reason.count ?? 1, defaultValue: reason.code })}</span>
              </li>
            ))}
          </ul>
        )}
      </div>
      <p className="border-t border-line bg-sunken px-6 py-2 text-2xs text-ink-3">{t('health.disclaimer')}</p>
    </section>
  )
}
