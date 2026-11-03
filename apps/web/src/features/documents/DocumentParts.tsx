import { useTranslation } from 'react-i18next'
import { Money } from '../../components/ui/Money'
import { Panel } from '../../components/ui/Panel'
import { formatAmount } from '../../lib/format'
import type { Address, Document, Party } from '../../lib/types'

function addressLines(address: Address | null | undefined, separator: string, additionalLabel: string): string[] {
  if (!address) return []
  const first = [address.building_number, address.street].filter(Boolean).join(' ')
  const second = [address.district, address.city, address.postal_code].filter(Boolean).join(separator)
  return [first, second, address.additional_number ? `${additionalLabel}: ${address.additional_number}` : ''].filter(Boolean)
}

export function PartyCard({ title, party, empty }: { title: string; party: Party | null; empty?: string }) {
  const { t, i18n } = useTranslation()
  const lines = addressLines(party?.address, i18n.language === 'ar' ? '، ' : ', ', t('business.additional'))
  const hasParty = Boolean(party && (party.name || party.name_ar || party.vat_number))

  return (
    <Panel title={title}>
      {!hasParty ? (
        <p className="text-[0.8125rem] text-ink-3">{empty}</p>
      ) : (
        <div className="space-y-3 text-[0.8125rem]">
          <div>
            <p className="font-semibold text-ink">{party?.name_ar || party?.name}</p>
            {party?.name_ar && party.name && party.name !== party.name_ar && (
              <p className="text-ink-3" dir="ltr">
                {party.name}
              </p>
            )}
          </div>
          <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5">
            {party?.vat_number && (
              <>
                <dt className="text-ink-3">{t('document.vatNumber')}</dt>
                <dd className="num text-ink" dir="ltr">
                  {party.vat_number}
                </dd>
              </>
            )}
            {party?.commercial_registration && (
              <>
                <dt className="text-ink-3">{t('document.crNumber')}</dt>
                <dd className="num text-ink" dir="ltr">
                  {party.commercial_registration}
                </dd>
              </>
            )}
          </dl>
          {lines.length > 0 && (
            <address className="text-ink-2 not-italic">
              {lines.map((line) => (
                <span key={line} className="block">
                  {line}
                </span>
              ))}
            </address>
          )}
        </div>
      )}
    </Panel>
  )
}

export function LinesTable({ document }: { document: Document }) {
  const { t } = useTranslation()
  const th = 'h-10 px-4 text-2xs font-medium tracking-wide text-ink-3 whitespace-nowrap'
  const hasDiscount = (document.lines ?? []).some((line) => Number(line.discount ?? 0) !== 0)

  return (
    <div className="overflow-x-auto">
      <table className="w-full min-w-[680px] border-collapse text-[0.8125rem]">
        <thead className="border-b border-line bg-sunken">
          <tr>
            <th scope="col" className={`${th} w-10 text-start`}>
              {t('document.line.no')}
            </th>
            <th scope="col" className={`${th} text-start`}>
              {t('document.line.item')}
            </th>
            <th scope="col" className={`${th} text-end`}>
              {t('document.line.qty')}
            </th>
            <th scope="col" className={`${th} text-end`}>
              {t('document.line.price')}
            </th>
            {hasDiscount && (
              <th scope="col" className={`${th} text-end`}>
                {t('document.line.discount')}
              </th>
            )}
            <th scope="col" className={`${th} text-end`}>
              {t('document.line.vatRate')}
            </th>
            <th scope="col" className={`${th} text-end`}>
              {t('document.line.vat')}
            </th>
            <th scope="col" className={`${th} text-end`}>
              {t('document.line.total')}
            </th>
          </tr>
        </thead>
        <tbody className="divide-y divide-line">
          {(document.lines ?? []).map((line) => (
            <tr key={line.line_no}>
              <td className="num px-4 py-3 text-ink-3">{line.line_no}</td>
              <td className="px-4 py-3">
                <p className="text-ink">{line.name_ar || line.name}</p>
                {line.name_ar && line.name !== line.name_ar && (
                  <p className="text-2xs text-ink-3" dir="ltr">
                    {line.name}
                  </p>
                )}
                {line.exemption_reason_code && (
                  <p className="mt-0.5 text-2xs text-ink-3" dir="auto">
                    <span className="font-mono">{line.exemption_reason_code}</span>
                    {line.exemption_reason_text && ` — ${line.exemption_reason_text}`}
                  </p>
                )}
              </td>
              <td className="num px-4 py-3 text-end text-ink-2">
                <bdi dir="ltr">
                  {formatAmount(line.quantity, Number(line.quantity) % 1 === 0 ? 0 : 2)}
                  {line.unit_code && <span className="ms-1 text-2xs text-ink-3">{line.unit_code}</span>}
                </bdi>
              </td>
              <td className="px-4 py-3 text-end text-ink-2">
                <Money value={line.unit_price} currency={document.currency} />
              </td>
              {hasDiscount && (
                <td className="px-4 py-3 text-end text-ink-2">
                  <Money value={line.discount} currency={document.currency} />
                </td>
              )}
              <td className="num px-4 py-3 text-end text-ink-2">
                <bdi dir="ltr">
                  {formatAmount(line.vat_rate, 0)}% <span className="text-2xs text-ink-3">{line.vat_category}</span>
                </bdi>
              </td>
              <td className="px-4 py-3 text-end text-ink-2">
                <Money value={line.vat_amount} currency={document.currency} />
              </td>
              <td className="px-4 py-3 text-end font-medium text-ink">
                <Money value={line.total_incl_vat} currency={document.currency} />
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  )
}

export function TotalsTable({ document }: { document: Document }) {
  const { t } = useTranslation()
  const { totals, currency } = document
  const rows: { label: string; value: string; strong?: boolean; hideZero?: boolean }[] = [
    { label: t('document.totals.lineExtension'), value: totals.line_extension },
    { label: t('document.totals.allowances'), value: totals.allowances, hideZero: true },
    { label: t('document.totals.charges'), value: totals.charges, hideZero: true },
    { label: t('document.totals.taxExclusive'), value: totals.tax_exclusive },
    { label: t('document.totals.tax'), value: totals.tax },
    { label: t('document.totals.taxInclusive'), value: totals.tax_inclusive, strong: true },
    { label: t('document.totals.prepaid'), value: totals.prepaid, hideZero: true },
  ]

  return (
    <dl className="w-full max-w-sm space-y-2 text-[0.8125rem]">
      {rows
        .filter((row) => !(row.hideZero && Number(row.value) === 0))
        .map((row) => (
          <div key={row.label} className={row.strong ? 'flex items-baseline justify-between border-t border-line-strong pt-2.5 text-[0.9375rem] font-semibold text-ink' : 'flex items-baseline justify-between text-ink-2'}>
            <dt>{row.label}</dt>
            <dd>
              <Money value={row.value} currency={currency} />
            </dd>
          </div>
        ))}
    </dl>
  )
}
