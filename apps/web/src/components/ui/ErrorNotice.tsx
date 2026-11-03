import { useTranslation } from 'react-i18next'
import { ApiError } from '../../lib/api'
import { Button } from './Button'
import { Notice } from './Feedback'

/** Translates an API error code when we know it; otherwise shows the server's message. */
export function useErrorMessage(): (error: unknown) => string {
  const { t, i18n } = useTranslation()
  return (error) => {
    if (error instanceof ApiError) {
      if (error.status === 0) return t('errors.network')
      if (i18n.exists(`errors.codes.${error.code}`)) return t(`errors.codes.${error.code}`)
      if (error.status === 403) return t('errors.forbidden')
      if (error.status === 404) return t('errors.notFound')
      if (error.status === 401 || error.status === 419) return t('errors.sessionExpired')
      if (error.status >= 500) return t('errors.generic')
      return error.message
    }
    return t('errors.generic')
  }
}

export function ErrorNotice({ error, onRetry, className }: { error: unknown; onRetry?: () => void; className?: string }) {
  const { t } = useTranslation()
  const message = useErrorMessage()
  const requestId = error instanceof ApiError ? error.requestId : null
  const details = error instanceof ApiError ? error.details.filter((d) => d.message) : []

  return (
    <Notice
      tone="bad"
      className={className}
      title={message(error)}
      action={
        onRetry && (
          <Button size="sm" onClick={onRetry}>
            {t('common.retry')}
          </Button>
        )
      }
    >
      {details.length > 0 && (
        <ul className="mt-1 list-disc space-y-0.5 ps-4">
          {details.map((detail, index) => (
            <li key={index}>
              {detail.message}
              {detail.solution && <span className="text-ink-3"> — {detail.solution}</span>}
            </li>
          ))}
        </ul>
      )}
      {requestId && (
        <p className="mt-1 text-2xs text-ink-3">
          {t('common.requestId')}: <span className="font-mono" dir="ltr">{requestId}</span>
        </p>
      )}
    </Notice>
  )
}
