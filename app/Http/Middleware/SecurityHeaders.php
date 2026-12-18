<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Baseline browser hardening. No inline script/style is used by the views, so the CSP can stay strict. */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        // Open redirect (VAPT): back() and a failed validate() send the browser to the Referer header, which an attacker controls. Drop it, so
        // Laravel's "previous URL" comes from the session (the last page this server showed this user) or falls back to the site root.
        $request->headers->remove('referer');

        $response = $next($request);

        $response->headers->set('Cache-Control', 'no-store, private'); // pages carry vendor data
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Only the signed-agreement PDF may be framed, and only by our own viewer page (tot/signed); everything else can never be framed.
        $frameable = $request->routeIs('tot.signed.file');
        $response->headers->set('X-Frame-Options', $frameable ? 'SAMEORIGIN' : 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $response->headers->set('Content-Security-Policy', "default-src 'self'; img-src 'self' data:; frame-ancestors ".($frameable ? "'self'" : "'none'")."; form-action 'self'; base-uri 'self'");
        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }
}
