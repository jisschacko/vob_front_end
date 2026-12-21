<?php

namespace App\Services\AdminApi;

/**
 * The vendor's Admin API session, kept in the server-side Laravel session only. The access token never reaches the browser
 * (the session cookie carries just the session id).
 */
class AdminSession
{
    private const TOKEN = 'admin_api.token';

    private const USER = 'admin_api.user';

    private const TOT = 'admin_api.tot';

    private const LINK = 'admin_api.link';

    private const TOTS = 'admin_api.tots';

    private const CONSENT = 'admin_api.consent';

    private const STARTED = 'admin_api.started_at';

    private const SEEN = 'admin_api.last_seen';

    /** Store the login response. The session id is regenerated to prevent session fixation. */
    public function start(array $login): void
    {
        session()->regenerate();
        session()->put(self::TOKEN, (string) $login['access_token']);
        session()->put(self::USER, $login['user'] ?? []);
        session()->put(self::TOT, $login['tot'] ?? null);
        session()->put(self::TOTS, array_values((array) ($login['tots'] ?? [])));
        session()->put(self::CONSENT, (array) ($login['consent'] ?? ['required' => false]));
        session()->put(self::STARTED, time());
        session()->put(self::SEEN, time());
    }

    /** True when the vendor has been idle too long or has been signed in longer than the absolute limit (config/vob.php). */
    public function expired(): bool
    {
        $idle = (int) config('vob.session_idle_minutes') * 60;
        $absolute = (int) config('vob.session_absolute_minutes') * 60;
        $now = time();

        return ($idle > 0 && $now - (int) session(self::SEEN, $now) > $idle)
            || ($absolute > 0 && $now - (int) session(self::STARTED, $now) > $absolute);
    }

    /** Record activity (called on every signed-in request). */
    public function touch(): void
    {
        session()->put(self::SEEN, time());
    }

    public function token(): ?string
    {
        $token = session(self::TOKEN);

        return is_string($token) && $token !== '' ? $token : null;
    }

    public function check(): bool
    {
        return $this->token() !== null;
    }

    /** @return array<string,mixed> id, name, email */
    public function user(): array
    {
        return session(self::USER, []);
    }

    public function userPublicId(): ?string
    {
        return $this->user()['id'] ?? null;
    }

    // ---- DPDP consent: the login answer says whether the vendor still has to accept the notice (the Admin enforces it as well) ---------

    public function consentRequired(): bool
    {
        return (bool) data_get(session(self::CONSENT), 'required', false);
    }

    /** @param array<string,mixed> $consent the Admin's consent object */
    public function markConsentAccepted(array $consent): void
    {
        session()->put(self::CONSENT, $consent + ['required' => false]);
        session()->put(self::CONSENT.'.required', false);
    }

    /** The Admin answered 403 consent_required (a new notice version in the middle of a session, or a skipped screen). */
    public function requireConsent(): void
    {
        session()->put(self::CONSENT.'.required', true);
    }

    // ---- Sign-in code step: which e-mail a code was asked for (server-side only, never in a URL) ------------------------------

    private const OTP = 'otp.pending';

    /** @param  int  $resendAfter  seconds until another code may be requested (from the Admin's answer) */
    public function rememberOtpRequest(string $email, int $resendAfter, int $expiresIn): void
    {
        session()->put(self::OTP, [
            'email' => $email,
            'resend_at' => time() + max(0, $resendAfter),
            'expires_at' => time() + max(0, $expiresIn),
        ]);
    }

    /** @return array{email:string,resend_at:int,expires_at:int}|null */
    public function otpRequest(): ?array
    {
        $pending = session(self::OTP);

        return is_array($pending) && isset($pending['email']) ? $pending : null;
    }

    public function forgetOtpRequest(): void
    {
        session()->forget(self::OTP);
    }

    /** @return list<array<string,mixed>> every TOT of the vendor (login answer / GET /tots), newest first */
    public function tots(): array
    {
        return array_values((array) session(self::TOTS, []));
    }

    /** @param list<array<string,mixed>> $tots */
    public function rememberTots(array $tots): void
    {
        session()->put(self::TOTS, array_values($tots));
    }

    /**
     * Work on one of the vendor's TOTs. The browser only ever names it by its position in the list (never by id).
     *
     * @return array<string,mixed>|null the chosen TOT, or null when there is no such position
     */
    public function selectTot(int $index): ?array
    {
        $tot = $this->tots()[$index] ?? null;
        if (! is_array($tot) || ! isset($tot['id'])) {
            return null;
        }

        session()->put(self::TOT, $tot);
        session()->forget(['tot.locked', 'cashfree.pending', self::CHECKS]); // belonged to the previous TOT

        return $tot;
    }

    /** Where a signed-out vendor goes: back to the invitation sign-in when they came by link, otherwise the login page. */
    public function loginRoute(): string
    {
        return $this->link() !== null ? 'sign-in' : 'login';
    }

    /** @return array<string,mixed>|null the TOT behind the invitation link used to sign in */
    public function tot(): ?array
    {
        return session(self::TOT);
    }

    /**
     * Remember the resolved invitation link (kept server-side so the token leaves the URL right after /onboard/{token}).
     *
     * @param  array<string,mixed>  $resolved  the links/resolve response
     */
    public function rememberLink(string $token, array $resolved): void
    {
        session()->put(self::LINK, [
            'token' => $token,
            'vendor_name' => $resolved['vendor_name'] ?? null,
            'email_hint' => $resolved['email_hint'] ?? null,
            'agreement_no' => $resolved['agreement_no'] ?? null,
            'region' => $resolved['region'] ?? null,
            'financial_year' => $resolved['financial_year'] ?? null,
            'type' => $resolved['type'] ?? null,
            'first_time_login' => (bool) ($resolved['first_time_login'] ?? false),
        ]);
    }

    /** @return array<string,mixed>|null */
    public function link(): ?array
    {
        return session(self::LINK);
    }

    public function forgetLink(): void
    {
        session()->forget(self::LINK);
    }

    /** Cashfree answers for values the vendor typed (PAN, GSTIN, IFSC, bank), kept per sign-in so a value is checked only once. */
    private const CHECKS = 'verify.cache';

    /** @return array<string,mixed>|null */
    public function cached(string $key): ?array
    {
        $found = session(self::CHECKS.'.'.$key);

        return is_array($found) ? $found : null;
    }

    /** @param  array<string,mixed>  $answer */
    public function remember(string $key, array $answer): void
    {
        session()->put(self::CHECKS.'.'.$key, $answer);
    }

    /** Drop the token and vendor data (logout, 401, expiry). */
    public function forget(): void
    {
        session()->forget([self::TOKEN, self::USER, self::TOT, self::TOTS, self::STARTED, self::SEEN, self::CHECKS, self::OTP, self::CONSENT]);
        session()->regenerate();
    }
}
