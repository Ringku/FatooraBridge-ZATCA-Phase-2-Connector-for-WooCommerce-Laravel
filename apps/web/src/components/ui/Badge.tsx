import { clsx } from 'clsx'
import type { ReactNode } from 'react'

export type Tone = 'ok' | 'warn' | 'bad' | 'info' | 'brand' | 'neutral' | 'gold'

const tones: Record<Tone, { box: string; dot: string }> = {
  ok: { box: 'bg-ok-soft text-ok', dot: 'bg-ok' },
  warn: { box: 'bg-warn-soft text-warn', dot: 'bg-warn' },
  bad: { box: 'bg-bad-soft text-bad', dot: 'bg-bad' },
  info: { box: 'bg-info-soft text-info', dot: 'bg-info' },
  brand: { box: 'bg-brand-50 text-brand-700', dot: 'bg-brand-500' },
  neutral: { box: 'bg-ink/[0.05] text-ink-2', dot: 'bg-ink-4' },
  gold: { box: 'bg-gold-50 text-gold-700 ring-1 ring-inset ring-gold-200', dot: 'bg-gold-600' },
}

export function Badge({ tone = 'neutral', children, dot = true, className }: { tone?: Tone; children: ReactNode; dot?: boolean; className?: string }) {
  const style = tones[tone]
  return (
    <span className={clsx('inline-flex h-6 items-center gap-1.5 rounded-sm px-2 text-[0.75rem] leading-none font-medium whitespace-nowrap', style.box, className)}>
      {dot && <span aria-hidden className={clsx('size-1.5 rounded-full', style.dot)} />}
      {children}
    </span>
  )
}
