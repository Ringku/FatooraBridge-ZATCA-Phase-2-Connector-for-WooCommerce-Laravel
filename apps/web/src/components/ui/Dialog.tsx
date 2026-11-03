import * as RadixDialog from '@radix-ui/react-dialog'
import { XIcon } from '@phosphor-icons/react'
import { clsx } from 'clsx'
import type { ReactNode } from 'react'
import { useTranslation } from 'react-i18next'

type DialogProps = {
  open: boolean
  onOpenChange: (open: boolean) => void
  title: ReactNode
  description?: ReactNode
  children?: ReactNode
  footer?: ReactNode
  size?: 'sm' | 'md'
  /** Blocks closing by Escape / outside click while something must be acknowledged. */
  dismissible?: boolean
}

export function Dialog({ open, onOpenChange, title, description, children, footer, size = 'md', dismissible = true }: DialogProps) {
  const { t } = useTranslation()
  const block = (event: Event) => {
    if (!dismissible) event.preventDefault()
  }

  return (
    <RadixDialog.Root open={open} onOpenChange={onOpenChange}>
      <RadixDialog.Portal>
        <RadixDialog.Overlay className="fixed inset-0 z-40 bg-ink/40" />
        <RadixDialog.Content
          onEscapeKeyDown={block}
          onPointerDownOutside={block}
          className={clsx(
            'fixed start-1/2 top-[12vh] z-50 max-h-[80vh] w-[calc(100vw-2rem)] -translate-x-1/2 overflow-y-auto rounded-lg border border-line bg-surface shadow-pop rtl:translate-x-1/2',
            size === 'sm' ? 'max-w-md' : 'max-w-xl',
          )}
        >
          <div className="flex items-start justify-between gap-4 border-b border-line px-5 py-4">
            <div>
              <RadixDialog.Title className="text-base font-semibold text-ink">{title}</RadixDialog.Title>
              {description && <RadixDialog.Description className="mt-1 text-[0.8125rem] text-ink-2">{description}</RadixDialog.Description>}
            </div>
            {dismissible && (
              <RadixDialog.Close className="-m-1 rounded-md p-1 text-ink-3 hover:bg-ink/5 hover:text-ink" aria-label={t('common.close')}>
                <XIcon className="size-4" />
              </RadixDialog.Close>
            )}
          </div>
          {children && <div className="px-5 py-4">{children}</div>}
          {footer && <div className="flex flex-wrap justify-end gap-2 border-t border-line bg-sunken px-5 py-3">{footer}</div>}
        </RadixDialog.Content>
      </RadixDialog.Portal>
    </RadixDialog.Root>
  )
}
