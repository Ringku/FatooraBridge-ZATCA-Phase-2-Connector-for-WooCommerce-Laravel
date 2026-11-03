import { useQuery, useQueryClient } from '@tanstack/react-query'
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react'
import { useTranslation } from 'react-i18next'
import { api, ApiError, resetCsrf, setOrganization } from '../lib/api'
import { storage } from '../lib/storage'
import type { Environment, Membership, User } from '../lib/types'

const ORG_KEY = 'fb.org'
const ENV_KEY = 'fb.env'

type Session = {
  user: User
  organization: Membership
  organizations: Membership[]
  environment: Environment
  selectOrganization: (id: string) => void
  setEnvironment: (env: Environment) => void
  can: (permission: string) => boolean
  signOut: () => Promise<void>
}

const SessionContext = createContext<Session | null>(null)

export const meQueryKey = ['auth', 'me'] as const

/** Loads the signed-in user; resolves to null when there is no session. */
export function useMe() {
  return useQuery({
    queryKey: meQueryKey,
    queryFn: async () => {
      try {
        return await api.get<User>('/app/auth/me')
      } catch (error) {
        if (error instanceof ApiError && (error.status === 401 || error.status === 419)) return null
        throw error
      }
    },
    staleTime: 5 * 60_000,
    retry: false,
  })
}

export function SessionProvider({ user, children }: { user: User; children: ReactNode }) {
  const queryClient = useQueryClient()
  const organizations = user.organizations
  const [organizationId, setOrganizationId] = useState<string | null>(() => {
    const stored = storage.get(ORG_KEY)
    return organizations.some((o) => o.id === stored) ? stored : (organizations[0]?.id ?? null)
  })
  const [environment, setEnvironmentState] = useState<Environment>(() => (storage.get(ENV_KEY) === 'live' ? 'live' : 'test'))

  const organization = organizations.find((o) => o.id === organizationId) ?? organizations[0]

  // The API client must know the tenant before any tenant-scoped query runs.
  if (organization) setOrganization(organization.id)

  useEffect(() => {
    storage.set(ORG_KEY, organization?.id ?? null)
  }, [organization?.id])

  const selectOrganization = useCallback(
    (id: string) => {
      setOrganization(id)
      setOrganizationId(id)
      // Everything cached belongs to the previous tenant.
      queryClient.removeQueries({ predicate: (q) => q.queryKey[0] === 'org' })
    },
    [queryClient],
  )

  const setEnvironment = useCallback((env: Environment) => {
    storage.set(ENV_KEY, env)
    setEnvironmentState(env)
  }, [])

  const signOut = useCallback(async () => {
    try {
      await api.post('/app/auth/logout')
    } finally {
      resetCsrf()
      setOrganization(null)
      queryClient.clear()
      queryClient.setQueryData(meQueryKey, null)
    }
  }, [queryClient])

  const value = useMemo<Session | null>(() => {
    if (!organization) return null
    const permissions = new Set(organization.permissions ?? [])
    return {
      user,
      organization,
      organizations,
      environment,
      selectOrganization,
      setEnvironment,
      can: (permission) => permissions.has(permission),
      signOut,
    }
  }, [user, organization, organizations, environment, selectOrganization, setEnvironment, signOut])

  if (!value) return <NoOrganization onSignOut={signOut} />
  return <SessionContext.Provider value={value}>{children}</SessionContext.Provider>
}

export function useSession(): Session {
  const session = useContext(SessionContext)
  if (!session) throw new Error('useSession must be used inside SessionProvider')
  return session
}

/** Query keys of tenant data start with 'org' and the organization id, so switching never mixes tenants. */
export function useOrgKey(...parts: unknown[]): unknown[] {
  const { organization } = useSession()
  return ['org', organization.id, ...parts]
}

function NoOrganization({ onSignOut }: { onSignOut: () => Promise<void> }) {
  const { t } = useTranslation()
  return (
    <div className="grid min-h-screen place-items-center p-6 text-center">
      <div className="max-w-sm">
        <p className="text-ink-2">{t('errors.noOrganization')}</p>
        <button type="button" className="mt-4 text-brand-700 underline underline-offset-4" onClick={() => void onSignOut().then(() => window.location.assign('/sign-in'))}>
          {t('common.signOut')}
        </button>
      </div>
    </div>
  )
}
