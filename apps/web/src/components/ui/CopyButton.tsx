import { CheckIcon, CopyIcon } from '@phosphor-icons/react'
import { clsx } from 'clsx'
import { useEffect, useState } from 'react'
import { useTranslation } from 'react-i18next'

export function CopyButton({ value, className, label }: { value: string; className?: string; label?: string }) {
  const { t } = useTranslation()
  const [copied, setCopied] = useState(false)

  useEffect(() => {
    if (!copied) return
    const timer = window.setTimeout(() => setCopied(false), 1600)
    return () => window.clearTimeout(timer)
  }, [copied])

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(value)
      setCopied(true)
    } catch {
      // Clipboard blocked: the value stays selectable on screen.
    }
  }

  return (
    <button
      type="button"
      onClick={() => void copy()}
      className={clsx('inline-flex items-center gap-1 rounded-sm p-1 text-ink-3 hover:bg-ink/5 hover:text-ink', className)}
      aria-label={label ?? t('common.copy')}
      title={copied ? t('common.copied') : (label ?? t('common.copy'))}
    >
      {copied ? <CheckIcon className="size-3.5 text-ok" weight="bold" /> : <CopyIcon className="size-3.5" />}
    </button>
  )
}
