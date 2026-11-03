<?php

use App\Modules\Identity\Http\Middleware\RequireMfaForPrivilegedRoles;
use App\Modules\Integrations\Http\Middleware\AuthenticateApiKey;
use App\Modules\Integrations\Http\Middleware\EnforceIdempotency;
use App\Modules\Integrations\Http\Middleware\RequireApiScope;
use App\Modules\Platform\Http\Middleware\ApplyRequestLocale;
use App\Modules\Platform\Http\Middleware\AssignRequestId;
use App\Modules\Tenancy\Http\Middleware\ApplyDatabaseSessionContext;
use App\Modules\Tenancy\Http\Middleware\ResolveSessionTenant;
use App\Support\Http\RenderApiExceptions;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([__DIR__.'/../app/Modules/ZatcaGateway/Console'])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend([AssignRequestId::class, ApplyDatabaseSessionContext::class, ApplyRequestLocale::class]);

        // Dashboard SPA authenticates with Sanctum's cookie session on the 'api' group.
        $middleware->statefulApi();

        // API callers get the 401 envelope, never a redirect (there is no server-side login page).
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*', 'app/*') ? null : '/sign-in');

        $middleware->alias([
            'tenant.session' => ResolveSessionTenant::class,
            'mfa.privileged' => RequireMfaForPrivilegedRoles::class,
            'api.key' => AuthenticateApiKey::class,
            'api.scope' => RequireApiScope::class,
            'idempotent' => EnforceIdempotency::class,
        ]);

        // Tenant context must exist before throttling (limits are per key/organization) and
        // before route-model binding (tenant-scoped models would never resolve otherwise).
        $middleware->prependToPriorityList(ThrottleRequests::class, AuthenticateApiKey::class);
        $middleware->prependToPriorityList(SubstituteBindings::class, ResolveSessionTenant::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        RenderApiExceptions::register($exceptions);
    })->create();
