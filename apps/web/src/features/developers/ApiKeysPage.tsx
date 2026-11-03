import { KeyIcon, PlusIcon, WarningIcon } from '@phosphor-icons/react'
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { clsx } from 'clsx'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey, useSession } from '../../auth/session'
import { Badge } from '../../components/ui/Badge'
import { Button } from '../../components/ui/Button'
import { CopyButton } from '../../components/ui/CopyButton'
import { Dialog } from '../../components/ui/Dialog'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { EmptyState, Skeleton } from '../../components/ui/Feedback'
import { Field, Input } from '../../components/ui/Field'
import { PageHeader, Panel } from '../../components/ui/Panel'
import { useLocale } from '../../i18n'
import { api, ApiError } from '../../lib/api'
import { formatDate, formatDateTime } from '../../lib/format'
import type { ApiKey, Environment } from '../../lib/types'

/** Scopes offered in the form, grouped the way integrators think about them. */
const SCOPE_GROUPS: string[][] = [
  ['invoices:read', 'invoices:write', 'invoices:submit', 'validate'],
  ['credit_notes:read', 'credit_notes:write', 'debit_notes:read', 'debit_notes:write'],
  ['customers:read', 'customers:write', 'products:read', 'products:write'],
  ['zatca:read', 'submissions:read', 'webhooks:read', 'webhooks:write', 'usage:read'],
]
const DEFAULT_SCOPES = ['invoices:read', 'invoices:write', 'invoices:submit', 'validate']

export function ApiKeysPage() {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const { can } = useSession()
  const key = useOrgKey('api-keys')
  const queryClient = useQueryClient()
  const keys = useQuery({ queryKey: key, queryFn: ({ signal }) => api.get<ApiKey[]>('/app/api-keys', undefined, signal), enabled: can('api_keys.view') })
  const [creating, setCreating] = useState(false)
  const [created, setCreated] = useState<ApiKey | null>(null)
  const [revoking, setRevoking] = useState<ApiKey | null>(null)

  const revoke = useMutation({
    mutationFn: (apiKey: ApiKey) => api.delete(`/app/api-keys/${apiKey.id}`),
    onSuccess: () => {
      setRevoking(null)
      void queryClient.invalidateQueries({ queryKey: key })
    },
  })

  const th = 'h-10 px-4 text-start text-2xs font-medium tracking-wide text-ink-3 whitespace-nowrap'
  const manage = can('api_keys.manage')

  return (
    <>
      <PageHeader
        title={t('apiKeys.title')}
        lead={t('apiKeys.lead')}
        actions={
          manage && (
            <Button variant="primary" icon={<PlusIcon className="size-4" weight="bold" />} onClick={() => setCreating(true)}>
              {t('apiKeys.create')}
            </Button>
          )
        }
      />

      <Panel flush>
        {!can('api_keys.view') ? (
          <div className="p-4">
            <ErrorNotice error={new ApiError(403, 'FORBIDDEN', '')} />
          </div>
        ) : keys.isError ? (
          <div className="p-4">
            <ErrorNotice error={keys.error} onRetry={() => void keys.refetch()} />
          </div>
        ) : !keys.data ? (
          <div className="space-y-3 p-4">
            <Skeleton className="h-9" />
            <Skeleton className="h-9" />
          </div>
        ) : keys.data.length === 0 ? (
          <EmptyState
            icon={<KeyIcon className="size-5" />}
            title={t('apiKeys.empty')}
            action={
              manage && (
                <Button variant="primary" size="sm" onClick={() => setCreating(true)}>
                  {t('apiKeys.create')}
                </Button>
              )
            }
          >
            {t('apiKeys.emptyLead')}
          </EmptyState>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[820px] border-collapse text-[0.8125rem]">
              <thead className="border-b border-line bg-sunken">
                <tr>
                  <th className={th}>{t('apiKeys.columns.name')}</th>
                  <th className={th}>{t('apiKeys.columns.key')}</th>
                  <th className={th}>{t('apiKeys.columns.environment')}</th>
                  <th className={th}>{t('apiKeys.columns.scopes')}</th>
                  <th className={th}>{t('apiKeys.columns.lastUsed')}</th>
                  <th className={th}>{t('apiKeys.columns.status')}</th>
                  <th className={th}>
                    <span className="sr-only">{t('common.actions')}</span>
                  </th>
                </tr>
              </thead>
              <tbody className="divide-y divide-line">
                {keys.data.map((apiKey) => {
                  const state = apiKey.revoked_at ? 'revoked' : apiKey.active === false ? 'expired' : 'active'
                  return (
                    <tr key={apiKey.id} className={clsx(state !== 'active' && 'text-ink-3')}>
                      <td className="px-4 py-3">
                        <p className="font-medium text-ink">{apiKey.name}</p>
                        <p className="num text-2xs text-ink-3">{formatDate(apiKey.created_at, locale)}</p>
                      </td>
                      <td className="px-4 py-3">
                        <code className="rounded-sm bg-sunken px-1.5 py-0.5 font-mono text-[0.75rem] text-ink-2" dir="ltr">
                          {apiKey.masked_key}
                        </code>
                      </td>
                      <td className="px-4 py-3">
                        <Badge tone={apiKey.environment === 'test' ? 'gold' : 'brand'} dot={false}>
                          {t(`env.${apiKey.environment}`)}
                        </Badge>
                      </td>
                      <td className="max-w-[260px] px-4 py-3 text-ink-2">
                        <span className="line-clamp-2">{apiKey.scopes.map((scope) => t(`apiKeys.scopes.${scope}`, { defaultValue: scope })).join(locale === 'ar' ? '، ' : ', ')}</span>
                      </td>
                      <td className="num px-4 py-3 whitespace-nowrap text-ink-2">{apiKey.last_used_at ? formatDateTime(apiKey.last_used_at, locale) : t('apiKeys.never')}</td>
                      <td className="px-4 py-3">
                        <Badge tone={state === 'active' ? 'ok' : 'neutral'}>{t(`apiKeys.${state}`)}</Badge>
                      </td>
                      <td className="px-4 py-3 text-end">
                        {manage && state === 'active' && (
                          <Button size="sm" variant="ghost" className="text-bad hover:bg-bad-soft hover:text-bad" onClick={() => setRevoking(apiKey)}>
                            {t('apiKeys.revoke')}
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

      {creating && (
        <CreateKeyDialog
          onClose={() => setCreating(false)}
          onCreated={(apiKey) => {
            setCreating(false)
            setCreated(apiKey)
            void queryClient.invalidateQueries({ queryKey: key })
          }}
        />
      )}

      {created?.key && (
        <Dialog
          open
          onOpenChange={() => undefined}
          dismissible={false}
          title={t('apiKeys.created.title')}
          footer={
            <Button variant="primary" onClick={() => setCreated(null)}>
              {t('apiKeys.created.done')}
            </Button>
          }
        >
          <div className="space-y-4">
            <div className="flex gap-2.5 rounded-md bg-warn-soft px-3.5 py-3 text-[0.8125rem] text-ink-2">
              <WarningIcon className="mt-0.5 size-4 shrink-0 text-warn" weight="fill" />
              {t('apiKeys.created.lead')}
            </div>
            <div className="flex items-center gap-2 rounded-md border border-line-strong bg-sunken px-3 py-2.5">
              <code className="min-w-0 flex-1 font-mono text-[0.8125rem] break-all text-ink select-all" dir="ltr">
                {created.key}
              </code>
              <CopyButton value={created.key} />
            </div>
          </div>
        </Dialog>
      )}

      {revoking && (
        <Dialog
          open
          size="sm"
          onOpenChange={(open) => !open && setRevoking(null)}
          title={t('apiKeys.revoke')}
          description={t('apiKeys.revokeConfirm', { name: revoking.name })}
          footer={
            <>
              <Button onClick={() => setRevoking(null)}>{t('common.cancel')}</Button>
              <Button variant="danger" onClick={() => revoke.mutate(revoking)} loading={revoke.isPending}>
                {t('apiKeys.revoke')}
              </Button>
            </>
          }
        >
          {revoke.isError && <ErrorNotice error={revoke.error} />}
        </Dialog>
      )}
    </>
  )
}

function CreateKeyDialog({ onClose, onCreated }: { onClose: () => void; onCreated: (key: ApiKey) => void }) {
  const { t } = useTranslation()
  const { environment: appEnvironment } = useSession()
  const [environment, setEnvironment] = useState<Environment>(appEnvironment)
  const [scopes, setScopes] = useState<string[]>(DEFAULT_SCOPES)
  const create = useMutation({ mutationFn: (body: object) => api.post<ApiKey>('/app/api-keys', body), onSuccess: onCreated })
  const errors = create.error instanceof ApiError ? create.error.fieldErrors : {}

  const toggle = (scope: string) => setScopes((current) => (current.includes(scope) ? current.filter((s) => s !== scope) : [...current, scope]))
  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    create.mutate({ name: String(new FormData(event.currentTarget).get('name') ?? '').trim(), environment, scopes })
  }

  return (
    <Dialog
      open
      onOpenChange={(open) => !open && onClose()}
      title={t('apiKeys.form.title')}
      footer={
        <>
          <Button onClick={onClose}>{t('common.cancel')}</Button>
          <Button variant="primary" type="submit" form="create-key" loading={create.isPending} disabled={scopes.length === 0}>
            {t('apiKeys.form.submit')}
          </Button>
        </>
      }
    >
      <form id="create-key" onSubmit={onSubmit} className="space-y-5" noValidate>
        {create.isError && !Object.keys(errors).length && <ErrorNotice error={create.error} />}
        <Field label={t('apiKeys.form.name')} hint={t('apiKeys.form.nameHint')} error={errors.name}>
          {({ id, describedBy, invalid }) => <Input id={id} name="name" required maxLength={100} autoFocus aria-describedby={describedBy} invalid={invalid} />}
        </Field>

        <fieldset>
          <legend className="mb-1.5 text-[0.8125rem] font-medium text-ink">{t('apiKeys.form.environment')}</legend>
          <div className="inline-flex rounded-md border border-line-strong bg-sunken p-0.5">
            {(['test', 'live'] as const).map((env) => (
              <label key={env} className={clsx('cursor-pointer rounded-[5px] px-3 py-1.5 text-[0.8125rem] font-medium has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-brand-500', environment === env ? 'bg-surface text-ink shadow-card' : 'text-ink-3')}>
                <input type="radio" name="environment" value={env} checked={environment === env} onChange={() => setEnvironment(env)} className="sr-only" />
                {t(`env.${env}`)}
              </label>
            ))}
          </div>
        </fieldset>

        <fieldset>
          <legend className="mb-1 text-[0.8125rem] font-medium text-ink">{t('apiKeys.form.scopes')}</legend>
          <p className="mb-2.5 text-[0.8125rem] text-ink-3">{t('apiKeys.form.scopesHint')}</p>
          <div className="grid gap-x-6 gap-y-2 sm:grid-cols-2">
            {SCOPE_GROUPS.flat().map((scope) => (
              <label key={scope} className="flex cursor-pointer items-center gap-2.5 text-[0.8125rem] text-ink">
                <input type="checkbox" checked={scopes.includes(scope)} onChange={() => toggle(scope)} className="size-4 rounded-sm border-line-strong accent-brand-700" />
                <span>{t(`apiKeys.scopes.${scope}`)}</span>
              </label>
            ))}
          </div>
          {errors.scopes && <p className="mt-1.5 text-[0.8125rem] text-bad">{errors.scopes[0]}</p>}
        </fieldset>
      </form>
    </Dialog>
  )
}
