import { ShieldCheckIcon, ShieldWarningIcon } from '@phosphor-icons/react'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { QRCodeSVG } from 'qrcode.react'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { meQueryKey, useSession } from '../../auth/session'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CopyButton } from '../../components/ui/CopyButton'
import { Dialog } from '../../components/ui/Dialog'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { Field, Input } from '../../components/ui/Field'
import { DataList, PageHeader, Panel } from '../../components/ui/Panel'
import { api } from '../../lib/api'

export function SecurityPage() {
  const { t } = useTranslation()
  const { user } = useSession()
  const [dialog, setDialog] = useState<'enable' | 'disable' | null>(null)

  return (
    <>
      <PageHeader title={t('security.title')} lead={t('security.lead')} />
      <div className="grid gap-6 lg:grid-cols-2">
        <Panel title={t('security.mfaTitle')}>
          <div className="flex items-start gap-3.5">
            {user.mfa_enabled ? <ShieldCheckIcon className="size-8 shrink-0 text-ok" weight="duotone" /> : <ShieldWarningIcon className="size-8 shrink-0 text-warn" weight="duotone" />}
            <div className="min-w-0 flex-1">
              <Badge tone={user.mfa_enabled ? 'ok' : 'warn'}>{user.mfa_enabled ? t('security.mfaOn') : t('security.mfaOff')}</Badge>
              <p className="mt-2 text-[0.8125rem] text-ink-2">{user.mfa_enabled ? t('security.mfaOnLead') : t('security.mfaOffLead')}</p>
              <div className="mt-4">
                {user.mfa_enabled ? (
                  <Button onClick={() => setDialog('disable')}>{t('security.disable')}</Button>
                ) : (
                  <Button variant="primary" onClick={() => setDialog('enable')}>
                    {t('security.enable')}
                  </Button>
                )}
              </div>
            </div>
          </div>
        </Panel>

        <Panel title={t('security.profile')}>
          <DataList
            columns={1}
            items={[
              { label: t('auth.fullName'), value: user.name },
              { label: t('auth.email'), value: <span dir="ltr">{user.email}</span> },
            ]}
          />
        </Panel>
      </div>

      {dialog === 'enable' && <EnableDialog onClose={() => setDialog(null)} />}
      {dialog === 'disable' && <DisableDialog onClose={() => setDialog(null)} />}
    </>
  )
}

function useRefreshUser() {
  const queryClient = useQueryClient()
  return () => queryClient.invalidateQueries({ queryKey: meQueryKey })
}

function EnableDialog({ onClose }: { onClose: () => void }) {
  const { t } = useTranslation()
  const refresh = useRefreshUser()
  const begin = useMutation({ mutationFn: (password: string) => api.post<{ secret: string; otpauth_uri: string }>('/app/auth/mfa/totp', { password }) })
  const confirm = useMutation({ mutationFn: (code: string) => api.post<{ recovery_codes: string[] }>('/app/auth/mfa/totp/confirm', { code }) })
  const codes = confirm.data?.recovery_codes

  const close = () => {
    if (codes) void refresh()
    onClose()
  }

  const onPassword = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    begin.mutate(String(new FormData(event.currentTarget).get('password') ?? ''))
  }
  const onCode = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    confirm.mutate(String(new FormData(event.currentTarget).get('code') ?? '').replace(/\s/g, ''))
  }

  if (codes) {
    return (
      <Dialog open onOpenChange={() => undefined} dismissible={false} title={t('security.recoveryTitle')} description={t('security.recoveryLead')} footer={<Button variant="primary" onClick={close}>{t('apiKeys.created.done')}</Button>}>
        <div className="rounded-md border border-line bg-sunken p-4">
          <ul className="grid grid-cols-2 gap-x-6 gap-y-1.5 font-mono text-[0.8125rem] text-ink" dir="ltr">
            {codes.map((code) => (
              <li key={code}>{code}</li>
            ))}
          </ul>
          <div className="mt-3 flex justify-end">
            <CopyButton value={codes.join('\n')} />
          </div>
        </div>
      </Dialog>
    )
  }

  return (
    <Dialog
      open
      onOpenChange={(open) => !open && close()}
      title={t('security.enable')}
      footer={
        begin.data ? (
          <Button variant="primary" type="submit" form="mfa-code" loading={confirm.isPending}>
            {t('security.confirm')}
          </Button>
        ) : (
          <Button variant="primary" type="submit" form="mfa-password" loading={begin.isPending}>
            {t('common.continue')}
          </Button>
        )
      }
    >
      {!begin.data ? (
        <form id="mfa-password" onSubmit={onPassword} className="space-y-4" noValidate>
          {begin.isError && <ErrorNotice error={begin.error} />}
          <Field label={t('auth.password')} hint={t('security.passwordPrompt')}>
            {({ id, describedBy }) => <Input id={id} name="password" type="password" autoComplete="current-password" required autoFocus ltr aria-describedby={describedBy} />}
          </Field>
        </form>
      ) : (
        <form id="mfa-code" onSubmit={onCode} className="space-y-5" noValidate>
          <p className="text-[0.8125rem] text-ink-2">{t('security.scan')}</p>
          <div className="flex flex-col items-center gap-4 sm:flex-row sm:items-start">
            <div className="rounded-md border border-line bg-white p-3">
              <QRCodeSVG value={begin.data.otpauth_uri} size={152} level="M" marginSize={0} />
            </div>
            <div className="min-w-0 flex-1">
              <p className="text-2xs text-ink-3">{t('security.secret')}</p>
              <div className="mt-1 flex items-center gap-1">
                <code className="min-w-0 font-mono text-[0.8125rem] break-all text-ink" dir="ltr">
                  {begin.data.secret.replace(/(.{4})/g, '$1 ').trim()}
                </code>
                <CopyButton value={begin.data.secret} />
              </div>
            </div>
          </div>
          {confirm.isError && <ErrorNotice error={confirm.error} />}
          <Field label={t('auth.code')} hint={t('security.confirmLead')}>
            {({ id, describedBy }) => <Input id={id} name="code" inputMode="numeric" autoComplete="one-time-code" maxLength={7} required ltr className="num tracking-[0.3em]" aria-describedby={describedBy} />}
          </Field>
        </form>
      )}
    </Dialog>
  )
}

function DisableDialog({ onClose }: { onClose: () => void }) {
  const { t } = useTranslation()
  const refresh = useRefreshUser()
  const disable = useMutation({
    mutationFn: (body: { password: string; code: string }) => api.delete<null>('/app/auth/mfa/totp', body),
    onSuccess: () => {
      void refresh()
      onClose()
    },
  })
  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    disable.mutate({ password: String(form.get('password') ?? ''), code: String(form.get('code') ?? '').replace(/\s/g, '') })
  }

  return (
    <Dialog
      open
      size="sm"
      onOpenChange={(open) => !open && onClose()}
      title={t('security.disable')}
      description={t('security.disableLead')}
      footer={
        <>
          <Button onClick={onClose}>{t('common.cancel')}</Button>
          <Button variant="danger" type="submit" form="mfa-disable" loading={disable.isPending}>
            {t('security.disable')}
          </Button>
        </>
      }
    >
      <form id="mfa-disable" onSubmit={onSubmit} className="space-y-4" noValidate>
        {disable.isError && <ErrorNotice error={disable.error} />}
        <Field label={t('auth.password')}>{({ id }) => <Input id={id} name="password" type="password" autoComplete="current-password" required ltr />}</Field>
        <Field label={t('auth.code')}>{({ id }) => <Input id={id} name="code" inputMode="numeric" autoComplete="one-time-code" maxLength={7} required ltr className="num tracking-[0.3em]" />}</Field>
      </form>
    </Dialog>
  )
}
