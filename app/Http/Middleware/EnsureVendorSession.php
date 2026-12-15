<?php

namespace App\Http\Middleware;

use App\Services\AdminApi\AdminSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Pages for a signed-in vendor: a live Admin API session that has not been idle or open too long. */
class EnsureVendorSession
{
    public function __construct(private readonly AdminSession $session) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->session->check()) {
            return $request->expectsJson() ? response()->json(['error' => 'session_ended'], 401) : redirect()->route($this->session->loginRoute());
        }

        if ($this->session->expired()) {
            $this->session->forget(); // the invitation link stays so the vendor can sign in again

            if ($request->expectsJson()) {
                return response()->json(['error' => 'session_ended'], 401);
            }

            return redirect()->route($this->session->loginRoute())->with('status', 'Your session has ended. Please sign in again.');
        }
        $this->session->touch();

        // DPDP: nothing but the notice, the withdrawal and sign-out until the current notice is accepted (the Admin refuses the calls as well)
        if ($this->session->consentRequired() && ! $request->routeIs('dpdp.*', 'logout')) {
            return $request->expectsJson()
                ? response()->json(['error' => 'consent_required', 'redirect' => route('dpdp.notice')], 403)
                : redirect()->route('dpdp.notice');
        }

        return $next($request);
    }
}
