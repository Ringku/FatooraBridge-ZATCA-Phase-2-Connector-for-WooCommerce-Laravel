import { clsx } from 'clsx'
import type { ReactNode } from 'react'

type PanelProps = {
  title?: ReactNode
  lead?: ReactNode
  actions?: ReactNode
  children: ReactNode
  className?: string
  bodyClassName?: string
  /** Content sits flush to the panel edges (tables, lists). */
  flush?: boolean
  as?: 'section' | 'div'
}

export function Panel({ title, lead, actions, children, className, bodyClassName, flush = false, as: Tag = 'section' }: PanelProps) {
  return (
    <Tag className={clsx('rounded-lg border border-line bg-surface shadow-card', className)}>
      {(title || actions) && (
        <header className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2 border-b border-line px-5 py-3.5">
          <div className="min-w-0">
            {title && <h2 className="text-[0.9375rem] font-semibold text-ink">{title}</h2>}
            {lead && <p className="mt-0.5 text-[0.8125rem] text-ink-3">{lead}</p>}
          </div>
          {actions && <div className="flex shrink-0 items-center gap-2">{actions}</div>}
        </header>
      )}
      <div className={clsx(!flush && 'p-5', bodyClassName)}>{children}</div>
    </Tag>
  )
}

export function PageHeader({ title, lead, actions, eyebrow }: { title: ReactNode; lead?: ReactNode; actions?: ReactNode; eyebrow?: ReactNode }) {
  return (
    <div className="mb-6 flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
      <div className="min-w-0 max-w-3xl">
        {eyebrow && <div className="mb-1.5 text-[0.8125rem] text-ink-3">{eyebrow}</div>}
        <h1 className="text-[1.375rem] leading-tight font-semibold tracking-tight text-ink">{title}</h1>
        {lead && <p className="mt-1.5 text-ink-2">{lead}</p>}
      </div>
      {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
    </div>
  )
}

/** Two-column label/value list used on detail pages. */
const dataListColumns = { 1: '', 2: 'sm:grid-cols-2', 4: 'sm:grid-cols-2 lg:grid-cols-4' } as const

export function DataList({ items, className, columns = 2 }: { items: { label: ReactNode; value: ReactNode; wide?: boolean }[]; className?: string; columns?: keyof typeof dataListColumns }) {
  return (
    <dl className={clsx('grid grid-cols-1 gap-x-6 gap-y-4', dataListColumns[columns], className)}>
      {items.map((item, index) => (
        <div key={index} className={clsx('min-w-0', item.wide && 'sm:col-span-2')}>
          <dt className="text-[0.8125rem] text-ink-3">{item.label}</dt>
          <dd className="mt-0.5 break-words text-ink">{item.value}</dd>
        </div>
      ))}
    </dl>
  )
}
