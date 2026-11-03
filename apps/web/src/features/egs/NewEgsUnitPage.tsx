import { CaretDownIcon } from '@phosphor-icons/react'
import { useMutation, useQuery } from '@tanstack/react-query'
import { Link, useNavigate } from '@tanstack/react-router'
import { clsx } from 'clsx'
import { useState, type FormEvent, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey, useSession } from '../../auth/session'
import { Button, buttonClass } from '../../components/ui/Button'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { Notice, Skeleton } from '../../components/ui/Feedback'
import { Field, Input } from '../../components/ui/Field'
import { PageHeader, Panel } from '../../components/ui/Panel'
import { api, ApiError } from '../../lib/api'
import type { EgsEnvironment, OnboardingSession, OrganizationProfile } from '../../lib/types'
import { StepExplainer, Stepper } from './Stepper'

export function NewEgsUnitPage() {
  const { t } = useTranslation()
  const profile = useQuery({ queryKey: useOrgKey('organization'), queryFn: ({ signal }) => api.get<OrganizationProfile>('/app/organization', undefined, signal) })
  const complete = profile.data?.complete ?? false

  return (
    <>
      <PageHeader title={t('onboarding.title')} lead={t('onboarding.lead')} />
      <Stepper current={complete ? 'unit' : 'profile'} />
      {profile.isError ? (
        <ErrorNotice error={profile.error} onRetry={() => void profile.refetch()} />
      ) : !profile.data ? (
        <Skeleton className="h-64 rounded-lg" />
      ) : !complete ? (
        <ProfileStep profile={profile.data} />
      ) : (
        <UnitStep />
      )}
    </>
  )
}

function ProfileStep({ profile }: { profile: OrganizationProfile }) {
  const { t } = useTranslation()
  return (
    <Panel title={t('onboarding.steps.profile')}>
      <div className="space-y-5">
        <StepExplainer what={t('onboarding.profile.what')} why={t('onboarding.profile.why')} />
        <Notice tone="warn" title={t('onboarding.profile.incomplete')}>
          <ul className="mt-1 list-disc ps-4">
            {profile.missing_fields.map((field) => (
              <li key={field}>{t(`business.missing.${field}`, { defaultValue: field })}</li>
            ))}
          </ul>
        </Notice>
        <Link to="/business" className={buttonClass('primary')}>
          {t('onboarding.profile.edit')}
        </Link>
      </div>
    </Panel>
  )
}

function ChoiceCard({ name, value, checked, onChange, title, hint }: { name: string; value: string; checked: boolean; onChange: () => void; title: ReactNode; hint?: ReactNode }) {
  return (
    <label
      className={clsx(
        'cursor-pointer rounded-md border px-3.5 py-3 transition-colors has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand-500',
        checked ? 'border-brand-600 bg-brand-50' : 'border-line-strong bg-surface hover:border-ink-4',
      )}
    >
      <input type="radio" name={name} value={value} checked={checked} onChange={onChange} className="sr-only" />
      <span className="flex items-center gap-2">
        <span aria-hidden className={clsx('grid size-4 place-items-center rounded-full border', checked ? 'border-brand-700' : 'border-line-strong')}>
          {checked && <span className="size-2 rounded-full bg-brand-700" />}
        </span>
        <span className="text-[0.8125rem] font-semibold text-ink">{title}</span>
      </span>
      {hint && <span className="mt-1 block ps-6 text-2xs text-ink-3">{hint}</span>}
    </label>
  )
}

function UnitStep() {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const { environment: appEnvironment } = useSession()
  const [environment, setEnvironment] = useState<EgsEnvironment>(appEnvironment === 'live' ? 'production' : 'sandbox')
  const [invoiceType, setInvoiceType] = useState<'1100' | '1000' | '0100'>('1100')

  const start = useMutation({
    mutationFn: (body: Record<string, string | null>) => api.post<OnboardingSession>('/app/egs-units', body),
    onSuccess: (session) => void navigate({ to: '/egs/onboarding/$sessionId', params: { sessionId: session.id } }),
  })
  const errors = start.error instanceof ApiError ? start.error.fieldErrors : {}

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const value = (key: string) => {
      const v = String(form.get(key) ?? '').trim()
      return v === '' ? null : v
    }
    start.mutate({
      name: value('name'),
      environment,
      invoice_type: invoiceType,
      location: value('location'),
      industry: value('industry'),
      branch_name: value('branch_name'),
      common_name: value('common_name'),
      organization_unit: value('organization_unit'),
    })
  }

  return (
    <Panel title={t('onboarding.steps.unit')}>
      <form onSubmit={onSubmit} className="space-y-6" noValidate>
        <StepExplainer what={t('onboarding.unit.what')} why={t('onboarding.unit.why')} />
        {start.isError && !Object.keys(errors).length && <ErrorNotice error={start.error} />}

        <fieldset>
          <legend className="mb-1.5 text-[0.8125rem] font-medium text-ink">{t('onboarding.unit.environment')}</legend>
          <div className="grid gap-2 sm:grid-cols-3">
            {(['sandbox', 'simulation', 'production'] as const).map((env) => (
              <ChoiceCard key={env} name="environment" value={env} checked={environment === env} onChange={() => setEnvironment(env)} title={t(`env.${env}`)} />
            ))}
          </div>
          <p className="mt-1.5 text-[0.8125rem] text-ink-3">{t('onboarding.unit.environmentHint')}</p>
        </fieldset>

        <fieldset>
          <legend className="mb-1.5 text-[0.8125rem] font-medium text-ink">{t('onboarding.unit.invoiceType')}</legend>
          <div className="grid gap-2 sm:grid-cols-3">
            {(['1100', '1000', '0100'] as const).map((type) => (
              <ChoiceCard key={type} name="invoice_type" value={type} checked={invoiceType === type} onChange={() => setInvoiceType(type)} title={t(`egs.invoiceType.${type}`)} />
            ))}
          </div>
        </fieldset>

        <div className="grid gap-5 md:grid-cols-2">
          <Field label={t('onboarding.unit.name')} hint={t('onboarding.unit.nameHint')} error={errors.name}>
            {({ id, describedBy, invalid }) => <Input id={id} name="name" required maxLength={100} aria-describedby={describedBy} invalid={invalid} />}
          </Field>
          <Field label={t('onboarding.unit.branch')} optional optionalLabel={t('common.optional')} error={errors.branch_name}>
            {({ id, describedBy, invalid }) => <Input id={id} name="branch_name" maxLength={100} aria-describedby={describedBy} invalid={invalid} />}
          </Field>
          <Field label={t('onboarding.unit.location')} hint={t('onboarding.unit.locationHint')} error={errors.location}>
            {({ id, describedBy, invalid }) => <Input id={id} name="location" required maxLength={255} aria-describedby={describedBy} invalid={invalid} />}
          </Field>
          <Field label={t('onboarding.unit.industry')} hint={t('onboarding.unit.industryHint')} error={errors.industry}>
            {({ id, describedBy, invalid }) => <Input id={id} name="industry" required maxLength={100} aria-describedby={describedBy} invalid={invalid} />}
          </Field>
        </div>

        <details className="group rounded-md border border-line">
          <summary className="flex cursor-pointer list-none items-center justify-between px-4 py-3 text-[0.8125rem] font-medium text-ink-2 hover:text-ink">
            {t('onboarding.unit.advanced')}
            <CaretDownIcon className="size-3.5 transition-transform group-open:rotate-180" weight="bold" />
          </summary>
          <div className="grid gap-5 border-t border-line px-4 py-4 md:grid-cols-2">
            <Field label={t('onboarding.unit.commonName')} optional optionalLabel={t('common.optional')} error={errors.common_name}>
              {({ id, describedBy, invalid }) => <Input id={id} name="common_name" maxLength={64} ltr aria-describedby={describedBy} invalid={invalid} />}
            </Field>
            <Field label={t('onboarding.unit.orgUnit')} hint={t('onboarding.unit.orgUnitHint')} optional optionalLabel={t('common.optional')} error={errors.organization_unit}>
              {({ id, describedBy, invalid }) => <Input id={id} name="organization_unit" maxLength={100} aria-describedby={describedBy} invalid={invalid} />}
            </Field>
          </div>
        </details>

        <div className="flex justify-end gap-2 border-t border-line pt-5">
          <Link to="/egs" className={buttonClass()}>
            {t('common.cancel')}
          </Link>
          <Button type="submit" variant="primary" loading={start.isPending}>
            {t('onboarding.unit.submit')}
          </Button>
        </div>
      </form>
    </Panel>
  )
}
