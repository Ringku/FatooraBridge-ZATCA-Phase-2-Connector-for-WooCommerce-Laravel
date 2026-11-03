<?php

namespace App\Modules\Platform\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uses the client's Accept-Language (Arabic or English) for translated content such as
 * error explanations. Anything else falls back to the application locale.
 */
class ApplyRequestLocale
{
    public const SUPPORTED = ['ar', 'en'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->has('Accept-Language')) {
            $locale = $request->getPreferredLanguage(self::SUPPORTED);
            if ($locale !== null) {
                app()->setLocale($locale);
            }
        }

        return $next($request);
    }
}
