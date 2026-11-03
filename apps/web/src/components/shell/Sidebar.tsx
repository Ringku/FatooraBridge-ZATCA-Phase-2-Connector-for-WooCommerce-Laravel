import { BuildingsIcon, CpuIcon, FilesIcon, KeyIcon, ShieldCheckIcon, SquaresFourIcon, type Icon } from '@phosphor-icons/react'
import { Link } from '@tanstack/react-router'
import { useTranslation } from 'react-i18next'
import { Wordmark } from './Wordmark'

type Item = { to: string; label: string; icon: Icon; exact?: boolean }

export function Sidebar() {
  const { t } = useTranslation()

  const groups: { label: string; items: Item[] }[] = [
    {
      label: t('nav.groupOperations'),
      items: [
        { to: '/', label: t('nav.overview'), icon: SquaresFourIcon, exact: true },
        { to: '/documents', label: t('nav.documents'), icon: FilesIcon },
      ],
    },
    {
      label: t('nav.groupZatca'),
      items: [
        { to: '/egs', label: t('nav.egs'), icon: CpuIcon },
        { to: '/business', label: t('nav.business'), icon: BuildingsIcon },
      ],
    },
    {
      label: t('nav.groupAccount'),
      items: [
        { to: '/developers/api-keys', label: t('nav.apiKeys'), icon: KeyIcon },
        { to: '/settings/security', label: t('nav.security'), icon: ShieldCheckIcon },
      ],
    },
  ]

  return (
    <div className="flex h-full flex-col">
      <div className="flex h-14 items-center border-b border-line px-5">
        <Link to="/" className="rounded-md">
          <Wordmark />
        </Link>
      </div>

      <nav aria-label={t('nav.main')} className="flex-1 overflow-y-auto px-3 py-4">
        {groups.map((group) => (
          <div key={group.label} className="mb-5 last:mb-0">
            <p className="mb-1.5 px-2.5 text-2xs font-medium tracking-wide text-ink-3">{group.label}</p>
            <ul className="space-y-0.5">
              {group.items.map((item) => (
                <li key={item.to}>
                  <Link
                    to={item.to}
                    activeOptions={{ exact: item.exact ?? false }}
                    className="group relative flex h-9 items-center gap-2.5 rounded-md px-2.5 text-[0.8125rem] font-medium text-ink-2 transition-colors hover:bg-ink/[0.04] hover:text-ink data-[status=active]:bg-brand-50 data-[status=active]:text-brand-800"
                  >
                    {({ isActive }) => (
                      <>
                        {isActive && <span aria-hidden className="absolute inset-y-2 start-0 w-[3px] rounded-e-full bg-brand-700" />}
                        <item.icon className="size-[18px] shrink-0" weight={isActive ? 'fill' : 'regular'} />
                        <span className="truncate">{item.label}</span>
                      </>
                    )}
                  </Link>
                </li>
              ))}
            </ul>
          </div>
        ))}
      </nav>

      <div className="border-t border-line px-5 py-4">
        <p className="text-2xs leading-relaxed text-ink-3">{t('app.disclaimer')}</p>
      </div>
    </div>
  )
}
