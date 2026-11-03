import { clsx } from 'clsx'
import { formatAmount, RIYAL } from '../../lib/format'

/**
 * Amount with its currency. Riyal amounts use the Saudi Riyal sign (U+20C1); the group is
 * isolated left-to-right so the sign stays on the left of the number in Arabic text too.
 */
export function Money({ value, currency = 'SAR', className, strong = false }: { value: string | number | null | undefined; currency?: string; className?: string; strong?: boolean }) {
  const isRiyal = currency === 'SAR'
  return (
    <bdi dir="ltr" className={clsx('num inline-flex items-baseline gap-[0.3em] whitespace-nowrap', strong && 'font-semibold', className)}>
      {isRiyal ? (
        <span aria-label="SAR" className="text-[1.05em]">
          {RIYAL}
        </span>
      ) : (
        <span className="text-[0.8em] font-medium text-current/70">{currency}</span>
      )}
      <span>{formatAmount(value)}</span>
    </bdi>
  )
}
