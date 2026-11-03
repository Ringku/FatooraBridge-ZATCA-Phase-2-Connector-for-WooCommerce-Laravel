import { CheckCircleIcon } from '@phosphor-icons/react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link, useParams } from '@tanstack/react-router'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey } from '../../auth/session'
import { Badge } from '../../components/ui/Badge'
import { Button, buttonClass } from '../../components/ui/Button'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { Notice, Skeleton } from '../../components/ui/Feedback'
import { Field, Input } from '../../components/ui/Field'
import { PageHeader, Panel } from '../../components/ui/Panel'
import { api } from '../../lib/api'
import type { OnboardingSession, ZatcaMessage } from '../../lib/types'
import { CheckBadge } from '../documents/status'
import { environmentTone } from './EgsUnitsPage'
import { StepExplainer, Stepper, type OnboardingStep } from './Stepper'

function stepOf(session: OnboardingSession): OnboardingStep {
  if (session.status === 'completed') return 'done'
  return ({ 2: 'otp', 3: 'checks', 4: 'production' } as const)[session.current_step as 2 | 3 | 4] ?? 'done'
}

const stepStateKey = { otp: 'compliance_csid', checks: 'compliance_checks', production: 'production_csid' } as const

export function OnboardingPage() {
  const { t } = useTranslation()
  const { sessionId } = useParams({ from: '/app/egs/onboarding/$sessionId' })
  const key = useOrgKey('onboarding', sessionId)
  const queryClient = useQueryClient()
  const session = useQuery({ queryKey: key, queryFn: ({ signal }) => api.get<OnboardingSession>(`/app/onboarding/${sessionId}`, undefined, signal) })
  const [checks, setChecks] = useState<OnboardingSession['compliance_checks']>()

  const unitsKey = useOrgKey('egs-units')
  const onSession = (next: OnboardingSession) => {
    queryClient.setQueryData(key, next)
    void queryClient.invalidateQueries({ queryKey: unitsKey })
  }

  const csid = useMutation({ mutationFn: (otp: string) => api.post<OnboardingSession>(`/app/onboarding/${sessionId}/compliance-csid`, { otp }), onSuccess: onSession, onSettled: () => void session.refetch() })
  const runChecks = useMutation({
    mutationFn: () => api.post<OnboardingSession>(`/app/onboarding/${sessionId}/compliance-checks`),
    onSuccess: (next) => {
      setChecks(next.compliance_checks)
      onSession(next)
    },
    onSettled: () => void session.refetch(),
  })
  const production = useMutation({ mutationFn: () => api.post<OnboardingSession>(`/app/onboarding/${sessionId}/production-csid`), onSuccess: onSession, onSettled: () => void session.refetch() })

  if (session.isError) return <ErrorNotice error={session.error} onRetry={() => void session.refetch()} />
  if (!session.data) return <Skeleton className="h-96 rounded-lg" />

  const data = session.data
  const step = stepOf(data)
  const stepState = step !== 'done' ? data.steps[stepStateKey[step as keyof typeof stepStateKey]] : undefined
  const failed = stepState?.status === 'failed'

  return (
    <>
      <PageHeader
        title={t('onboarding.title')}
        eyebrow={
          data.egs_unit && (
            <span className="flex items-center gap-2">
              <span className="font-medium text-ink-2">{data.egs_unit.name}</span>
              <Badge tone={environmentTone[data.egs_unit.environment] ?? 'neutral'} dot={false}>
                {t(`env.${data.egs_unit.environment}`)}
              </Badge>
            </span>
          )
        }
      />
      <Stepper current={step} failed={failed} />

      {step === 'done' ? (
        <Panel>
          <div className="flex flex-col items-center py-8 text-center">
            <CheckCircleIcon className="size-12 text-ok" weight="fill" />
            <h2 className="mt-4 text-lg font-semibold text-ink">{t('onboarding.done.title')}</h2>
            <p className="mt-2 max-w-lg text-ink-2">{t('onboarding.done.lead')}</p>
            <div className="mt-6 flex flex-wrap justify-center gap-2">
              <Link to="/egs" className={buttonClass()}>
                {t('onboarding.done.toUnits')}
              </Link>
              <Link to="/" className={buttonClass('primary')}>
                {t('onboarding.done.toOverview')}
              </Link>
            </div>
          </div>
        </Panel>
      ) : (
        <Panel title={t(`onboarding.steps.${step}`)}>
          <div className="space-y-5">
            {step === 'otp' && <StepExplainer what={t('onboarding.otp.what')} why={t('onboarding.otp.why')} />}
            {step === 'checks' && <StepExplainer what={t('onboarding.checks.what')} why={t('onboarding.checks.why')} />}
            {step === 'production' && <StepExplainer what={t('onboarding.production.what')} why={t('onboarding.production.why')} />}

            {failed && (
              <Notice tone="bad" title={t('onboarding.stepFailed')}>
                {typeof stepState?.outcome === 'string' && (
                  <span className="font-mono text-[0.75rem]" dir="ltr">
                    {stepState.outcome}
                  </span>
                )}
              </Notice>
            )}

            {step === 'otp' && <OtpStep environment={data.egs_unit?.environment} onSubmit={(otp) => csid.mutate(otp)} pending={csid.isPending} error={csid.error} />}

            {step === 'checks' && (
              <>
                {runChecks.isError && <ErrorNotice error={runChecks.error} />}
                {checks && <ChecksResult checks={checks} />}
                <div className="flex justify-end">
                  <Button variant="primary" onClick={() => runChecks.mutate()} loading={runChecks.isPending}>
                    {runChecks.isPending ? t('onboarding.checks.running') : t('onboarding.checks.run')}
                  </Button>
                </div>
              </>
            )}

            {step === 'production' && (
              <>
                {production.isError && <ErrorNotice error={production.error} />}
                <div className="flex justify-end">
                  <Button variant="primary" onClick={() => production.mutate()} loading={production.isPending}>
                    {t('onboarding.production.submit')}
                  </Button>
                </div>
              </>
            )}
          </div>
        </Panel>
      )}
    </>
  )
}

function OtpStep({ environment, onSubmit, pending, error }: { environment: string | undefined; onSubmit: (otp: string) => void; pending: boolean; error: unknown }) {
  const { t } = useTranslation()
  const handle = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    onSubmit(String(new FormData(event.currentTarget).get('otp') ?? '').trim())
  }

  return (
    <div className="grid gap-6 lg:grid-cols-2">
      <div className="rounded-md border border-line p-4">
        <p className="text-[0.8125rem] font-semibold text-ink">{t('onboarding.otp.action')}</p>
        <ol className="mt-3 space-y-2.5">
          {(['one', 'two', 'three'] as const).map((key, index) => (
            <li key={key} className="flex gap-3 text-[0.8125rem] text-ink-2">
              <span className="num grid size-5 shrink-0 place-items-center rounded-full bg-brand-50 text-2xs font-semibold text-brand-800">{index + 1}</span>
              <span>{t(`onboarding.otp.howTo.${key}`)}</span>
            </li>
          ))}
        </ol>
        {environment === 'sandbox' && <p className="mt-4 rounded-sm bg-gold-50 px-3 py-2 text-[0.8125rem] text-gold-700">{t('onboarding.otp.sandboxNote')}</p>}
      </div>

      <form onSubmit={handle} className="space-y-4" noValidate>
        {error ? <ErrorNotice error={error} /> : null}
        <Field label={t('onboarding.otp.label')} hint={t('onboarding.otp.privacy')}>
          {({ id, describedBy }) => (
            <Input id={id} name="otp" inputMode="numeric" autoComplete="one-time-code" maxLength={6} pattern="[0-9]{6}" required ltr className="num h-11 text-center text-lg tracking-[0.5em]" aria-describedby={describedBy} />
          )}
        </Field>
        <Button type="submit" variant="primary" className="w-full" loading={pending}>
          {t('onboarding.otp.submit')}
        </Button>
      </form>
    </div>
  )
}

function ChecksResult({ checks }: { checks: NonNullable<OnboardingSession['compliance_checks']> }) {
  const { t } = useTranslation()
  const entries = Object.entries(checks)
  const allPassed = entries.every(([, result]) => result.status.startsWith('passed'))

  return (
    <div className="space-y-3">
      <Notice tone={allPassed ? 'ok' : 'bad'}>{allPassed ? t('onboarding.checks.allPassed') : t('onboarding.checks.someFailed')}</Notice>
      <ul className="divide-y divide-line rounded-md border border-line">
        {entries.map(([key, result]) => {
          const [kind, type] = key.split('-') as [string, string]
          return (
            <li key={key} className="px-4 py-3">
              <div className="flex items-center justify-between gap-3">
                <span className="text-[0.8125rem] text-ink">
                  {t(`docType.${type}`, { defaultValue: type })} · <span className="text-ink-3">{t(`kind.${kind}`, { defaultValue: kind })}</span>
                </span>
                <CheckBadge value={result.status} />
              </div>
              {result.messages.length > 0 && (
                <ul className="mt-2 space-y-1.5">
                  {result.messages.map((message: ZatcaMessage, index: number) => (
                    <li key={index} className="text-[0.8125rem]">
                      <code className="font-mono text-[0.75rem] text-ink-2" dir="ltr">
                        {message.code}
                      </code>{' '}
                      <span className="text-ink-2" dir="ltr" lang="en">
                        {message.message}
                      </span>
                      {message.explanation?.fix && (
                        <p className="mt-0.5 text-ink-3" dir="auto">
                          {t('document.explanationFix')}: {message.explanation.fix}
                        </p>
                      )}
                    </li>
                  ))}
                </ul>
              )}
            </li>
          )
        })}
      </ul>
    </div>
  )
}
