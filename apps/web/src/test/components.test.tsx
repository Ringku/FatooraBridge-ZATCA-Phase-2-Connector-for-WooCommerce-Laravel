import { render, screen } from '@testing-library/react'
import '../i18n'
import i18n from '../i18n'
import type { UseQueryResult } from '@tanstack/react-query'
import { Money } from '../components/ui/Money'
import { CheckBadge, StatusBadge } from '../features/documents/status'
import { SubmissionPanel } from '../features/documents/SubmissionPanel'
import type { SubmissionReport } from '../lib/types'

beforeAll(() => i18n.changeLanguage('ar'))

describe('components', () => {
  it('shows ZATCA statuses with the Arabic terms', () => {
    render(
      <>
        <StatusBadge status="CLEARED" />
        <StatusBadge status="REPORTED_WITH_WARNINGS" />
        <CheckBadge value="NOT_REPORTED" />
      </>,
    )
    expect(screen.getByText('معتمدة')).toBeInTheDocument()
    expect(screen.getByText('تم الإبلاغ مع ملاحظات')).toBeInTheDocument()
    expect(screen.getByText('لم يتم الإبلاغ')).toBeInTheDocument()
  })

  it('renders riyal amounts with the riyal sign before the number', () => {
    const { container } = render(<Money value="1150" />)
    expect(container.textContent).toBe('⃁1,150.00')
    expect(container.querySelector('bdi')?.getAttribute('dir')).toBe('ltr')
  })

  it('labels unverified ZATCA explanations as our interpretation and keeps the raw message', () => {
    const report: SubmissionReport = {
      document_id: 'd1',
      document_status: 'REJECTED',
      zatca_status: 'NOT_REPORTED',
      submission: { channel: 'reporting', status: 'rejected', attempts: 1, last_outcome: 'rejected', last_failure_class: 'permanent', next_attempt_at: null, submitted_at: '2026-11-03T10:00:00Z', finalized_at: '2026-11-03T10:00:01Z' },
      attempts: [
        {
          attempt_no: 1,
          endpoint: 'reporting',
          http_status: 400,
          outcome: 'rejected',
          failure_class: 'permanent',
          zatca_status: 'NOT_REPORTED',
          duration_ms: 420,
          error: null,
          started_at: '2026-11-03T10:00:00Z',
          finished_at: '2026-11-03T10:00:01Z',
          messages: [{ type: 'ERROR', code: 'BR-KSA-15', message: 'Supply date is required', explanation: { verified: false, label: 'FatooraBridge interpretation', title: 'تاريخ التوريد مفقود', cause: null, fix: 'أضف تاريخ التوريد', reference: null } }],
        },
      ],
    }
    render(<SubmissionPanel query={{ data: report, isError: false } as unknown as UseQueryResult<SubmissionReport>} />)

    expect(screen.getByText('Supply date is required')).toBeInTheDocument()
    expect(screen.getByText('تاريخ التوريد مفقود')).toBeInTheDocument()
    expect(screen.getByText('تفسير من فريقنا وليس نصًا من الهيئة')).toBeInTheDocument()
  })
})
