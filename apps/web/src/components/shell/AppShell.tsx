import { ListIcon, XIcon } from '@phosphor-icons/react'
import { Outlet, useRouterState } from '@tanstack/react-router'
import { clsx } from 'clsx'
import { useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useSession } from '../../auth/session'
import { Sidebar } from './Sidebar'
import { Topbar } from './Topbar'

export function AppShell() {
  const { t } = useTranslation()
  const { environment } = useSession()
  const pathname = useRouterState({ select: (s) => s.location.pathname })
  // The mobile drawer belongs to the page it was opened on, so navigating closes it.
  const [openedOn, setOpenedOn] = useState<string | null>(null)
  const menuOpen = openedOn === pathname
  const setMenuOpen = (open: boolean) => setOpenedOn(open ? pathname : null)

  return (
    <div className="min-h-screen lg:ps-[248px]">
      <a href="#main" className="sr-only z-50 rounded-md bg-surface px-3 py-2 focus:not-sr-only focus:fixed focus:start-3 focus:top-3">
        {t('nav.main')}
      </a>

      {/* Desktop sidebar */}
      <aside className="fixed inset-y-0 start-0 z-30 hidden w-[248px] border-e border-line bg-surface lg:block">
        <Sidebar />
      </aside>

      {/* Mobile drawer */}
      <div className={clsx('fixed inset-0 z-40 lg:hidden', menuOpen ? 'visible' : 'invisible')} aria-hidden={!menuOpen}>
        <div className={clsx('absolute inset-0 bg-ink/40 transition-opacity', menuOpen ? 'opacity-100' : 'opacity-0')} onClick={() => setMenuOpen(false)} />
        <aside
          className={clsx(
            'absolute inset-y-0 start-0 w-[272px] max-w-[85vw] bg-surface shadow-pop transition-transform duration-200',
            menuOpen ? 'translate-x-0' : '-translate-x-full rtl:translate-x-full',
          )}
        >
          <button type="button" onClick={() => setMenuOpen(false)} className="absolute end-3 top-4 rounded-md p-1.5 text-ink-3 hover:bg-ink/5" aria-label={t('nav.closeMenu')}>
            <XIcon className="size-5" />
          </button>
          <Sidebar />
        </aside>
      </div>

      <Topbar
        menuButton={
          <button type="button" onClick={() => setMenuOpen(true)} className="-ms-1.5 rounded-md p-1.5 text-ink-2 hover:bg-ink/5 lg:hidden" aria-label={t('nav.openMenu')}>
            <ListIcon className="size-5" />
          </button>
        }
      />

      {environment === 'test' && (
        <div className="border-b border-gold-200 bg-gold-50 px-4 py-2 text-center text-[0.8125rem] text-gold-700 sm:px-6">{t('env.testBanner')}</div>
      )}

      <main id="main" className="mx-auto w-full max-w-[1320px] px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
        <Outlet />
      </main>
    </div>
  )
}
