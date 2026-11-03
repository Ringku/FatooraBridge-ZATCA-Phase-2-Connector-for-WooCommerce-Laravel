import { clsx } from 'clsx'
import type { ReactNode } from 'react'
import { CheckCircleIcon, InfoIcon, WarningIcon, XCircleIcon } from '@phosphor-icons/react'

type NoticeTone = 'info' | 'ok' | 'warn' | 'bad'

const noticeStyles: Record<NoticeTone, { box: string; icon: ReactNode }> = {
  info: { box: 'border-info/20 bg-info-soft/60 text-ink', icon: <InfoIcon className="size-[18px] text-info" weight="fill" /> },
  ok: { box: 'border-ok/20 bg-ok-soft/70 text-ink', icon: <CheckCircleIcon className="size-[18px] text-ok" weight="fill" /> },
  warn: { box: 'border-warn/25 bg-warn-soft/70 text-ink', icon: <WarningIcon className="size-[18px] text-warn" weight="fill" /> },
  bad: { box: 'border-bad/20 bg-bad-soft/70 text-ink', icon: <XCircleIcon className="size-[18px] text-bad" weight="fill" /> },
}

/** Inline message with an optional title and action. */
export function Notice({ tone = 'info', title, children, action, className }: { tone?: NoticeTone; title?: ReactNode; children?: ReactNode; action?: ReactNode; className?: string }) {
  const style = noticeStyles[tone]
  return (
    <div role={tone === 'bad' ? 'alert' : 'status'} className={clsx('flex gap-3 rounded-md border px-4 py-3', style.box, className)}>
      <span className="mt-0.5 shrink-0">{style.icon}</span>
      <div className="min-w-0 flex-1 text-[0.8125rem] leading-relaxed">
        {title && <p className="font-semibold text-ink">{title}</p>}
        {children && <div className={clsx(title && 'mt-0.5', 'text-ink-2')}>{children}</div>}
      </div>
      {action && <div className="shrink-0 self-center">{action}</div>}
    </div>
  )
}

export function Skeleton({ className }: { className?: string }) {
  return (
    <span
      aria-hidden
      className={clsx('block rounded-sm bg-[linear-gradient(90deg,var(--color-line)_0%,var(--color-sunken)_50%,var(--color-line)_100%)] bg-[length:200%_100%] [animation:shimmer_1.4s_linear_infinite]', className)}
    />
  )
}

export function EmptyState({ icon, title, children, action, className }: { icon?: ReactNode; title: ReactNode; children?: ReactNode; action?: ReactNode; className?: string }) {
  return (
    <div className={clsx('flex flex-col items-center px-6 py-14 text-center', className)}>
      {icon && <div className="mb-4 grid size-11 place-items-center rounded-full border border-line bg-sunken text-ink-3">{icon}</div>}
      <p className="font-medium text-ink-2">{title}</p>
      {children && <p className="mt-1 max-w-md text-[0.8125rem] text-ink-3">{children}</p>}
      {action && <div className="mt-5">{action}</div>}
    </div>
  )
}
