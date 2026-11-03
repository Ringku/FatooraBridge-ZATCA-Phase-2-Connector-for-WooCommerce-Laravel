import { createRootRoute, createRoute, createRouter, Navigate, Outlet, useRouterState } from '@tanstack/react-router'
import { SessionProvider, useMe } from './auth/session'
import { AppShell } from './components/shell/AppShell'
import { Splash } from './components/shell/Splash'
import { ErrorNotice } from './components/ui/ErrorNotice'
import { NotFoundPage } from './features/NotFoundPage'
import { ApiKeysPage } from './features/developers/ApiKeysPage'
import { RegisterPage } from './features/auth/RegisterPage'
import { SignInPage } from './features/auth/SignInPage'
import { BusinessProfilePage } from './features/business/BusinessProfilePage'
import { DocumentDetailPage } from './features/documents/DocumentDetailPage'
import { DocumentsPage, type DocumentsSearch } from './features/documents/DocumentsPage'
import { EgsUnitsPage } from './features/egs/EgsUnitsPage'
import { NewEgsUnitPage } from './features/egs/NewEgsUnitPage'
import { OnboardingPage } from './features/egs/OnboardingPage'
import { OverviewPage } from './features/overview/OverviewPage'
import { SecurityPage } from './features/settings/SecurityPage'

const rootRoute = createRootRoute({
  component: Outlet,
  notFoundComponent: NotFoundPage,
})

/** Only signed-out visitors see the auth pages. */
function GuestOnly({ children }: { children: React.ReactNode }) {
  const me = useMe()
  if (me.isPending) return <Splash />
  if (me.data) return <Navigate to="/" replace />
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
  const location = useRouterState({ select: (s) => s.location })

  if (me.isPending) return <Splash />
  if (me.isError)
    return (
      <div className="mx-auto max-w-lg p-6 pt-24">
        <ErrorNotice error={me.error} onRetry={() => void me.refetch()} />
      </div>
    )
  if (!me.data) {
    const redirect = location.href !== '/' ? location.href : undefined
    return <Navigate to="/sign-in" search={redirect ? { redirect } : {}} replace />
  }
  return (
    <SessionProvider user={me.data}>
      <AppShell />
    </SessionProvider>
  )
}

const appRoute = createRoute({ getParentRoute: () => rootRoute, id: 'app', component: AuthGate })

const overviewRoute = createRoute({ getParentRoute: () => appRoute, path: '/', component: OverviewPage })

const documentsRoute = createRoute({
  getParentRoute: () => appRoute,
  path: '/documents',
  validateSearch: (search: Record<string, unknown>): DocumentsSearch => {
    const pick = (key: string) => (typeof search[key] === 'string' && search[key] !== '' ? (search[key] as string) : undefined)
    return { type: pick('type'), status: pick('status'), kind: pick('kind'), number: pick('number'), from: pick('from'), to: pick('to') }
  },
  component: DocumentsPage,
})

export const documentRoute = createRoute({ getParentRoute: () => appRoute, path: '/documents/$id', component: DocumentDetailPage })
const egsRoute = createRoute({ getParentRoute: () => appRoute, path: '/egs', component: EgsUnitsPage })
const egsNewRoute = createRoute({ getParentRoute: () => appRoute, path: '/egs/new', component: NewEgsUnitPage })
export const onboardingRoute = createRoute({ getParentRoute: () => appRoute, path: '/egs/onboarding/$sessionId', component: OnboardingPage })
const businessRoute = createRoute({ getParentRoute: () => appRoute, path: '/business', component: BusinessProfilePage })
const apiKeysRoute = createRoute({ getParentRoute: () => appRoute, path: '/developers/api-keys', component: ApiKeysPage })
const securityRoute = createRoute({ getParentRoute: () => appRoute, path: '/settings/security', component: SecurityPage })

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
