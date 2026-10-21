<?php

use App\Modules\ComplianceEngine\ComplianceEngineServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\ModuleServiceProvider;

return [
    AppServiceProvider::class,
    ModuleServiceProvider::class,
    ComplianceEngineServiceProvider::class,
];
