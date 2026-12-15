<?php

namespace TeamNiftyGmbH\FluxLicense\Http\Middleware;

use Closure;
use FluxErp\Settings\CoreSettings;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateLicenseKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $licenseKey = app(CoreSettings::class)->license_key;

        if (blank($licenseKey) || ! hash_equals($licenseKey, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Unauthorized'], 401);
        }

        return $next($request);
    }
}
