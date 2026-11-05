<?php

namespace App\Providers;

use App\Modules\Documents\Infrastructure\ArtifactStore;
use App\Modules\Documents\Pdf\ChromePdfRenderer;
use App\Modules\Documents\Pdf\GotenbergPdfRenderer;
use App\Modules\Documents\Pdf\PdfRenderer;
use App\Modules\Integrations\Domain\ApiKeyPrincipal;
use App\Modules\Platform\Contracts\SecretVault;
use App\Modules\Platform\Infrastructure\EnvelopeSecretVault;
use App\Modules\Tenancy\Contracts\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped: reset for every request and queued job, so tenants never leak.
        $this->app->scoped(TenantContext::class);

        $this->app->bind(ArtifactStore::class, fn () => new ArtifactStore((string) config('fatoora.artifacts.disk')));

        $this->app->bind(PdfRenderer::class, fn () => config('fatoora.pdf.driver') === 'chrome'
            ? new ChromePdfRenderer(config('fatoora.pdf.chrome_binary'), (int) config('fatoora.pdf.timeout_seconds'))
            : new GotenbergPdfRenderer((string) config('fatoora.pdf.gotenberg_url'), (int) config('fatoora.pdf.timeout_seconds')));

        $this->app->bind(SecretVault::class, fn ($app) => new EnvelopeSecretVault(
            $app->make(TenantContext::class),
            config('fatoora.vault.master_key'),
            (int) config('fatoora.vault.key_version'),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Password::defaults(function () {
            $rule = Password::min(12)->max(128);

            // Breached-password check (k-anonymity range query) outside local/testing.
            return $this->app->environment('production', 'staging') ? $rule->uncompromised() : $rule;
        });

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute((int) config('fatoora.auth.attempts_per_minute_per_ip'))
            ->by('auth|'.$request->ip()));

        RateLimiter::for('validate', fn (Request $request) => Limit::perMinute((int) config('fatoora.api.rate_limits.validate_per_minute'))
            ->by('validate|'.($request->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE)?->organizationId ?? $request->ip())));

        // Both the key and its organization must stay under their limits.
        RateLimiter::for('public-api', function (Request $request) {
            $principal = $request->attributes->get(ApiKeyPrincipal::REQUEST_ATTRIBUTE);
            if (! $principal instanceof ApiKeyPrincipal) {
                return Limit::perMinute(10)->by('anonymous|'.$request->ip());
            }

            return [
                Limit::perMinute((int) config('fatoora.api.rate_limits.per_key_per_minute'))->by('key|'.$principal->id),
                Limit::perMinute((int) config('fatoora.api.rate_limits.per_organization_per_minute'))->by('org|'.$principal->organizationId),
            ];
        });
    }
}
