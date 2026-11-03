import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { useState, type FormEvent } from 'react'
import { useTranslation } from 'react-i18next'
import { useOrgKey, useSession } from '../../auth/session'
import { Button } from '../../components/ui/Button'
import { ErrorNotice } from '../../components/ui/ErrorNotice'
import { Notice, Skeleton } from '../../components/ui/Feedback'
import { Field, Input, Select } from '../../components/ui/Field'
import { PageHeader, Panel } from '../../components/ui/Panel'
import { useLocale } from '../../i18n'
import { api, ApiError } from '../../lib/api'
import type { OrganizationProfile } from '../../lib/types'

/** The 13 administrative regions; the English name is what is stored and sent. */
const REGIONS: { value: string; ar: string }[] = [
  { value: 'Riyadh', ar: 'الرياض' },
  { value: 'Makkah', ar: 'مكة المكرمة' },
  { value: 'Madinah', ar: 'المدينة المنورة' },
  { value: 'Eastern Province', ar: 'المنطقة الشرقية' },
  { value: 'Qassim', ar: 'القصيم' },
  { value: 'Asir', ar: 'عسير' },
  { value: 'Tabuk', ar: 'تبوك' },
  { value: 'Hail', ar: 'حائل' },
  { value: 'Northern Borders', ar: 'الحدود الشمالية' },
  { value: 'Jazan', ar: 'جازان' },
  { value: 'Najran', ar: 'نجران' },
  { value: 'Al Bahah', ar: 'الباحة' },
  { value: 'Al Jawf', ar: 'الجوف' },
]

type FieldName = keyof Pick<OrganizationProfile, 'legal_name' | 'legal_name_ar' | 'vat_number' | 'commercial_registration' | 'street' | 'building_number' | 'additional_number' | 'district' | 'city' | 'postal_code' | 'country_subentity'>

export function BusinessProfilePage() {
  const { t } = useTranslation()
  const key = useOrgKey('organization')
  const profile = useQuery({ queryKey: key, queryFn: ({ signal }) => api.get<OrganizationProfile>('/app/organization', undefined, signal) })

  return (
    <>
      <PageHeader title={t('business.title')} lead={t('business.lead')} />
      {profile.isError ? (
        <ErrorNotice error={profile.error} onRetry={() => void profile.refetch()} />
      ) : !profile.data ? (
        <Skeleton className="h-[480px] rounded-lg" />
      ) : (
        <ProfileForm key={profile.data.id} profile={profile.data} />
      )}
    </>
  )
}

function ProfileForm({ profile }: { profile: OrganizationProfile }) {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const { can } = useSession()
  const queryClient = useQueryClient()
  const key = useOrgKey('organization')
  const editable = can('organization.manage')
  const [saved, setSaved] = useState(false)

  const save = useMutation({
    mutationFn: (body: Record<string, string | null>) => api.put<OrganizationProfile>('/app/organization', body),
    onSuccess: (next) => {
      queryClient.setQueryData(key, next)
      setSaved(true)
    },
  })
  const errors = save.error instanceof ApiError ? save.error.fieldErrors : {}

  const onSubmit = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSaved(false)
    const form = new FormData(event.currentTarget)
    const body: Record<string, string | null> = { country_code: 'SA' }
    for (const [name, value] of form.entries()) {
      const v = String(value).trim()
      body[name] = v === '' ? null : v
    }
    save.mutate(body)
  }

  const input = (name: FieldName, opts: { ltr?: boolean; numeric?: boolean; maxLength?: number; autoComplete?: string } = {}) =>
    function Control({ id, describedBy, invalid }: { id: string; describedBy: string | undefined; invalid: boolean }) {
      return (
        <Input
          id={id}
          name={name}
          defaultValue={profile[name] ?? ''}
          readOnly={!editable}
          ltr={opts.ltr}
          inputMode={opts.numeric ? 'numeric' : undefined}
          maxLength={opts.maxLength}
          autoComplete={opts.autoComplete}
          className={opts.numeric ? 'num' : undefined}
          aria-describedby={describedBy}
          invalid={invalid}
        />
      )
    }

  return (
    <form onSubmit={onSubmit} noValidate className="space-y-6">
      {!editable ? (
        <Notice tone="info">{t('business.readOnly')}</Notice>
      ) : profile.complete ? (
        <Notice tone="ok">{t('business.complete')}</Notice>
      ) : (
        <Notice tone="warn" title={t('business.incomplete')}>
          {profile.missing_fields.map((field) => t(`business.missing.${field}`, { defaultValue: field })).join(locale === 'ar' ? '، ' : ', ')}
        </Notice>
      )}
      {save.isError && !Object.keys(errors).length && <ErrorNotice error={save.error} />}

      <Panel title={t('business.identity')}>
        <div className="grid gap-5 md:grid-cols-2">
          <Field label={t('business.legalNameAr')} error={errors.legal_name_ar}>
            {input('legal_name_ar', { maxLength: 255 })}
          </Field>
          <Field label={t('business.legalName')} error={errors.legal_name}>
            {input('legal_name', { ltr: true, maxLength: 255, autoComplete: 'organization' })}
          </Field>
          <Field label={t('business.vatNumber')} hint={t('business.vatHint')} error={errors.vat_number}>
            {input('vat_number', { ltr: true, numeric: true, maxLength: 15 })}
          </Field>
          <Field label={t('business.cr')} error={errors.commercial_registration}>
            {input('commercial_registration', { ltr: true, maxLength: 64 })}
          </Field>
        </div>
      </Panel>

      <Panel title={t('business.address')} lead={t('business.addressLead')}>
        <div className="grid gap-5 md:grid-cols-6">
          <Field className="md:col-span-2" label={t('business.building')} hint={t('business.buildingHint')} error={errors.building_number}>
            {input('building_number', { ltr: true, numeric: true, maxLength: 4 })}
          </Field>
          <Field className="md:col-span-4" label={t('business.street')} error={errors.street}>
            {input('street', { maxLength: 255, autoComplete: 'address-line1' })}
          </Field>
          <Field className="md:col-span-3" label={t('business.district')} error={errors.district}>
            {input('district', { maxLength: 255 })}
          </Field>
          <Field className="md:col-span-3" label={t('business.city')} error={errors.city}>
            {input('city', { maxLength: 255, autoComplete: 'address-level2' })}
          </Field>
          <Field className="md:col-span-2" label={t('business.postal')} hint={t('business.postalHint')} error={errors.postal_code}>
            {input('postal_code', { ltr: true, numeric: true, maxLength: 5, autoComplete: 'postal-code' })}
          </Field>
          <Field className="md:col-span-2" label={t('business.additional')} optional optionalLabel={t('common.optional')} error={errors.additional_number}>
            {input('additional_number', { ltr: true, numeric: true, maxLength: 4 })}
          </Field>
          <Field className="md:col-span-2" label={t('business.region')} optional optionalLabel={t('common.optional')} error={errors.country_subentity}>
            {({ id, describedBy }) => (
              <Select id={id} name="country_subentity" defaultValue={profile.country_subentity ?? ''} disabled={!editable} aria-describedby={describedBy}>
                <option value="">—</option>
                {REGIONS.map((region) => (
                  <option key={region.value} value={region.value}>
                    {locale === 'ar' ? region.ar : region.value}
                  </option>
                ))}
                {profile.country_subentity && !REGIONS.some((r) => r.value === profile.country_subentity) && <option value={profile.country_subentity}>{profile.country_subentity}</option>}
              </Select>
            )}
          </Field>
          <div className="md:col-span-6">
            <p className="text-[0.8125rem] text-ink-3">
              {t('business.country')}: <span className="font-medium text-ink">{t('business.saudiArabia')}</span>
            </p>
          </div>
        </div>
      </Panel>

      {editable && (
        <div className="flex items-center justify-end gap-3">
          {saved && !save.isPending && <span className="text-[0.8125rem] text-ok">{t('common.saved')}</span>}
          <Button type="submit" variant="primary" loading={save.isPending}>
            {save.isPending ? t('common.saving') : t('common.save')}
          </Button>
        </div>
      )}
    </form>
  )
}
