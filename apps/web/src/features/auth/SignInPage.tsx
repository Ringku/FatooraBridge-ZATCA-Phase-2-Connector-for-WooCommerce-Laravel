import { useMutation, useQueryClient } from '@tanstack/react-query'
import { Link, useNavigate, useSearch } from '@tanstack/react-router'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { meQueryKey } from '../../auth/session'
import { Button } from '../../components/ui/Button'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { Field, Input } from '../../components/ui/Field'
import { api, ApiError, resetCsrf } from '../../lib/api'
import type { User } from '../../lib/types'
import { AuthLayout } from './AuthLayout'

type LoginResult = User | { mfa_required: true }

export function SignInPage() {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const search = useSearch({ from: '/sign-in' })
  const queryClient = useQueryClient()
  const [step, setStep] = useState<'credentials' | 'mfa'>('credentials')
  const [useRecovery, setUseRecovery] = useState(false)

  const finish = (user: User) => {
    resetCsrf() // the session id was regenerated
    queryClient.setQueryData(meQueryKey, user)
    void navigate({ to: search.redirect ?? '/', replace: true })
  }

  const login = useMutation({
    mutationFn: (body: { email: string; password: string }) => api.post<LoginResult>('/app/auth/login', body),
    onSuccess: (result) => ('mfa_required' in result ? setStep('mfa') : finish(result)),
  })

  const challenge = useMutation({
    mutationFn: (body: { code?: string; recovery_code?: string }) => api.post<User>('/app/auth/mfa/challenge', body),
    onSuccess: finish,
    onError: (error) => {
      if (error instanceof ApiError && error.code === 'MFA_CHALLENGE_EXPIRED') setStep('credentials')
    },
  })

  const onCredentials = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    login.mutate({ email: String(form.get('email') ?? ''), password: String(form.get('password') ?? '') })
  }

  const onMfa = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const value = String(new FormData(event.currentTarget).get('code') ?? '').trim()
    challenge.mutate(useRecovery ? { recovery_code: value } : { code: value.replace(/\s/g, '') })
  }

  if (step === 'mfa') {
    return (
      <AuthLayout title={t('auth.mfaTitle')} lead={t('auth.mfaLead')}>
        <form onSubmit={onMfa} className="space-y-5" noValidate>
          {challenge.isError && <ErrorNotice error={challenge.error} />}
          <Field label={useRecovery ? t('auth.recoveryCode') : t('auth.code')}>
            {({ id, describedBy, invalid }) =>
              useRecovery ? (
                <Input key="recovery" id={id} name="code" autoComplete="one-time-code" ltr required aria-describedby={describedBy} invalid={invalid} autoFocus />
              ) : (
                <Input
                  key="totp"
                  id={id}
                  name="code"
                  inputMode="numeric"
                  autoComplete="one-time-code"
                  pattern="[0-9 ]*"
                  maxLength={7}
                  ltr
                  required
                  autoFocus
                  aria-describedby={describedBy}
                  invalid={invalid}
                  className="num text-center text-lg tracking-[0.4em]"
                />
              )
            }
          </Field>
          <Button type="submit" variant="primary" className="w-full" loading={challenge.isPending}>
            {t('auth.verify')}
          </Button>
          <div className="flex items-center justify-between text-[0.8125rem]">
            <Button variant="quiet" size="sm" onClick={() => setUseRecovery((v) => !v)}>
              {useRecovery ? t('auth.useCode') : t('auth.useRecovery')}
            </Button>
            <Button variant="quiet" size="sm" onClick={() => setStep('credentials')}>
              {t('auth.backToSignIn')}
            </Button>
          </div>
        </form>
      </AuthLayout>
    )
  }

  const fieldErrors = login.error instanceof ApiError ? login.error.fieldErrors : {}

  return (
    <AuthLayout
      title={t('auth.signInTitle')}
      lead={t('auth.signInLead')}
      footer={
        <>
          {t('auth.noAccount')}{' '}
          <Link to="/register" className="font-medium text-brand-700 hover:underline underline-offset-4">
            {t('auth.createAccount')}
          </Link>
        </>
      }
    >
      <form onSubmit={onCredentials} className="space-y-5" noValidate>
        {login.isError && !Object.keys(fieldErrors).length && <ErrorNotice error={login.error} />}
        <Field label={t('auth.email')} error={fieldErrors.email}>
          {({ id, describedBy, invalid }) => <Input id={id} name="email" type="email" autoComplete="username" ltr required autoFocus aria-describedby={describedBy} invalid={invalid} />}
        </Field>
        <Field label={t('auth.password')} error={fieldErrors.password}>
          {({ id, describedBy, invalid }) => <Input id={id} name="password" type="password" autoComplete="current-password" ltr required aria-describedby={describedBy} invalid={invalid} />}
        </Field>
        <Button type="submit" variant="primary" className="w-full" loading={login.isPending}>
          {login.isPending ? t('auth.signingIn') : t('auth.signIn')}
        </Button>
      </form>
    </AuthLayout>
  )
}
