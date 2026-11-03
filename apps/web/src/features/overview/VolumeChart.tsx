import { useMemo, useState } from 'react'
import { useTranslation } from 'react-i18next'
import { useLocale } from '../../i18n'
import { formatCount, formatDate } from '../../lib/format'

type Day = { date: string; count: number }

const HEIGHT = 168
const PADDING_TOP = 12
const AXIS = 22

/** Rounds the axis maximum up to a readable step (1, 2, 5 × 10^n). */
function niceMax(value: number): number {
  if (value <= 4) return 4
  const power = 10 ** Math.floor(Math.log10(value))
  const step = [1, 2, 5, 10].find((s) => s * power >= value / 4) ?? 10
  return Math.ceil(value / (step * power)) * step * power
}

/**
 * 30-day issuing volume. Time runs in the reading direction (right-to-left in Arabic).
 * A visually hidden table carries the same numbers for screen readers.
 */
export function VolumeChart({ days }: { days: Day[] }) {
  const { t } = useTranslation()
  const { locale, dir } = useLocale()
  const [hover, setHover] = useState<number | null>(null)

  const max = useMemo(() => niceMax(Math.max(0, ...days.map((d) => d.count))), [days])
  const total = days.reduce((sum, d) => sum + d.count, 0)
  const width = 640
  const slot = width / Math.max(days.length, 1)
  const barWidth = Math.max(4, Math.min(14, slot * 0.56))
  const plotHeight = HEIGHT - PADDING_TOP - AXIS
  const xFor = (index: number) => {
    const position = dir === 'rtl' ? days.length - 1 - index : index
    return position * slot + slot / 2
  }
  const yFor = (count: number) => PADDING_TOP + plotHeight - (count / max) * plotHeight
  const gridValues = [0, max / 2, max]
  const hovered = hover !== null ? days[hover] : undefined

  return (
    <div>
      <div className="mb-3 flex items-baseline justify-between gap-4">
        <p className="text-[0.8125rem] text-ink-3">
          {t('overview.volumeTotal')}: <span className="num font-semibold text-ink">{formatCount(total)}</span>
        </p>
        <p className="num min-h-5 text-[0.8125rem] text-ink-2" aria-live="polite">
          {hovered && (
            <>
              {formatDate(hovered.date, locale)} — <span className="font-semibold text-ink">{formatCount(hovered.count)}</span>
            </>
          )}
        </p>
      </div>

      <svg viewBox={`0 0 ${width} ${HEIGHT}`} className="block h-auto w-full" role="img" aria-label={t('overview.volume')} onMouseLeave={() => setHover(null)}>
        {gridValues.map((value) => (
          <g key={value}>
            <line x1={0} x2={width} y1={yFor(value)} y2={yFor(value)} stroke="var(--color-line)" strokeDasharray={value === 0 ? undefined : '3 4'} />
            <text x={dir === 'rtl' ? width : 0} y={yFor(value) - 4} textAnchor={dir === 'rtl' ? 'end' : 'start'} fill="var(--color-ink-3)" fontSize={10} className="num">
              {formatCount(value)}
            </text>
          </g>
        ))}

        {days.map((day, index) => {
          const x = xFor(index)
          const y = yFor(day.count)
          const active = hover === index
          return (
            <g key={day.date} onMouseEnter={() => setHover(index)}>
              <rect x={x - slot / 2} y={PADDING_TOP} width={slot} height={plotHeight} fill="transparent" />
              {day.count > 0 ? (
                <rect x={x - barWidth / 2} y={y} width={barWidth} height={PADDING_TOP + plotHeight - y} rx={2} fill={active ? 'var(--color-brand-800)' : 'var(--color-brand-600)'} />
              ) : (
                <rect x={x - barWidth / 2} y={PADDING_TOP + plotHeight - 2} width={barWidth} height={2} rx={1} fill="var(--color-line-strong)" />
              )}
              {(days.length - 1 - index) % 7 === 0 && (
                <text x={x} y={HEIGHT - 6} textAnchor={x < 40 ? 'start' : x > width - 40 ? 'end' : 'middle'} fill="var(--color-ink-3)" fontSize={10} className="num">
                  {formatDate(day.date, locale).replace(/\s?\d{4}$/, '')}
                </text>
              )}
            </g>
          )
        })}
      </svg>

      <table className="sr-only">
        <caption>{t('overview.volumeLead')}</caption>
        <tbody>
          {days.map((day) => (
            <tr key={day.date}>
              <th scope="row">{formatDate(day.date, locale)}</th>
              <td>{day.count}</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}
