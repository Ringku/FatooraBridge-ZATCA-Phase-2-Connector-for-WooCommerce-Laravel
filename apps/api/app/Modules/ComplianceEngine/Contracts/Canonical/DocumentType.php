<?php

namespace App\Modules\ComplianceEngine\Contracts\Canonical;

enum DocumentType: string
{
    case Invoice = 'invoice';
    case CreditNote = 'credit_note';
    case DebitNote = 'debit_note';
}
