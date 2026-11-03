// Shapes returned by the dashboard API (apps/api resources). Decimal amounts arrive as strings.

export type Membership = {
  id: string
  type: 'merchant' | 'agency' | 'platform'
  legal_name: string
  roles: string[]
  permissions: string[]
}

export type User = {
  id: string
  name: string
  email: string
  locale: string | null
  mfa_enabled: boolean
  organizations: Membership[]
}

export type DocumentStatus =
  | 'DRAFT'
  | 'QUEUED'
  | 'VALIDATION_FAILED'
  | 'SIGNED'
  | 'SUBMITTED'
  | 'REPORTED'
  | 'REPORTED_WITH_WARNINGS'
  | 'CLEARED'
  | 'CLEARED_WITH_WARNINGS'
  | 'REJECTED'
  | 'RETRYING'
  | 'FAILED'
  | 'PARTIALLY_PROCESSED'
  | 'CANCELLED'

export type DocumentType = 'invoice' | 'credit_note' | 'debit_note'
export type InvoiceKind = 'standard' | 'simplified'
export type Environment = 'test' | 'live'

export type Address = {
  street?: string | null
  building_number?: string | null
  additional_number?: string | null
  district?: string | null
  city?: string | null
  postal_code?: string | null
  country_code?: string | null
  country_subentity?: string | null
}

export type Party = {
  name?: string | null
  name_ar?: string | null
  vat_number?: string | null
  commercial_registration?: string | null
  other_id?: string | null
  other_id_scheme?: string | null
  address?: Address | null
}

export type DocumentLine = {
  line_no: number
  name: string
  name_ar: string | null
  quantity: string
  unit_code: string | null
  unit_price: string
  discount: string | null
  net_amount: string
  vat_category: string
  vat_rate: string
  vat_amount: string
  total_incl_vat: string
  exemption_reason_code: string | null
  exemption_reason_text: string | null
}

export type TaxBreakdownRow = {
  category?: string
  rate?: string
  taxable_amount?: string
  tax_amount?: string
  exemption_reason_code?: string | null
  exemption_reason_text?: string | null
}

export type Document = {
  id: string
  uuid: string
  type: DocumentType
  kind: InvoiceKind
  number: string
  status: DocumentStatus
  statuses: { local_validation: string | null; sdk_validation: string | null; zatca: string | null }
  environment: Environment
  issue_date: string
  issue_time: string
  supply_date: string | null
  currency: string
  exchange_rate: string | null
  seller: Party | null
  buyer: Party | null
  totals: {
    line_extension: string
    allowances: string
    charges: string
    tax_exclusive: string
    tax: string
    tax_inclusive: string
    prepaid: string
    payable: string
  }
  tax_breakdown: TaxBreakdownRow[] | null
  lines?: DocumentLine[]
  allowance_charges?: {
    type: 'allowance' | 'charge'
    amount: string
    vat_category: string
    vat_rate: string
    vat_amount: string
    reason: string | null
    reason_code: string | null
  }[]
  external_ref: string | null
  source: string | null
  auto_submit: boolean
  created_at: string | null
}

export type TimelineEvent = {
  type: string
  from_status: string | null
  to_status: string | null
  data: Record<string, unknown> | null
  actor_type: string | null
  request_id: string | null
  occurred_at: string
}

export type ValidationIssue = {
  code: string
  field: string | null
  message: string
  severity: 'error' | 'warning' | 'info' | string
  solution: string | null
  source: string | null
  reference: string | null
}

export type ValidationReport = {
  statuses: { local_validation: string | null; sdk_validation: string | null }
  layers: { layer: string; status: string; validator_version: string | null; note: string | null; validated_at: string; issues: ValidationIssue[] }[]
}

/** Merchant-facing explanation of a ZATCA code; unverified entries are our interpretation, not ZATCA text. */
export type Explanation = { verified: boolean; label: string | null; title: string; cause: string | null; fix: string | null; reference: string | null } | null

export type ZatcaMessage = { type?: string; code?: string; category?: string; message?: string; status?: string; explanation?: Explanation }

export type SubmissionReport = {
  document_id: string
  document_status: DocumentStatus
  zatca_status: string | null
  submission: {
    channel: 'reporting' | 'clearance' | string
    status: string
    attempts: number
    last_outcome: string | null
    last_failure_class: string | null
    next_attempt_at: string | null
    submitted_at: string | null
    finalized_at: string | null
  } | null
  attempts: {
    attempt_no: number
    endpoint: string
    http_status: number | null
    outcome: string | null
    failure_class: string | null
    zatca_status: string | null
    duration_ms: number | null
    error: string | null
    started_at: string | null
    finished_at: string | null
    messages: ZatcaMessage[]
  }[]
}

export type HealthLevel = 'green' | 'amber' | 'red'

export type Summary = {
  environment: Environment
  totals: { all: number; this_month: number; accepted: number; reported: number; cleared: number; with_warnings: number; in_progress: number; needs_attention: number }
  by_status: Partial<Record<DocumentStatus, number>>
  by_type: Partial<Record<DocumentType, number>>
  daily: { date: string; count: number }[]
  attention: Document[]
  egs: {
    units: number
    active: number
    onboarding: number
    credential_error: number
    certificates_expiring: number
    certificates_expired: number
    next_certificate_expiry: string | null
  }
  health: { level: HealthLevel; reasons: { code: string; level: HealthLevel; count?: number }[] }
}

export type EgsEnvironment = 'sandbox' | 'simulation' | 'production'

export type EgsUnit = {
  id: string
  name: string
  environment: EgsEnvironment
  status: 'onboarding' | 'active' | 'credential_error' | string
  invoice_type: string | null
  branch_name: string | null
  last_icv: number
  activated_at: string | null
  certificate: { serial: string; not_after: string; expires_soon: boolean } | null
  onboarding_session_id: string | null
}

export type OnboardingStepState = { status: 'done' | 'failed' | string; at?: string; [key: string]: unknown }

export type OnboardingSession = {
  id: string
  status: 'in_progress' | 'completed' | string
  current_step: number
  next_action: string | null
  steps: Partial<Record<'csr' | 'compliance_csid' | 'compliance_checks' | 'production_csid', OnboardingStepState>>
  egs_unit: { id: string; name: string; environment: EgsEnvironment; status: string; serial_number: string } | null
  completed_at: string | null
  compliance_checks?: Record<string, { status: string; http_status: number | null; messages: ZatcaMessage[] }>
}

export type OrganizationProfile = {
  id: string
  type: string
  legal_name: string
  legal_name_ar: string | null
  vat_number: string | null
  commercial_registration: string | null
  street: string | null
  building_number: string | null
  additional_number: string | null
  district: string | null
  city: string | null
  postal_code: string | null
  country_code: string | null
  country_subentity: string | null
  missing_fields: string[]
  complete: boolean
}

export type ApiKey = {
  id: string
  name: string
  prefix?: string
  environment: Environment
  scopes: string[]
  last_used_at?: string | null
  expires_at?: string | null
  revoked_at?: string | null
  created_at?: string | null
  masked_key: string
  ip_allowlist: string[] | null
  active: boolean
  key?: string
}
