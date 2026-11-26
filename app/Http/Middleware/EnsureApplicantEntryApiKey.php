<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protects the Applicant Entry sync API: HTTPS only, and a shared secret in the X-Api-Key header.
 * Fails closed: if no key is configured the endpoint is unavailable.
 */
class EnsureApplicantEntryApiKey
{
    public const HEADER = 'X-Api-Key';

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->secure()) {
            return response()->json(['message' => 'HTTPS is required.'], 403);
        }

        $expected = (string) config('services.applicant_entry.api_key');
        if ($expected === '') {
            return response()->json(['message' => 'Sync endpoint is not configured.'], 503);
        }

        $given = (string) $request->header(self::HEADER, '');
        if ($given === '' || ! hash_equals($expected, $given)) {
            Log::warning('Rejected Applicant Entry sync request: missing or wrong API key.', ['ip' => $request->ip()]);

            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
