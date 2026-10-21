<?php

/*
| Permission catalog and role bundles (prompt §7, docs/architecture/07 §2).
| Roles are global (organization_id NULL) templates assigned per organization through
| spatie teams. Run `php artisan db:seed --class=AccessControlSeeder` after changes.
*/

$merchantRead = [
    'organization.view', 'documents.view', 'customers.view', 'products.view', 'egs.view', 'usage.view',
];

$merchantAll = [
    ...$merchantRead,
    'organization.manage', 'members.view', 'members.manage',
    'documents.create', 'documents.submit', 'credit_notes.create', 'credit_notes.approve', 'debit_notes.create',
    'customers.manage', 'products.manage', 'egs.onboard',
    'api_keys.view', 'api_keys.manage', 'webhooks.manage',
    'billing.view', 'billing.manage', 'audit.view', 'settings.manage',
];

$platformAll = [
    'platform.access', 'platform.organizations.manage', 'platform.compliance.manage',
    'platform.support.access', 'platform.billing.manage', 'platform.queues.view', 'platform.audit.view',
];

return [
    'guard' => 'web',

    'permissions' => [
        ...$merchantAll,
        'agency.clients.view', 'agency.clients.manage',
        ...$platformAll,
    ],

    'roles' => [
        // Platform (members of the platform organization)
        'super_admin' => $platformAll,
        'compliance_admin' => ['platform.access', 'platform.compliance.manage', 'platform.audit.view'],
        'support_admin' => ['platform.access', 'platform.support.access', 'platform.audit.view'],
        'finance_admin' => ['platform.access', 'platform.billing.manage'],
        'developer_admin' => ['platform.access', 'platform.queues.view', 'platform.support.access'],

        // Agency
        'agency_owner' => [...$merchantAll, 'agency.clients.view', 'agency.clients.manage'],
        'agency_admin' => [...array_diff($merchantAll, ['billing.manage']), 'agency.clients.view', 'agency.clients.manage'],
        'agency_staff' => [...$merchantRead, 'documents.create', 'agency.clients.view'],

        // Merchant
        'business_owner' => $merchantAll,
        'admin' => array_values(array_diff($merchantAll, ['billing.manage'])),
        'accountant' => [...$merchantRead, 'documents.create', 'documents.submit', 'credit_notes.create', 'credit_notes.approve', 'debit_notes.create', 'billing.view', 'audit.view'],
        'manager' => [...$merchantRead, 'documents.create', 'documents.submit', 'customers.manage', 'products.manage', 'members.view'],
        'invoice_operator' => [...$merchantRead, 'documents.create', 'documents.submit', 'customers.manage'],
        'viewer' => $merchantRead,
    ],

    // Users holding any of these roles must have MFA enabled before using the dashboard.
    'mfa_required_roles' => [
        'super_admin', 'compliance_admin', 'support_admin', 'finance_admin', 'developer_admin', 'agency_owner',
    ],
];
