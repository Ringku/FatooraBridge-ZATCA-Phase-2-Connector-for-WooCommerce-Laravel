import { clsx } from 'clsx'
import { useTranslation } from 'react-i18next'

/** The arch mark: a bridge span that also reads as a Najdi doorway. */
export function Mark({ className }: { className?: string }) {
  return (
    <svg viewBox="0 0 32 32" className={clsx('shrink-0', className)} aria-hidden="true">
      <rect width="32" height="32" rx="7" fill="var(--color-brand-700)" />
      <path d="M8 25V15.5a8 8 0 0 1 16 0V25h-4.2v-9.5a3.8 3.8 0 0 0-7.6 0V25z" fill="#F3E6CC" />
      <rect x="6" y="25" width="20" height="2" rx="1" fill="#F3E6CC" />
    </svg>
  )
}

export function Wordmark({ inverted = false }: { inverted?: boolean }) {
  const { t } = useTranslation()
  return (
    <span className="flex items-center gap-2.5">
      <Mark className="size-8" />
      <span className="flex flex-col items-start leading-none">
        <span dir="ltr" className={clsx('font-latin text-[0.9375rem] font-semibold tracking-tight', inverted ? 'text-white' : 'text-ink')}>
          Fatoora<span className={inverted ? 'text-gold-200' : 'text-brand-600'}>Bridge</span>
        </span>
        <span className={clsx('mt-1 text-2xs', inverted ? 'text-white/60' : 'text-ink-3')}>{t('app.product')}</span>
      </span>
    </span>
  )
}
