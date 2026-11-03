import { Link, useNavigate } from '@tanstack/react-router'
import { useTranslation } from 'react-i18next'
import { Money } from '../../components/ui/Money'
import { useLocale } from '../../i18n'
import { formatDate } from '../../lib/format'
import type { Document } from '../../lib/types'
import { StatusBadge } from './status'

export function buyerName(document: Document, walkIn: string): string {
  const buyer = document.buyer
  return buyer?.name_ar || buyer?.name || walkIn
}

/** Documents as a dense, scannable table. Rows open the detail page. */
export function DocumentTable({ documents, compact = false }: { documents: Document[]; compact?: boolean }) {
  const { t } = useTranslation()
  const { locale } = useLocale()
  const navigate = useNavigate()

  const th = 'h-10 px-4 text-start text-2xs font-medium tracking-wide text-ink-3 whitespace-nowrap'
  const td = 'px-4 py-3 align-middle'

  return (
    <>
      {/* Phones: one card per document */}
      <ul className="divide-y divide-line md:hidden">
        {documents.map((document) => (
          <li key={document.id}>
            <Link to="/documents/$id" params={{ id: document.id }} className="block px-4 py-3.5 active:bg-brand-50/60">
              <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                  <p className="num truncate font-medium text-ink" dir="ltr">
                    {document.number}
                  </p>
                  <p className="mt-0.5 truncate text-[0.8125rem] text-ink-3">
                    {t(`docType.${document.type}`)} · {t(`kind.${document.kind}`)} · {buyerName(document, t('documents.walkIn'))}
                  </p>
                </div>
                <Money value={document.totals.tax_inclusive} currency={document.currency} className="shrink-0 font-medium text-ink" />
              </div>
              <div className="mt-2 flex items-center justify-between gap-3">
                <span className="num text-2xs text-ink-3">{formatDate(document.issue_date, locale)}</span>
                <StatusBadge status={document.status} />
              </div>
            </Link>
          </li>
        ))}
      </ul>

    <div className="hidden overflow-x-auto md:block">
      <table className="w-full min-w-[720px] border-collapse text-[0.8125rem]">
        <thead className="border-b border-line bg-sunken">
          <tr>
            <th scope="col" className={th}>
              {t('documents.columns.number')}
            </th>
            <th scope="col" className={th}>
              {t('documents.columns.type')}
            </th>
            <th scope="col" className={th}>
              {t('documents.columns.buyer')}
            </th>
            <th scope="col" className={th}>
              {t('documents.columns.date')}
            </th>
            {!compact && (
              <th scope="col" className={`${th} text-end`}>
                {t('documents.columns.vat')}
              </th>
            )}
            <th scope="col" className={`${th} text-end`}>
              {t('documents.columns.total')}
            </th>
            <th scope="col" className={th}>
              {t('documents.columns.status')}
            </th>
          </tr>
        </thead>
        <tbody className="divide-y divide-line">
          {documents.map((document) => (
            <tr
              key={document.id}
              className="cursor-pointer transition-colors hover:bg-brand-50/50"
              onClick={(event) => {
                if ((event.target as HTMLElement).closest('a')) return
                void navigate({ to: '/documents/$id', params: { id: document.id } })
              }}
            >
              <td className={td}>
                <Link to="/documents/$id" params={{ id: document.id }} className="num font-medium whitespace-nowrap text-ink hover:text-brand-700 hover:underline underline-offset-4" dir="ltr">
                  {document.number}
                </Link>
              </td>
              <td className={`${td} whitespace-nowrap`}>
                <span className="text-ink">{t(`docType.${document.type}`)}</span>
                <span className="ms-1.5 text-ink-3">· {t(`kind.${document.kind}`)}</span>
              </td>
              <td className={`${td} max-w-[220px] truncate text-ink-2`}>{buyerName(document, t('documents.walkIn'))}</td>
              <td className={`${td} num whitespace-nowrap text-ink-2`}>{formatDate(document.issue_date, locale)}</td>
              {!compact && (
                <td className={`${td} text-end text-ink-2`}>
                  <Money value={document.totals.tax} currency={document.currency} />
                </td>
              )}
              <td className={`${td} text-end text-ink`}>
                <Money value={document.totals.tax_inclusive} currency={document.currency} className="font-medium" />
              </td>
              <td className={td}>
                <StatusBadge status={document.status} />
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
    </>
  )
}
