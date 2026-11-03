import { Link } from '@tanstack/react-router'
import { useTranslation } from 'react-i18next'
import { buttonClass } from '../components/ui/Button'
import { Mark } from '../components/shell/Wordmark'

export function NotFoundPage() {
  const { t } = useTranslation()
  return (
    <div className="grid min-h-[70vh] place-items-center p-6 text-center">
      <div className="max-w-sm">
        <Mark className="mx-auto size-10" />
        <p className="num mt-6 text-sm font-medium text-ink-3">404</p>
        <h1 className="mt-1 text-xl font-semibold text-ink">{t('errors.pageNotFound')}</h1>
        <p className="mt-2 text-ink-2">{t('errors.pageNotFoundLead')}</p>
        <Link to="/" className={buttonClass('primary', 'md', 'mt-6')}>
          {t('errors.toOverview')}
        </Link>
      </div>
    </div>
  )
}
