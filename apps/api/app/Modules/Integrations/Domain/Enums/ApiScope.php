<?php

namespace App\Modules\Integrations\Domain\Enums;

/**
 * Scopes an API key can hold (docs/architecture/04-api-specification.md §2).
 */
enum ApiScope: string
{
    case InvoicesRead = 'invoices:read';
    case InvoicesWrite = 'invoices:write';
    case InvoicesSubmit = 'invoices:submit';
    case CreditNotesRead = 'credit_notes:read';
    case CreditNotesWrite = 'credit_notes:write';
    case DebitNotesRead = 'debit_notes:read';
    case DebitNotesWrite = 'debit_notes:write';
    case CustomersRead = 'customers:read';
    case CustomersWrite = 'customers:write';
    case ProductsRead = 'products:read';
    case ProductsWrite = 'products:write';
    case Validate = 'validate';
    case ZatcaRead = 'zatca:read';
    case ZatcaOnboard = 'zatca:onboard';
    case SubmissionsRead = 'submissions:read';
    case WebhooksRead = 'webhooks:read';
    case WebhooksWrite = 'webhooks:write';
    case UsageRead = 'usage:read';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
