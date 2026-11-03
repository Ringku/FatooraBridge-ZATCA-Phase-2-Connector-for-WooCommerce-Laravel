import * as Dropdown from '@radix-ui/react-dropdown-menu'
import { CaretDownIcon, CheckIcon, ShieldCheckIcon, SignOutIcon, TranslateIcon } from '@phosphor-icons/react'
import { Link, useNavigate } from '@tanstack/react-router'
import { clsx } from 'clsx'
import { useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { useSession } from '../../auth/session'
import { useLocale } from '../../i18n'
import { formatDate, formatHijri, formatWeekday } from '../../lib/format'
import type { Environment } from '../../lib/types'

const menuContent = 'z-50 min-w-[240px] rounded-lg border border-line bg-surface p-1 shadow-pop'
const menuItem = 'flex cursor-default items-center gap-2.5 rounded-md px-2.5 py-2 text-[0.8125rem] text-ink outline-none data-[highlighted]:bg-ink/[0.05]'

export function Topbar({ menuButton }: { menuButton: ReactNode }) {
  return (
    <header className="sticky top-0 z-20 flex h-14 items-center gap-3 border-b border-line bg-surface/95 px-4 backdrop-blur supports-[backdrop-filter]:bg-surface/85 sm:px-6 lg:px-8">
      {menuButton}
      <OrganizationSwitcher />
      <div className="flex-1" />
      <TodayDate />
      <EnvironmentSwitch />
      <LanguageToggle />
      <UserMenu />
    </header>
  )
}

function OrganizationSwitcher() {
  const { t } = useTranslation()
  const { organization, organizations, selectOrganization } = useSession()
  const initial = organization.legal_name.trim().charAt(0).toUpperCase()

  const trigger = (
    <span className="flex min-w-0 items-center gap-2.5">
      <span className="grid size-7 shrink-0 place-items-center rounded-md bg-gold-100 text-[0.8125rem] font-semibold text-gold-700">{initial}</span>
      <bdi className="truncate text-[0.8125rem] font-semibold text-ink">{organization.legal_name}</bdi>
    </span>
  )

  if (organizations.length < 2) return <div className="min-w-0 max-w-[40vw]">{trigger}</div>

  return (
    <Dropdown.Root>
      <Dropdown.Trigger className="flex min-w-0 max-w-[40vw] items-center gap-1.5 rounded-md py-1 ps-1 pe-2 hover:bg-ink/[0.04]" aria-label={t('nav.switchOrganization')}>
        {trigger}
        <CaretDownIcon className="size-3.5 shrink-0 text-ink-3" weight="bold" />
      </Dropdown.Trigger>
      <Dropdown.Portal>
        <Dropdown.Content align="start" sideOffset={6} className={menuContent}>
          <Dropdown.Label className="px-2.5 pt-1.5 pb-1 text-2xs text-ink-3">{t('nav.organizations')}</Dropdown.Label>
          {organizations.map((org) => (
            <Dropdown.Item key={org.id} className={menuItem} onSelect={() => selectOrganization(org.id)}>
              <bdi className="min-w-0 flex-1 truncate">{org.legal_name}</bdi>
              {org.id === organization.id && <CheckIcon className="size-4 text-brand-700" weight="bold" />}
            </Dropdown.Item>
          ))}
        </Dropdown.Content>
      </Dropdown.Portal>
    </Dropdown.Root>
  )
}

function TodayDate() {
  const { locale } = useLocale()
  const [now] = useState(() => new Date())
  return (
    <div className="hidden items-center gap-2 text-[0.8125rem] text-ink-3 xl:flex">
      <span>
        {formatWeekday(now, locale)}
        {locale === 'ar' ? '، ' : ', '}
        {formatDate(now, locale)}
      </span>
      <span aria-hidden className="h-3.5 w-px bg-line-strong" />
      <span>{formatHijri(now, locale)}</span>
    </div>
  )
}

function EnvironmentSwitch() {
  const { t } = useTranslation()
  const { environment, setEnvironment } = useSession()
  const options: { value: Environment; label: string }[] = [
    { value: 'test', label: t('env.test') },
    { value: 'live', label: t('env.live') },
  ]
  return (
    <div role="radiogroup" aria-label={t('env.label')} className="flex h-8 items-center rounded-md border border-line-strong bg-sunken p-0.5">
      {options.map((option) => {
        const active = environment === option.value
        return (
          <button
            key={option.value}
            type="button"
            role="radio"
            aria-checked={active}
            onClick={() => setEnvironment(option.value)}
            className={clsx(
              'flex h-full items-center gap-1.5 rounded-[5px] px-2 text-[0.75rem] font-medium whitespace-nowrap transition-colors sm:px-2.5',
              active ? (option.value === 'test' ? 'bg-gold-100 text-gold-700 shadow-card' : 'bg-surface text-brand-800 shadow-card') : 'text-ink-3 hover:text-ink',
            )}
          >
            <span aria-hidden className={clsx('size-1.5 rounded-full', option.value === 'test' ? 'bg-gold-600' : 'bg-ok')} />
            {option.label}
          </button>
        )
      })}
    </div>
  )
}

function LanguageToggle() {
  const { t } = useTranslation()
  const { locale, setLocale } = useLocale()
  return (
    <button
      type="button"
      onClick={() => setLocale(locale === 'ar' ? 'en' : 'ar')}
      className="hidden h-8 items-center gap-1.5 rounded-md px-2 text-[0.8125rem] text-ink-2 hover:bg-ink/[0.04] hover:text-ink sm:flex"
      aria-label={t('common.languageSwitch')}
      lang={locale === 'ar' ? 'en' : 'ar'}
    >
      <TranslateIcon className="size-4" />
      {t('common.language')}
    </button>
  )
}

function UserMenu() {
  const { t } = useTranslation()
  const { locale, setLocale } = useLocale()
  const { user, organization, signOut } = useSession()
  const navigate = useNavigate()
  // Arabic letters do not read well as joined initials; one letter is used for Arabic names.
  const parts = user.name.trim().split(/\s+/).filter(Boolean)
  const arabic = /[؀-ۿ]/.test(user.name)
  const initials = (arabic ? parts.slice(0, 1) : parts.slice(0, 2)).map((part) => part.charAt(0).toUpperCase()).join('')

  return (
    <Dropdown.Root>
      <Dropdown.Trigger className="grid size-8 place-items-center rounded-full bg-brand-700 text-[0.75rem] font-semibold text-white hover:bg-brand-800" aria-label={t('nav.account')}>
        {initials || '·'}
      </Dropdown.Trigger>
      <Dropdown.Portal>
        <Dropdown.Content align="end" sideOffset={8} className={menuContent}>
          <div className="px-2.5 pt-2 pb-2.5">
            <p className="truncate text-[0.8125rem] font-semibold text-ink">{user.name}</p>
            <p className="truncate text-2xs text-ink-3" dir="ltr">
              {user.email}
            </p>
            {organization.roles[0] && <p className="mt-1 text-2xs text-ink-3">{organization.roles.map((role) => t(`roles.${role}`, { defaultValue: role })).join(' · ')}</p>}
          </div>
          <Dropdown.Separator className="my-1 h-px bg-line" />
          <Dropdown.Item asChild className={menuItem}>
            <Link to="/settings/security">
              <ShieldCheckIcon className="size-4 text-ink-3" />
              {t('nav.security')}
            </Link>
          </Dropdown.Item>
          <Dropdown.Item className={clsx(menuItem, 'sm:hidden')} onSelect={() => setLocale(locale === 'ar' ? 'en' : 'ar')}>
            <TranslateIcon className="size-4 text-ink-3" />
            {t('common.language')}
          </Dropdown.Item>
          <Dropdown.Separator className="my-1 h-px bg-line" />
          <Dropdown.Item
            className={menuItem}
            onSelect={async () => {
              await signOut()
              void navigate({ to: '/sign-in' })
            }}
          >
            <SignOutIcon className="size-4 text-ink-3 flip-rtl" />
            {t('common.signOut')}
          </Dropdown.Item>
        </Dropdown.Content>
      </Dropdown.Portal>
    </Dropdown.Root>
  )
}
