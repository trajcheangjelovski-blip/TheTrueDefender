<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the external publish API. The caller must send
 *   Authorization: Bearer <token>
 * matching the configured token (Admin setting `publish_api_token`, else env
 * PUBLISH_API_TOKEN). If no token is configured the endpoint stays closed —
 * an unset token never means "open to everyone".
 */
class EnsurePublishToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) Setting::get('publish_api_token', config('services.publish_api.token'));
        $given = (string) ($request->bearerToken() ?? '');

        if ($expected === '' || ! hash_equals($expected, $given)) {
            return response()->json(['error' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
