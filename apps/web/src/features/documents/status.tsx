import { useTranslation } from 'react-i18next'
import { Badge, type Tone } from '../../components/ui/Badge'
import type { DocumentStatus } from '../../lib/types'

export const statusTone: Record<DocumentStatus, Tone> = {
  DRAFT: 'neutral',
  QUEUED: 'brand',
  SIGNED: 'brand',
  SUBMITTED: 'brand',
  RETRYING: 'warn',
  VALIDATION_FAILED: 'bad',
  REJECTED: 'bad',
  FAILED: 'bad',
  REPORTED: 'ok',
  CLEARED: 'ok',
  REPORTED_WITH_WARNINGS: 'warn',
  CLEARED_WITH_WARNINGS: 'warn',
  PARTIALLY_PROCESSED: 'warn',
  CANCELLED: 'neutral',
}

/** Status filter presets on the documents list (comma-separated values for filter[status]). */
export const statusGroups = {
  accepted: ['REPORTED', 'REPORTED_WITH_WARNINGS', 'CLEARED', 'CLEARED_WITH_WARNINGS'],
  attention: ['REJECTED', 'FAILED', 'VALIDATION_FAILED'],
  progress: ['DRAFT', 'QUEUED', 'SIGNED', 'SUBMITTED', 'RETRYING'],
} as const satisfies Record<string, DocumentStatus[]>

export function StatusBadge({ status }: { status: DocumentStatus }) {
  const { t } = useTranslation()
  return <Badge tone={statusTone[status] ?? 'neutral'}>{t(`status.${status}`, { defaultValue: status })}</Badge>
}

/** Result of one of the three independent checks (local, SDK, ZATCA). */
export function checkTone(value: string | null | undefined): Tone {
  const v = (value ?? '').toLowerCase()
  if (['passed', 'reported', 'cleared'].includes(v)) return 'ok'
  if (['failed', 'rejected', 'not_reported', 'not_cleared'].includes(v)) return 'bad'
  if (v.includes('warning') || v === 'retrying') return 'warn'
  if (['submitting', 'pending'].includes(v)) return 'brand'
  return 'neutral'
}

export function CheckBadge({ value }: { value: string | null | undefined }) {
  const { t } = useTranslation()
  const key = (value ?? 'pending').toLowerCase()
  return <Badge tone={checkTone(key)}>{t(`check.${key}`, { defaultValue: value ?? '—' })}</Badge>
}
