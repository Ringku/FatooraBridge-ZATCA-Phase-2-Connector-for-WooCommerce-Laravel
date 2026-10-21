<?php

namespace App\Modules\ComplianceEngine;

use App\Modules\ComplianceEngine\Contracts\Security\KeyOperator;
use App\Modules\ComplianceEngine\Contracts\Validation\SdkValidator;
use App\Modules\ComplianceEngine\Contracts\Validation\ValidationPipeline;
use App\Modules\ComplianceEngine\Contracts\Xml\XmlEngine;
use App\Modules\ComplianceEngine\Security\VaultKeyOperator;
use App\Modules\ComplianceEngine\Validation\SchemaValidator;
use App\Modules\ComplianceEngine\Validation\Sdk\CliSdkValidator;
use App\Modules\ComplianceEngine\Validation\Sdk\SdkOutputParser;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

class ComplianceEngineServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(KeyOperator::class, VaultKeyOperator::class);

        $this->app->bind(SchemaValidator::class, fn () => new SchemaValidator(config('fatoora.validation.ubl_xsd')));

        $this->app->bind(SdkValidator::class, fn () => new CliSdkValidator(
            home: config('fatoora.validation.sdk.home'),
            javaBinary: (string) config('fatoora.validation.sdk.java'),
            timeoutSeconds: (int) config('fatoora.validation.sdk.timeout'),
            deferredUntilSigned: config('fatoora.validation.sdk.deferred_until_signed'),
            parser: new SdkOutputParser,
        ));

        $this->app->bind(ValidationPipeline::class, fn (Application $app) => new ValidationPipeline(
            rules: array_map(fn (string $class) => $app->make($class), config('fatoora.validation.business_rules')),
            disabledRuleCodes: array_values(config('fatoora.validation.disabled_rules')),
            xml: $app->make(XmlEngine::class),
            schema: $app->make(SchemaValidator::class),
            sdk: $app->make(SdkValidator::class),
        ));
    }
}
