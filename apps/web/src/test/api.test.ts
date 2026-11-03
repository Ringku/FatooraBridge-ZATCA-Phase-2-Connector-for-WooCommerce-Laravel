import { api, ApiError, setOrganization } from '../lib/api'

function respond(status: number, body: unknown) {
  return Promise.resolve(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }))
}

describe('api client', () => {
  afterEach(() => {
    vi.restoreAllMocks()
    setOrganization(null)
  })

  it('unwraps the success envelope and sends the tenant header', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(() => respond(200, { success: true, data: { ok: 1 }, request_id: 'r1' }))
    setOrganization('org-1')

    await expect(api.get('/app/organization')).resolves.toEqual({ ok: 1 })
    const init = fetchMock.mock.calls[0]![1]!
    expect((init.headers as Record<string, string>)['X-Organization-Id']).toBe('org-1')
    expect(init.credentials).toBe('include')
  })

  it('turns the error envelope into an ApiError with field errors and request id', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(() =>
      respond(422, { success: false, error: { code: 'VALIDATION_FAILED', message: 'Invalid', details: [{ field: 'vat_number', message: 'Bad VAT' }] }, request_id: 'req_9' }),
    )

    const error = await api.get('/app/organization').catch((e: unknown) => e)
    expect(error).toBeInstanceOf(ApiError)
    expect((error as ApiError).code).toBe('VALIDATION_FAILED')
    expect((error as ApiError).fieldErrors).toEqual({ vat_number: ['Bad VAT'] })
    expect((error as ApiError).requestId).toBe('req_9')
  })

  it('reports network failures as status 0', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(() => Promise.reject(new TypeError('Failed to fetch')))
    const error = (await api.get('/app/auth/me').catch((e: unknown) => e)) as ApiError
    expect(error.status).toBe(0)
    expect(error.code).toBe('NETWORK_ERROR')
  })
})
