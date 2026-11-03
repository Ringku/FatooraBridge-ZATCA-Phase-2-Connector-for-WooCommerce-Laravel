import { CheckIcon, TranslateIcon } from '@phosphor-icons/react'
import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { Wordmark } from '../../components/shell/Wordmark'
import { useLocale } from '../../i18n'

/** Eight-pointed star (khatam) lattice, drawn as fine line work. */
function KhatamPattern() {
  return (
    <svg className="absolute inset-0 size-full" aria-hidden="true">
      <defs>
        <pattern id="khatam" width="56" height="56" patternUnits="userSpaceOnUse">
          <g fill="none" stroke="currentColor" strokeWidth="0.75">
            <rect x="16" y="16" width="24" height="24" />
            <path d="M28 11 45 28 28 45 11 28z" />
            <path d="M28 0v11M28 45v11M0 28h11M45 28h11M16 16 4 4M40 16 52 4M16 40 4 52M40 40l12 12" />
          </g>
        </pattern>
      </defs>
      <rect width="100%" height="100%" fill="url(#khatam)" />
    </svg>
  )
}

export function AuthLayout({ title, lead, children, footer }: { title: string; lead?: string; children: ReactNode; footer?: ReactNode }) {
  const { t } = useTranslation()
  const { locale, setLocale } = useLocale()

  return (
    <div className="grid min-h-screen bg-surface lg:grid-cols-[minmax(0,1fr)_minmax(0,0.9fr)]">
      <div className="flex flex-col px-6 py-6 sm:px-10">
        <div className="flex items-center justify-between">
          <Wordmark />
          <button
            type="button"
            onClick={() => setLocale(locale === 'ar' ? 'en' : 'ar')}
            className="flex h-8 items-center gap-1.5 rounded-md px-2 text-[0.8125rem] text-ink-2 hover:bg-ink/[0.04]"
            lang={locale === 'ar' ? 'en' : 'ar'}
          >
            <TranslateIcon className="size-4" />
            {t('common.language')}
          </button>
        </div>

        <div className="flex flex-1 items-center justify-center py-12">
          <div className="w-full max-w-[400px]">
            <h1 className="text-2xl font-semibold tracking-tight text-ink">{title}</h1>
            {lead && <p className="mt-2 text-ink-2">{lead}</p>}
            <div className="mt-8">{children}</div>
            {footer && <div className="mt-8 border-t border-line pt-6 text-[0.8125rem] text-ink-2">{footer}</div>}
          </div>
        </div>

        <p className="text-2xs text-ink-3">{t('app.disclaimer')}</p>
      </div>

      <aside className="relative hidden overflow-hidden bg-brand-900 text-white lg:block lg:p-12 lg:pt-[18vh]">
        <div className="pointer-events-none absolute inset-0 text-white/[0.07]">
          <KhatamPattern />
        </div>
        <div className="pointer-events-none absolute inset-x-0 bottom-0 h-1/2 bg-gradient-to-t from-brand-950 to-transparent" />

        <div className="relative max-w-md">
          <h2 className="text-[1.75rem] leading-snug font-semibold">{t('auth.asideTitle')}</h2>
          <ul className="mt-8 space-y-4">
            {(['one', 'two', 'three'] as const).map((key) => (
              <li key={key} className="flex gap-3 text-white/80">
                <span className="mt-1 grid size-5 shrink-0 place-items-center rounded-full bg-gold-200/15 text-gold-200">
                  <CheckIcon className="size-3" weight="bold" />
                </span>
                <span>{t(`auth.asidePoints.${key}`)}</span>
              </li>
            ))}
          </ul>
          <p className="mt-10 border-t border-white/10 pt-6 text-[0.8125rem] text-white/55">{t('auth.asideFooter')}</p>
        </div>
      </aside>
    </div>
  )
}
