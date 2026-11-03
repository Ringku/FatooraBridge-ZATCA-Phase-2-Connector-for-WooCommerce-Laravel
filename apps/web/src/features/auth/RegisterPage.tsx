import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link, useNavigate } from '@tanstack/react-router'
import { clsx } from 'clsx'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { meQueryKey } from '../../auth/session'
import { Button } from '../../components/ui/Button'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { Field, Input } from '../../components/ui/Field'
import { useLocale } from '../../i18n'
import { api, ApiError, resetCsrf } from '../../lib/api'
import type { User } from '../../lib/types'
import { AuthLayout } from './AuthLayout'

type AccountType = 'merchant' | 'agency'

export function RegisterPage() {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const navigate = useNavigate()
  const queryClient = useQueryClient()
  const [type, setType] = useState<AccountType>('merchant')
  const [mismatch, setMismatch] = useState(false)

  const register = useMutation({
    mutationFn: (body: Record<string, string>) => api.post<User>('/app/auth/register', body),
    onSuccess: (user) => {
      resetCsrf()
      queryClient.setQueryData(meQueryKey, user)
      void navigate({ to: '/', replace: true })
    },
  })

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const password = String(form.get('password') ?? '')
    if (password !== String(form.get('password_confirmation') ?? '')) {
      setMismatch(true)
      return
    }
    setMismatch(false)
    register.mutate({
      name: String(form.get('name') ?? ''),
      email: String(form.get('email') ?? ''),
      password,
      organization_name: String(form.get('organization_name') ?? ''),
      organization_type: type,
      locale,
    })
  }

  const errors = register.error instanceof ApiError ? register.error.fieldErrors : {}

  return (
    <AuthLayout
      title={t('auth.registerTitle')}
      lead={t('auth.registerLead')}
      footer={
        <>
          {t('auth.haveAccount')}{' '}
          <Link to="/sign-in" className="font-medium text-brand-700 hover:underline underline-offset-4">
            {t('auth.signIn')}
          </Link>
        </>
      }
    >
      <form onSubmit={onSubmit} className="space-y-5" noValidate>
        {register.isError && !Object.keys(errors).length && <ErrorNotice error={register.error} />}

        <fieldset>
          <legend className="mb-1.5 text-[0.8125rem] font-medium text-ink">{t('auth.organizationType')}</legend>
          <div className="grid grid-cols-2 gap-2">
            {(['merchant', 'agency'] as const).map((value) => (
              <label
                key={value}
                className={clsx(
                  'cursor-pointer rounded-md border px-3 py-2.5 transition-colors has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand-500',
                  type === value ? 'border-brand-600 bg-brand-50' : 'border-line-strong hover:border-ink-4',
                )}
              >
                <input type="radio" name="organization_type" value={value} checked={type === value} onChange={() => setType(value)} className="sr-only" />
                <span className="block text-[0.8125rem] font-semibold text-ink">{value === 'merchant' ? t('auth.typeMerchant') : t('auth.typeAgency')}</span>
                <span className="mt-0.5 block text-2xs text-ink-3">{value === 'merchant' ? t('auth.typeMerchantHint') : t('auth.typeAgencyHint')}</span>
              </label>
            ))}
          </div>
        </fieldset>

        <Field label={t('auth.organizationName')} hint={t('auth.organizationNameHint')} error={errors.organization_name}>
          {({ id, describedBy, invalid }) => <Input id={id} name="organization_name" autoComplete="organization" required aria-describedby={describedBy} invalid={invalid} />}
        </Field>
        <Field label={t('auth.fullName')} error={errors.name}>
          {({ id, describedBy, invalid }) => <Input id={id} name="name" autoComplete="name" required aria-describedby={describedBy} invalid={invalid} />}
        </Field>
        <Field label={t('auth.email')} error={errors.email}>
          {({ id, describedBy, invalid }) => <Input id={id} name="email" type="email" autoComplete="email" ltr required aria-describedby={describedBy} invalid={invalid} />}
        </Field>
        <div className="grid gap-5 sm:grid-cols-2">
          <Field label={t('auth.password')} hint={t('auth.passwordHint')} error={errors.password}>
            {({ id, describedBy, invalid }) => <Input id={id} name="password" type="password" autoComplete="new-password" minLength={12} ltr required aria-describedby={describedBy} invalid={invalid} />}
          </Field>
          <Field label={t('auth.passwordConfirm')} error={mismatch ? t('auth.passwordMismatch') : null}>
            {({ id, describedBy, invalid }) => <Input id={id} name="password_confirmation" type="password" autoComplete="new-password" ltr required aria-describedby={describedBy} invalid={invalid} />}
          </Field>
        </div>

        <Button type="submit" variant="primary" className="w-full" loading={register.isPending}>
          {register.isPending ? t('auth.registering') : t('auth.register')}
        </Button>
      </form>
    </AuthLayout>
  )
}
