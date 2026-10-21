<?php

namespace App\Modules\Tenancy\Domain\Enums;

enum OrganizationType: string
{
    case Platform = 'platform';
    case Agency = 'agency';
    case Merchant = 'merchant';
}
