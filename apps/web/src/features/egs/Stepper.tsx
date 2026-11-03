import { CheckIcon } from '@phosphor-icons/react'
import { clsx } from 'clsx'
import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'

export const ONBOARDING_STEPS = ['profile', 'unit', 'otp', 'checks', 'production', 'done'] as const
export type OnboardingStep = (typeof ONBOARDING_STEPS)[number]

/** Horizontal progress of the onboarding wizard; collapses to "Step n of m" on small screens. */
export function Stepper({ current, failed = false }: { current: OnboardingStep; failed?: boolean }) {
  const { t } = useTranslation()
  const index = ONBOARDING_STEPS.indexOf(current)

  return (
    <nav aria-label={t('onboarding.title')} className="mb-6">
      <p className="mb-2 text-[0.8125rem] text-ink-3 md:hidden">
        {t('onboarding.stepOf', { current: index + 1, total: ONBOARDING_STEPS.length })} — <span className="font-medium text-ink">{t(`onboarding.steps.${current}`)}</span>
      </p>
      <ol className="flex items-center gap-2">
        {ONBOARDING_STEPS.map((step, i) => {
          const done = i < index || (step === 'done' && current === 'done')
          const active = i === index && step !== 'done'
          return (
            <li key={step} className="flex min-w-0 flex-1 items-center gap-2" aria-current={active ? 'step' : undefined}>
              <span
                className={clsx(
                  'grid size-7 shrink-0 place-items-center rounded-full border text-[0.75rem] font-semibold',
                  done && 'border-brand-700 bg-brand-700 text-white',
                  active && !failed && 'border-brand-700 bg-brand-50 text-brand-800',
                  active && failed && 'border-bad bg-bad-soft text-bad',
                  !done && !active && 'border-line-strong bg-surface text-ink-3',
                )}
              >
                {done ? <CheckIcon className="size-3.5" weight="bold" /> : <span className="num">{i + 1}</span>}
              </span>
              <span className={clsx('hidden truncate text-[0.8125rem] md:block', active ? 'font-semibold text-ink' : done ? 'text-ink-2' : 'text-ink-3')}>{t(`onboarding.steps.${step}`)}</span>
              {i < ONBOARDING_STEPS.length - 1 && <span aria-hidden className={clsx('h-px min-w-3 flex-1', i < index ? 'bg-brand-700' : 'bg-line-strong')} />}
            </li>
          )
        })}
      </ol>
    </nav>
  )
}

/** "What happens / why" explanation shown at every wizard step (prompt §8). */
export function StepExplainer({ what, why }: { what: ReactNode; why: ReactNode }) {
  const { t } = useTranslation()
  return (
    <div className="grid gap-px overflow-hidden rounded-md border border-line bg-line sm:grid-cols-2">
      <div className="bg-sunken px-4 py-3">
        <p className="text-2xs font-medium tracking-wide text-ink-3">{t('onboarding.whatLabel')}</p>
        <p className="mt-1 text-[0.8125rem] text-ink">{what}</p>
      </div>
      <div className="bg-sunken px-4 py-3">
        <p className="text-2xs font-medium tracking-wide text-ink-3">{t('onboarding.whyLabel')}</p>
        <p className="mt-1 text-[0.8125rem] text-ink-2">{why}</p>
      </div>
    </div>
  )
}
