import { formatAmount, formatCount, formatDate, formatHijri, RIYAL, shortId } from '../lib/format'

describe('format', () => {
  it('keeps two decimals with Western digits', () => {
    expect(formatAmount('1150')).toBe('1,150.00')
    expect(formatAmount('0.5')).toBe('0.50')
    expect(formatAmount(null)).toBe('—')
    expect(formatCount(12345)).toBe('12,345')
  })

  it('uses the Saudi Riyal sign code point', () => {
    expect(RIYAL.codePointAt(0)).toBe(0x20c1)
  })

  it('formats calendar days without shifting them across time zones', () => {
    expect(formatDate('2026-10-21', 'en')).toBe('21 Oct 2026')
    expect(formatDate('2026-10-21', 'ar')).toMatch(/^21 .+ 2026$/)
  })

  it('formats Umm al-Qura Hijri dates with Western digits', () => {
    expect(formatHijri('2026-11-03', 'ar')).toMatch(/1448/)
    expect(formatHijri('2026-11-03', 'ar')).not.toMatch(/[٠-٩]/)
  })

  it('shortens long identifiers', () => {
    expect(shortId('2d077b59-b845-4c59-b41a-b7ebb75b38ff')).toBe('2d077b59…38ff')
  })
})
