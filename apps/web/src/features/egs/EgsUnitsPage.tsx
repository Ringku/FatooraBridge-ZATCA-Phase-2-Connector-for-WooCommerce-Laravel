import { CpuIcon, PlusIcon } from '@phosphor-icons/react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { Link } from '@tanstack/react-router'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey, useSession } from '../../auth/session'
import { Badge, type Tone } from '../../components/ui/Badge'
import { Button, buttonClass } from '../../components/ui/Button'
import { Dialog } from '../../components/ui/Dialog'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { EmptyState, Skeleton } from '../../components/ui/Feedback'
import { Field, Input } from '../../components/ui/Field'
import { PageHeader, Panel } from '../../components/ui/Panel'
import { useLocale } from '../../i18n'
import { api } from '../../lib/api'
import { daysUntil, formatCount, formatDate } from '../../lib/format'
import type { EgsEnvironment, EgsUnit } from '../../lib/types'

const statusTone: Record<string, Tone> = { active: 'ok', onboarding: 'brand', credential_error: 'bad' }
export const environmentTone: Record<EgsEnvironment, Tone> = { sandbox: 'gold', simulation: 'info', production: 'brand' }

export function EgsUnitsPage() {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const { can } = useSession()
  const key = useOrgKey('egs-units')
  const units = useQuery({ queryKey: key, queryFn: ({ signal }) => api.get<EgsUnit[]>('/app/egs-units', undefined, signal) })
  const [renewing, setRenewing] = useState<EgsUnit | null>(null)
  const th = 'h-10 px-4 text-start text-2xs font-medium tracking-wide text-ink-3 whitespace-nowrap'

  return (
    <>
      <PageHeader
        title={t('egs.title')}
        lead={t('egs.lead')}
        actions={
          can('egs.onboard') && (
            <Link to="/egs/new" className={buttonClass('primary')}>
              <PlusIcon className="size-4" weight="bold" />
              {t('egs.add')}
            </Link>
          )
        }
      />

      <Panel flush>
        {units.isError ? (
          <div className="p-4">
            <ErrorNotice error={units.error} onRetry={() => void units.refetch()} />
          </div>
        ) : !units.data ? (
          <div className="space-y-3 p-4">
            <Skeleton className="h-9" />
            <Skeleton className="h-9" />
          </div>
        ) : units.data.length === 0 ? (
          <EmptyState
            icon={<CpuIcon className="size-5" />}
            title={t('egs.empty')}
            action={
              can('egs.onboard') && (
                <Link to="/egs/new" className={buttonClass('primary', 'sm')}>
                  {t('egs.add')}
                </Link>
              )
            }
          >
            {t('egs.emptyLead')}
          </EmptyState>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[760px] border-collapse text-[0.8125rem]">
              <thead className="border-b border-line bg-sunken">
                <tr>
                  <th className={th}>{t('egs.columns.name')}</th>
                  <th className={th}>{t('egs.columns.environment')}</th>
                  <th className={th}>{t('egs.columns.type')}</th>
                  <th className={th}>{t('egs.columns.status')}</th>
                  <th className={`${th} text-end`}>{t('egs.columns.icv')}</th>
                  <th className={th}>{t('egs.columns.certificate')}</th>
                  <th className={th}>
                    <span className="sr-only">{t('common.actions')}</span>
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {units.data.map((unit) => {
                  const days = unit.certificate ? daysUntil(unit.certificate.not_after) : null
                  return (
                    <tr key={unit.id}>
                      <td className="px-4 py-3">
                        <p className="font-medium text-ink">{unit.name}</p>
                        {unit.branch_name && <p className="text-2xs text-ink-3">{unit.branch_name}</p>}
                      </td>
                      <td className="px-4 py-3">
                        <Badge tone={environmentTone[unit.environment] ?? 'neutral'} dot={false}>
                          {t(`env.${unit.environment}`)}
                        </Badge>
                      </td>
                      <td className="px-4 py-3 text-ink-2">{unit.invoice_type ? t(`egs.invoiceType.${unit.invoice_type}`, { defaultValue: unit.invoice_type }) : '—'}</td>
                      <td className="px-4 py-3">
                        <Badge tone={statusTone[unit.status] ?? 'neutral'}>{t(`egs.status.${unit.status}`, { defaultValue: unit.status })}</Badge>
                      </td>
                      <td className="num px-4 py-3 text-end text-ink-2">{formatCount(unit.last_icv)}</td>
                      <td className="px-4 py-3">
                        {!unit.certificate ? (
                          <span className="text-ink-3">{t('egs.noCertificate')}</span>
                        ) : days !== null && days <= 0 ? (
                          <Badge tone="bad">{t('egs.expired')}</Badge>
                        ) : (
                          <span className={unit.certificate.expires_soon ? 'font-medium text-warn' : 'text-ink-2'}>
                            <span className="num">{t('egs.expiresOn', { date: formatDate(unit.certificate.not_after, locale) })}</span>
                          </span>
                        )}
                      </td>
                      <td className="px-4 py-3 text-end">
                        {unit.status === 'onboarding' && unit.onboarding_session_id && can('egs.onboard') && (
                          <Link to="/egs/onboarding/$sessionId" params={{ sessionId: unit.onboarding_session_id }} className={buttonClass('secondary', 'sm')}>
                            {t('egs.continueOnboarding')}
                          </Link>
                        )}
                        {unit.status !== 'onboarding' && unit.certificate && can('egs.onboard') && (
                          <Button size="sm" onClick={() => setRenewing(unit)}>
                            {t('egs.renew')}
                          </Button>
                        )}
                      </td>
                    </tr>
                  )
                })}
              </tbody>
            </table>
          </div>
        )}
      </Panel>

      {renewing && <RenewDialog unit={renewing} onClose={() => setRenewing(null)} />}
    </>
  )
}

function RenewDialog({ unit, onClose }: { unit: EgsUnit; onClose: () => void }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const key = useOrgKey('egs-units')
  const renew = useMutation({
    mutationFn: (otp: string) => api.post(`/app/egs-units/${unit.id}/renew`, { otp }),
    onSuccess: () => {
      void queryClient.invalidateQueries({ queryKey: key })
      onClose()
    },
  })
  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    renew.mutate(String(new FormData(event.currentTarget).get('otp') ?? '').trim())
  }

  return (
    <Dialog
      open
      onOpenChange={(open) => !open && onClose()}
      title={`${t('egs.renew')} — ${unit.name}`}
      description={t('onboarding.otp.why')}
      size="sm"
      footer={
        <>
          <Button onClick={onClose}>{t('common.cancel')}</Button>
          <Button variant="primary" type="submit" form="renew-form" loading={renew.isPending}>
            {t('egs.renew')}
          </Button>
        </>
      }
    >
      <form id="renew-form" onSubmit={onSubmit} className="space-y-4">
        {renew.isError && <ErrorNotice error={renew.error} />}
        <Field label={t('onboarding.otp.label')} hint={unit.environment === 'sandbox' ? t('onboarding.otp.sandboxNote') : t('onboarding.otp.privacy')}>
          {({ id, describedBy }) => <Input id={id} name="otp" inputMode="numeric" autoComplete="one-time-code" maxLength={6} required ltr className="num tracking-[0.3em]" aria-describedby={describedBy} />}
        </Field>
      </form>
    </Dialog>
  )
}
