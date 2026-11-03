/**
 * Display formatting. Amounts and dates use Western digits in both languages, as on Saudi
 * tax invoices and in local accounting software. Calendar days follow Riyadh time.
 */

export const RIYAL = '⃁'
export const TIME_ZONE = 'Asia/Riyadh'

export type Locale = 'ar' | 'en'

const intlLocale = (locale: Locale) => (locale === 'ar' ? 'ar-SA-u-nu-latn' : 'en-GB')

const numberCache = new Map<string, Intl.NumberFormat>()
// Same grouping in both languages: Western digits, comma thousands, dot decimals.
function numberFormat(fractionDigits: number): Intl.NumberFormat {
  const key = String(fractionDigits)
  let format = numberCache.get(key)
  if (!format) {
    format = new Intl.NumberFormat('en-US', { minimumFractionDigits: fractionDigits, maximumFractionDigits: fractionDigits })
    numberCache.set(key, format)
  }
  return format
}

/** Amount string from the API ("1150.00") -> "1,150.00". */
export function formatAmount(value: string | number | null | undefined, fractionDigits = 2): string {
  if (value === null || value === undefined || value === '') return '—'
  const n = typeof value === 'number' ? value : Number(value)
  if (!Number.isFinite(n)) return String(value)
  return numberFormat(fractionDigits).format(n)
}

export function formatCount(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—'
  return numberFormat(0).format(value)
}

const dateCache = new Map<string, Intl.DateTimeFormat>()
function dateFormat(locale: string, options: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
  const key = locale + JSON.stringify(options)
  let format = dateCache.get(key)
  if (!format) {
    format = new Intl.DateTimeFormat(locale, { timeZone: TIME_ZONE, ...options })
    dateCache.set(key, format)
  }
  return format
}

/** Parses "YYYY-MM-DD" as a calendar day (noon UTC avoids shifting across midnight). */
function toDate(value: string | Date): Date {
  if (value instanceof Date) return value
  return /^\d{4}-\d{2}-\d{2}$/.test(value) ? new Date(`${value}T12:00:00Z`) : new Date(value)
}

/** 21 Oct 2026 / ٢١ أكتوبر 2026 style, Gregorian. */
export function formatDate(value: string | Date | null | undefined, locale: Locale = 'ar'): string {
  if (!value) return '—'
  return dateFormat(intlLocale(locale), { day: 'numeric', month: 'short', year: 'numeric' }).format(toDate(value))
}

export function formatDateTime(value: string | Date | null | undefined, locale: Locale = 'ar'): string {
  if (!value) return '—'
  return dateFormat(intlLocale(locale), { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', hour12: false }).format(toDate(value))
}

export function formatTime(value: string | Date, locale: Locale = 'ar'): string {
  return dateFormat(intlLocale(locale), { hour: '2-digit', minute: '2-digit', hour12: false }).format(toDate(value))
}

/** Umm al-Qura (official Saudi) Hijri date, e.g. "12 جمادى الأولى 1448 هـ". */
export function formatHijri(value: string | Date, locale: Locale = 'ar'): string {
  const tag = locale === 'ar' ? 'ar-SA-u-ca-islamic-umalqura-nu-latn' : 'en-u-ca-islamic-umalqura-nu-latn'
  return dateFormat(tag, { day: 'numeric', month: 'long', year: 'numeric' }).format(toDate(value))
}

export function formatWeekday(value: string | Date, locale: Locale = 'ar'): string {
  return dateFormat(intlLocale(locale), { weekday: 'long' }).format(toDate(value))
}

/** Today's calendar date in Riyadh as YYYY-MM-DD. */
export function todayInRiyadh(): string {
  return dateFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date())
}

/** Whole days from now until the given moment (negative when past). */
export function daysUntil(value: string | Date): number {
  return Math.ceil((toDate(value).getTime() - Date.now()) / 86_400_000)
}

/** "a1b2c3d4…9f0e" for long identifiers shown in tables. */
export function shortId(value: string | null | undefined, head = 8, tail = 4): string {
  if (!value) return '—'
  return value.length <= head + tail + 1 ? value : `${value.slice(0, head)}…${value.slice(-tail)}`
}
