import { createRootRoute, createRoute, createRouter, lazyRouteComponent, Outlet, useNavigate, useRouter } from '@tanstack/react-router'
import { useEffect, useState } from 'react'
import { SessionProvider, useMe } from './auth/session'
import { AppShell } from './components/shell/AppShell'
import { Splash } from './components/shell/Splash'
import { ErrorNotice } from './components/ui/ErrorNotice'
import { NotFoundPage } from './features/NotFoundPage'
import { RegisterPage } from './features/auth/RegisterPage'
import { SignInPage } from './features/auth/SignInPage'
import type { DocumentsSearch } from './features/documents/DocumentsPage'

const rootRoute = createRootRoute({
  component: Outlet,
  notFoundComponent: NotFoundPage,
})

/**
 * Redirects once per target. <Navigate> navigates again whenever its props object changes,
 * which loops when the parent re-renders on router state.
 */
function Redirect({ to, redirect }: { to: '/' | '/sign-in'; redirect?: string }) {
  const navigate = useNavigate()
  useEffect(() => {
    void navigate(to === '/sign-in' ? { to, search: redirect ? { redirect } : {}, replace: true } : { to, replace: true })
  }, [navigate, to, redirect])
  return <Splash />
}

/** Only signed-out visitors see the auth pages. */
function GuestOnly({ children }: { children: React.ReactNode }) {
  const me = useMe()
  if (me.isPending) return <Splash />
  if (me.data) return <Redirect to="/" />
  return <>{children}</>
}

const signInRoute = createRoute({
  getParentRoute: () => rootRoute,
  path: '/sign-in',
  validateSearch: (search: Record<string, unknown>): { redirect?: string } => (typeof search.redirect === 'string' && search.redirect.startsWith('/') ? { redirect: search.redirect } : {}),
  component: () => (
    <GuestOnly>
      <SignInPage />
    </GuestOnly>
  ),
})

const registerRoute = createRoute({
  getParentRoute: () => rootRoute,
  path: '/register',
  component: () => (
    <GuestOnly>
      <RegisterPage />
    </GuestOnly>
  ),
})

function AuthGate() {
  const me = useMe()
  const router = useRouter()
  // Where the visitor was headed, captured once; not subscribed, so navigating away does not re-render this.
  const [requested] = useState(() => router.latestLocation.href)

  if (me.isPending) return <Splash />
  if (me.isError)
    return (
      <div className="mx-auto max-w-lg p-6 pt-24">
        <ErrorNotice error={me.error} onRetry={() => void me.refetch()} />
      </div>
    )
  if (!me.data) return <Redirect to="/sign-in" redirect={requested !== '/' ? requested : undefined} />
  return (
    <SessionProvider user={me.data}>
      <AppShell />
    </SessionProvider>
  )
}

// Pages load on first visit; the shell, sign-in and registration ship in the main bundle.
const appRoute = createRoute({ getParentRoute: () => rootRoute, id: 'app', component: AuthGate })

const overviewRoute = createRoute({ getParentRoute: () => appRoute, path: '/', component: lazyRouteComponent(() => import('./features/overview/OverviewPage'), 'OverviewPage') })

const documentsRoute = createRoute({
  getParentRoute: () => appRoute,
  path: '/documents',
  validateSearch: (search: Record<string, unknown>): DocumentsSearch => {
    const pick = (key: string) => (typeof search[key] === 'string' && search[key] !== '' ? (search[key] as string) : undefined)
    return { type: pick('type'), status: pick('status'), kind: pick('kind'), number: pick('number'), from: pick('from'), to: pick('to') }
  },
  component: lazyRouteComponent(() => import('./features/documents/DocumentsPage'), 'DocumentsPage'),
})

export const documentRoute = createRoute({ getParentRoute: () => appRoute, path: '/documents/$id', component: lazyRouteComponent(() => import('./features/documents/DocumentDetailPage'), 'DocumentDetailPage') })
const egsRoute = createRoute({ getParentRoute: () => appRoute, path: '/egs', component: lazyRouteComponent(() => import('./features/egs/EgsUnitsPage'), 'EgsUnitsPage') })
const egsNewRoute = createRoute({ getParentRoute: () => appRoute, path: '/egs/new', component: lazyRouteComponent(() => import('./features/egs/NewEgsUnitPage'), 'NewEgsUnitPage') })
export const onboardingRoute = createRoute({ getParentRoute: () => appRoute, path: '/egs/onboarding/$sessionId', component: lazyRouteComponent(() => import('./features/egs/OnboardingPage'), 'OnboardingPage') })
const businessRoute = createRoute({ getParentRoute: () => appRoute, path: '/business', component: lazyRouteComponent(() => import('./features/business/BusinessProfilePage'), 'BusinessProfilePage') })
const apiKeysRoute = createRoute({ getParentRoute: () => appRoute, path: '/developers/api-keys', component: lazyRouteComponent(() => import('./features/developers/ApiKeysPage'), 'ApiKeysPage') })
const securityRoute = createRoute({ getParentRoute: () => appRoute, path: '/settings/security', component: lazyRouteComponent(() => import('./features/settings/SecurityPage'), 'SecurityPage') })

const routeTree = rootRoute.addChildren([
  signInRoute,
  registerRoute,
  appRoute.addChildren([overviewRoute, documentsRoute, documentRoute, egsRoute, egsNewRoute, onboardingRoute, businessRoute, apiKeysRoute, securityRoute]),
])

export const router = createRouter({ routeTree, defaultPreload: 'intent', scrollRestoration: true })

declare module '@tanstack/react-router' {
  interface Register {
    router: typeof router
  }
}
