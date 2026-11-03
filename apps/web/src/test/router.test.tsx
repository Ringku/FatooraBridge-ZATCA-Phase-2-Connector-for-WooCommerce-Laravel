import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { RouterProvider } from '@tanstack/react-router'
import { render, screen, waitFor } from '@testing-library/react'
import i18n from '../i18n'
import { router } from '../router'

beforeAll(() => i18n.changeLanguage('ar'))
afterEach(() => vi.restoreAllMocks())

describe('router', () => {
  it('sends signed-out visitors to sign-in once, keeping where they were headed', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(() =>
      Promise.resolve(new Response(JSON.stringify({ success: false, error: { code: 'UNAUTHENTICATED', message: 'Authentication is required.', details: [] } }), { status: 401, headers: { 'Content-Type': 'application/json' } })),
    )
    window.history.replaceState(null, '', '/documents?status=REJECTED')
    const navigate = vi.spyOn(router, 'navigate')

    render(
      <QueryClientProvider client={new QueryClient()}>
        <RouterProvider router={router} />
      </QueryClientProvider>,
    )

    expect(await screen.findByRole('heading', { name: 'تسجيل الدخول' })).toBeInTheDocument()
    await waitFor(() => expect(window.location.pathname).toBe('/sign-in'))
    expect(new URLSearchParams(window.location.search).get('redirect')).toBe('/documents?status=REJECTED')
    expect(navigate).toHaveBeenCalledTimes(1)
  })
})
