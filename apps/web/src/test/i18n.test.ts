import ar from '../i18n/ar'
import en from '../i18n/en'

type Tree = { [key: string]: string | Tree }

/** Flattens nested keys; Arabic plural suffixes collapse to the base key. */
function keys(tree: Tree, prefix = ''): Set<string> {
  const out = new Set<string>()
  for (const [key, value] of Object.entries(tree)) {
    const path = prefix ? `${prefix}.${key}` : key
    if (typeof value === 'string') out.add(path.replace(/_(zero|one|two|few|many|other)$/, ''))
    else for (const nested of keys(value, path)) out.add(nested)
  }
  return out
}

describe('translations', () => {
  it('Arabic and English define the same keys', () => {
    const arKeys = keys(ar as unknown as Tree)
    const enKeys = keys(en as unknown as Tree)
    expect([...enKeys].filter((k) => !arKeys.has(k))).toEqual([])
    expect([...arKeys].filter((k) => !enKeys.has(k))).toEqual([])
  })

  it('Arabic plurals cover every Arabic plural category', () => {
    const reasons = ar.health.reasons as Record<string, string>
    for (const base of ['SUBMISSIONS_FAILED', 'DOCUMENTS_REJECTED', 'DOCUMENTS_INVALID', 'SUBMISSIONS_RETRYING']) {
      for (const form of ['zero', 'one', 'two', 'few', 'many', 'other']) expect(reasons[`${base}_${form}`]).toBeTruthy()
    }
  })

  it('never claims certification or approval', () => {
    const all = JSON.stringify([ar, en])
    expect(all).not.toMatch(/certified|approved by zatca|معتمد من الهيئة|مرخص من الهيئة/i)
  })
})
