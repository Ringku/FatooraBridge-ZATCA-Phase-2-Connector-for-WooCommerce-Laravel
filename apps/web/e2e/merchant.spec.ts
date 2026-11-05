import { expect, test, type Page } from '@playwright/test'

/**
 * A new merchant end to end, without ZATCA: register, complete the business profile, create an
 * API key, send an invoice through the public API, and read why it failed validation, in Arabic
 * and in English. Nothing here talks to ZATCA, so it runs in CI.
 */

const stamp = Date.now()
const email = `e2e-${stamp}@example.test`
const password = 'Riyadh-2026-e2e-pass'
const number = `E2E-${stamp}`

async function signIn(page: Page) {
  await page.getByLabel('البريد الإلكتروني').fill(email)
  await page.getByLabel('كلمة المرور').fill(password)
  await page.getByRole('button', { name: 'دخول' }).click()
}

test('a merchant registers, issues an invoice through the API and reads the validation result', async ({ page, request, baseURL }) => {
  await test.step('signed-out visitors are sent to sign-in, keeping the page they asked for', async () => {
    await page.goto('/documents?status=REJECTED')
    await expect(page).toHaveURL(/\/sign-in\?redirect=%2Fdocuments%3Fstatus%3DREJECTED$/)
    await expect(page.getByRole('heading', { name: 'تسجيل الدخول' })).toBeVisible()
  })

  await test.step('register a merchant account', async () => {
    await page.getByRole('link', { name: 'إنشاء حساب جديد' }).click()
    await page.locator('input[name=organization_name]').fill('مؤسسة اختبار المتصفح')
    await page.locator('input[name=name]').fill('سارة القحطاني')
    await page.locator('input[name=email]').fill(email)
    await page.locator('input[name=password]').fill(password)
    await page.locator('input[name=password_confirmation]').fill(password)
    await page.locator('form button[type=submit]').click()
    // The overview greets the signed-in user by first name.
    await expect(page.getByRole('heading', { level: 1, name: /سارة/ })).toBeVisible()
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  })

  await test.step('complete the business profile', async () => {
    await page.goto('/business')
    await page.locator('input[name=legal_name_ar]').fill('مؤسسة اختبار المتصفح')
    await page.locator('input[name=legal_name]').fill('Browser Test Est.')
    await page.locator('input[name=vat_number]').fill('399999999900003')
    await page.locator('input[name=commercial_registration]').fill('1010010000')
    await page.locator('input[name=building_number]').fill('1234')
    await page.locator('input[name=street]').fill('King Fahd Road')
    await page.locator('input[name=district]').fill('Al Olaya')
    await page.locator('input[name=city]').fill('Riyadh')
    await page.locator('input[name=postal_code]').fill('12211')
    await page.locator('select[name=country_subentity]').selectOption('Riyadh')
    await page.getByRole('button', { name: 'حفظ' }).click()
    await expect(page.getByText('البيانات مكتملة ومستوفية لمتطلبات بيانات البائع.')).toBeVisible()
  })

  let key = ''
  await test.step('create a test API key, shown once', async () => {
    await page.goto('/developers/api-keys')
    await page.getByRole('button', { name: 'إنشاء مفتاح' }).first().click()
    await page.locator('#create-key input[name=name]').fill('E2E key')
    await page.getByRole('button', { name: 'إنشاء المفتاح' }).click()
    const dialog = page.getByRole('dialog', { name: 'انسخ المفتاح الآن' })
    key = (await dialog.locator('code').innerText()).trim()
    expect(key.length).toBeGreaterThan(30)
    await dialog.getByRole('button', { name: 'حفظت المفتاح' }).click()
    await expect(page.getByRole('cell', { name: 'E2E key' })).toBeVisible()
  })

  let id = ''
  await test.step('send a standard invoice without a supply date through the public API', async () => {
    const response = await request.post(`${baseURL}/api/v1/invoices`, {
      headers: { Authorization: `Bearer ${key}`, 'Idempotency-Key': `e2e-${stamp}`, Accept: 'application/json' },
      data: {
        number,
        kind: 'standard',
        issue_date: new Date().toISOString().slice(0, 10),
        issue_time: '10:00:00',
        currency: 'SAR',
        payment: { means_code: '10' },
        customer: {
          name: 'Buyer Co',
          vat_number: '300000000000003',
          address: { street: 'Olaya St', building_number: '1111', district: 'Al Malaz', city: 'Riyadh', postal_code: '12345', country_code: 'SA', country_subentity: 'Riyadh' },
        },
        lines: [{ name: 'Consulting', name_ar: 'خدمات استشارية', quantity: '1', unit_price: '1000.00', vat_category: 'S', vat_rate: '15' }],
      },
    })
    expect(response.status()).toBe(202)
    id = (await response.json()).data.id
  })

  await test.step('the invoice shows up with its validation result in Arabic', async () => {
    // Validation runs on the queue; reload until it has finished.
    await expect(async () => {
      await page.goto('/documents')
      await expect(page.getByRole('row').filter({ hasText: number })).toContainText('لم تجتز التحقق', { timeout: 2_000 })
    }).toPass({ timeout: 45_000 })

    await page.getByRole('link', { name: number }).click()
    await expect(page).toHaveURL(new RegExp(`/documents/${id}$`))
    await expect(page.getByText('الفاتورة الضريبية تتطلب تاريخ التوريد.')).toBeVisible()
    await expect(page.getByText('BR-KSA-15', { exact: false }).first()).toBeVisible()
  })

  await test.step('switching to English mirrors the layout and the messages', async () => {
    await page.getByRole('button', { name: 'التبديل إلى الإنجليزية' }).click()
    await expect(page.locator('html')).toHaveAttribute('dir', 'ltr')
    await expect(page.getByText('A standard tax invoice needs the supply date.')).toBeVisible()
    await page.getByRole('button', { name: 'Switch to Arabic' }).click()
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  })

  await test.step('after the session ends, signing in returns to the same document', async () => {
    await page.context().clearCookies()
    await page.goto(`/documents/${id}`)
    await expect(page).toHaveURL(/\/sign-in\?redirect=/)
    await signIn(page)
    await expect(page).toHaveURL(new RegExp(`/documents/${id}$`))
    await expect(page.getByText('الفاتورة الضريبية تتطلب تاريخ التوريد.')).toBeVisible()
  })
})
