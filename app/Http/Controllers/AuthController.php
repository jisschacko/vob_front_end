<?php

namespace App\Http\Controllers;

use App\Services\AdminApi\AdminApiClient;
use App\Services\AdminApi\AdminSession;
use Illuminate\Http\Request;

/**
 * Vendor sign-in with an e-mailed one-time code (docs/API_CONTRACT.md "Before login"): the vendor gives the e-mail, the Admin sends a code,
 * the vendor types it. No password anywhere. /sign-in is for a vendor who opened the invitation link, /login for a returning vendor; they
 * share every step and differ only by the link token that /sign-in sends along. The e-mail the code was asked for is kept in the
 * server-side session, never in a URL, and the e-mail and the code are encrypted in the browser like the old password was.
 */
class AuthController extends Controller
{
    private const NEUTRAL = 'If the address belongs to a vendor account, a sign-in code has been sent to it.';

    /** First sign-in, from the emailed invitation link (the link was resolved by /onboard/{token}). */
    public function create(AdminSession $session)
    {
        if ($session->check()) {
            return redirect()->route('home');
        }

        $link = $session->link();
        if ($link === null) {
            return redirect()->route('login'); // no invitation link opened in this browser session
        }

        return view('sign-in', ['link' => $link, 'pending' => $session->otpRequest(), 'page' => 'sign-in']);
    }

    /** Returning vendors: no invitation link. */
    public function loginForm(Request $request, AdminSession $session)
    {
        if ($session->check()) {
            return redirect()->route('home');
        }

        // only the "Sign in" button of the withdrawal page (?next=withdraw) sends the vendor back there; a fresh visit clears it (the code step reloads this page without the query)
        if ($request->query('next') === 'withdraw') {
            session()->put('dpdp.after_login', true);
        } elseif ($session->otpRequest() === null) {
            session()->forget('dpdp.after_login');
        }

        return view('login', ['pending' => $session->otpRequest(), 'page' => 'login']);
    }

    /** Step 1: ask the Admin to e-mail a code. The answer is the same for every address, so the code step always follows. */
    public function requestCode(Request $request, AdminApiClient $api, AdminSession $session)
    {
        $page = $this->page($request);
        if ($page === null) {
            return redirect()->route('login');
        }

        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254']]);

        return $this->askForCode($data['email'], $page, $api, $session);
    }

    /** "Send the code again": same e-mail, from the session (the Admin allows one code per 60 seconds). */
    public function resendCode(Request $request, AdminApiClient $api, AdminSession $session)
    {
        $page = $this->page($request);
        $pending = $session->otpRequest();
        if ($page === null || $pending === null) {
            return redirect()->route($page ?? 'login');
        }

        return $this->askForCode($pending['email'], $page, $api, $session);
    }

    /** "Use a different e-mail": back to step 1. */
    public function changeEmail(Request $request, AdminSession $session)
    {
        $session->forgetOtpRequest();

        return redirect()->route($this->page($request) ?? 'login');
    }

    /** Step 2: sign in with the code. */
    public function verifyCode(Request $request, AdminApiClient $api, AdminSession $session)
    {
        $page = $this->page($request);
        if ($page === null) {
            return redirect()->route('login');
        }

        $pending = $session->otpRequest();
        if ($pending === null) {
            return redirect()->route($page)->withErrors(['email' => 'Please enter your email to receive a new code.']);
        }

        $data = $request->validate(['otp' => ['required', 'string', 'regex:/^[0-9]{4,10}$/']], ['otp.regex' => 'Enter the numeric code from your email.']);
        $link = $page === 'sign-in' ? $session->link() : null;

        $response = $api->login($pending['email'], $data['otp'], $link['token'] ?? null);

        if ($response->successful() && $session->check()) {
            $session->forgetOtpRequest();

            // a vendor who came from "Withdraw DPDP consent" goes back there; otherwise home (the consent screen comes first when it is due)
            return redirect()->route(session()->pull('dpdp.after_login') ? 'dpdp.withdraw' : 'home');
        }

        if ($page === 'sign-in' && $response->status() === 422) { // code fine, invitation link wrong / for another vendor / replaced
            $session->forgetLink();
            $session->forgetOtpRequest();

            return redirect()->route('link.invalid');
        }

        $message = match ($response->status()) {
            401 => 'The code is not correct or has expired. Request a new code.',
            429 => 'Too many unsuccessful attempts. Please wait 15 minutes and try again.',
            default => 'We could not sign you in right now. Please try again later.',
        };

        return redirect()->route($page)->withErrors(['otp' => $message]);
    }

    public function destroy(Request $request, AdminApiClient $api)
    {
        $api->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have been signed out.');
    }

    private function askForCode(string $email, string $page, AdminApiClient $api, AdminSession $session)
    {
        $link = $page === 'sign-in' ? $session->link() : null;
        $response = $api->requestOtp($email, $link['token'] ?? null);

        if ($response->successful()) {
            $session->rememberOtpRequest($email, (int) $response->json('resend_after', 60), (int) $response->json('expires_in', 600));

            return redirect()->route($page)->with('status', self::NEUTRAL);
        }

        $message = $response->status() === 429
            ? 'Please wait, try again in '.max(1, (int) $response->json('retry_after', 60)).' seconds.'
            : 'We could not send a code right now. Please try again later.';

        return redirect()->route($page)->withInput(['email' => $email])->withErrors([$session->otpRequest() ? 'otp' : 'email' => $message]);
    }

    /** Which of the two sign-in pages a POST belongs to (by route name), or null when the invitation link is missing for /sign-in. */
    private function page(Request $request): ?string
    {
        $page = $request->routeIs('sign-in.*') ? 'sign-in' : 'login';

        return $page === 'sign-in' && app(AdminSession::class)->link() === null ? null : $page;
    }
}
