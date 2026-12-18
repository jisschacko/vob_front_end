<?php

namespace App\Services\AdminApi;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The only way VOB talks to the Admin Panel API (docs/API_CONTRACT.md).
 *
 * - every call carries the HMAC headers (fresh timestamp + nonce per attempt);
 * - the OTP request and login send the e-mail and the code only in the encrypted X-Auth-Data header and a random decoy JSON body;
 * - after login the Bearer token is read from the server-side session, never exposed to the browser;
 * - every attempt and its response is written to api_logs (redacted).
 *
 * Non-2xx answers are returned as-is for the caller to interpret, except a 401 on a Bearer call, which ends the session.
 */
class AdminApiClient
{
    private const IDEMPOTENT = ['GET', 'PUT', 'DELETE'];

    public function __construct(
        private readonly RequestSigner $signer,
        private readonly CredentialEnvelope $envelope,
        private readonly ApiLogger $logger,
        private readonly AdminSession $session,
    ) {}

    // ---- Before login (signature only) -------------------------------------------------------------------------------

    /** POST /links/resolve with the token from the invitation URL. */
    public function resolveLink(string $linkToken): Response
    {
        return $this->send('POST', 'links/resolve', ['token' => $linkToken], bearer: false);
    }

    /**
     * POST /vendor/otp/request. The e-mail (and the invitation token, when the vendor came by link) go only in X-Auth-Data.
     * The answer is the same neutral 200 for every address; a 429 carries retry_after.
     */
    public function requestOtp(string $email, ?string $linkToken = null): Response
    {
        $fields = ['email' => $email];
        if ($linkToken !== null && $linkToken !== '') {
            $fields['link_token'] = $linkToken;
        }

        return $this->send('POST', 'vendor/otp/request', $this->decoyBody(), bearer: false, authData: $this->envelope->encrypt($fields));
    }

    /**
     * POST /vendor/login with the e-mailed one-time code. On 200 the token and user are stored in the server-side session.
     * A 401 here means a wrong / expired / used code (or anything else), so it is returned, not thrown.
     */
    public function login(string $email, string $otp, ?string $linkToken = null): Response
    {
        $fields = ['email' => $email, 'otp' => $otp];
        if ($linkToken !== null && $linkToken !== '') {
            $fields['link_token'] = $linkToken;
        }

        $response = $this->send('POST', 'vendor/login', $this->decoyBody(), bearer: false, authData: $this->envelope->encrypt($fields));

        if ($response->successful() && is_string($response->json('access_token'))) {
            $this->session->start($response->json());
        }

        return $response;
    }

    /** GET /dpdp/notice (before login, signature only). The text, languages and labels are the Admin's; VOB shows them as they are. */
    public function dpdpNotice(string $language = 'en'): Response
    {
        return $this->send('GET', 'dpdp/notice', null, bearer: false, query: ['lang' => $language]);
    }

    // ---- After login (signature + Bearer) ----------------------------------------------------------------------------

    /** POST /vendor/consent: accept or decline the DPDP notice. client_ip / user_agent are the vendor's own (VOB is the only caller the Admin sees). */
    public function consent(string $noticeVersion, string $language, bool $accepted, string $clientIp, string $userAgent): Response
    {
        return $this->send('POST', 'vendor/consent', [
            'notice_version' => $noticeVersion, 'language' => $language, 'accepted' => $accepted, 'client_ip' => $clientIp, 'user_agent' => $userAgent,
        ]);
    }

    /** POST /vendor/consent/withdraw (works even when consent is missing). */
    public function withdraw(string $language, string $clientIp, string $userAgent): Response
    {
        return $this->send('POST', 'vendor/consent/withdraw', ['confirm' => true, 'language' => $language, 'client_ip' => $clientIp, 'user_agent' => $userAgent]);
    }
    /** POST /vendor/logout, then forget the token even if Admin was unreachable. */
    public function logout(): void
    {
        try {
            if ($this->session->check()) {
                $this->send('POST', 'vendor/logout', []);
            }
        } catch (AdminApiException) {
            // the local session is cleared below either way
        } finally {
            $this->session->forget();
        }
    }

    /** @param array<string,scalar|null> $query */
    public function get(string $path, array $query = []): Response
    {
        return $this->send('GET', $path, null, query: $query);
    }

    /** @param array<string,mixed> $data */
    public function post(string $path, array $data = []): Response
    {
        return $this->send('POST', $path, $data);
    }

    /** @param array<string,mixed> $data */
    public function put(string $path, array $data = []): Response
    {
        return $this->send('PUT', $path, $data);
    }

    public function delete(string $path): Response
    {
        return $this->send('DELETE', $path, null);
    }

    // ---- Internals ---------------------------------------------------------------------------------------------------

    /**
     * @param  array<string,mixed>|null  $body
     * @param  array<string,scalar|null>  $query
     */
    private function send(string $method, string $path, ?array $body, bool $bearer = true, ?string $authData = null, array $query = []): Response
    {
        $baseUrl = config('admin_api.base_url');
        if (blank($baseUrl)) {
            throw new AdminApiNotConfiguredException('ADMIN_API_BASE_URL is not configured.');
        }

        $token = null;
        if ($bearer) {
            $token = $this->session->token();
            if ($token === null) {
                throw new AdminApiUnauthenticatedException('No active Admin API session.');
            }
        }

        $url = rtrim($baseUrl, '/').'/'.ltrim($path, '/');
        $signedPath = parse_url($url, PHP_URL_PATH) ?: '/';
        $method = strtoupper($method);
        $rawBody = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sendUrl = $query === [] ? $url : $url.'?'.http_build_query($query);

        $attempts = in_array($method, self::IDEMPOTENT, true) ? 1 + max(0, (int) config('admin_api.retries')) : 1;
        $lastException = null;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            // Fresh timestamp + nonce every attempt: the Admin accepts a nonce only once.
            $headers = ['Accept' => 'application/json'] + $this->signer->headers($method, $signedPath, $rawBody);
            if ($token !== null) {
                $headers['Authorization'] = 'Bearer '.$token;
            }
            if ($authData !== null) {
                $headers['X-Auth-Data'] = $authData;
            }

            $started = hrtime(true);
            try {
                $response = Http::withHeaders($headers)
                    ->withBody($rawBody, 'application/json')
                    ->timeout((int) config('admin_api.timeout'))
                    ->connectTimeout((int) config('admin_api.connect_timeout'))
                    ->send($method, $sendUrl);
            } catch (ConnectionException $e) {
                $this->log($method, $url, $headers, $rawBody, null, null, $started, 'Connection failed: '.$e->getMessage());
                $lastException = $e;
                $this->pause($attempt, $attempts);

                continue;
            }

            $this->log($method, $url, $headers, $rawBody, $response->status(), $this->loggableBody($response), $started);

            if ($response->serverError() && $attempt < $attempts) {
                $this->pause($attempt, $attempts);

                continue;
            }

            if ($bearer && $response->status() === 401) {
                $this->session->forget();

                throw new AdminApiUnauthenticatedException('The Admin API session has expired.');
            }

            if ($bearer && $response->status() === 403 && $response->json('error') === 'consent_required') {
                $this->session->requireConsent();

                throw new AdminApiConsentRequiredException('The DPDP notice has not been accepted.');
            }

            return $response;
        }

        throw new AdminApiUnavailableException('The Admin API could not be reached.', 0, $lastException);
    }

    /** A file (the signed agreement PDF) is never written to api_logs: only its type and size. */
    private function loggableBody(Response $response): string
    {
        $type = strtolower((string) $response->header('Content-Type'));

        return $type === '' || str_contains($type, 'json') || str_contains($type, 'text') ? $response->body() : '[file '.$type.', '.strlen($response->body()).' bytes]';
    }

    /** Random fields the Admin ignores; the real credentials travel only in X-Auth-Data. */
    private function decoyBody(): array
    {
        return [
            'username' => bin2hex(random_bytes(8)),
            'password' => bin2hex(random_bytes(12)),
        ];
    }

    private function pause(int $attempt, int $attempts): void
    {
        $ms = (int) config('admin_api.retry_sleep_ms');
        if ($attempt < $attempts && $ms > 0) {
            usleep($ms * 1000 * $attempt);
        }
    }

    /** @param array<string,string> $headers */
    private function log(string $method, string $url, array $headers, string $body, ?int $status, ?string $responseBody, int|float $started, ?string $error = null): void
    {
        $this->logger->record(
            service: 'admin_api',
            method: $method,
            url: $url,
            requestHeaders: $headers,
            requestBody: $body,
            status: $status,
            responseBody: $responseBody,
            durationMs: (int) ((hrtime(true) - $started) / 1e6),
            userPublicId: $this->session->userPublicId(),
            error: $error,
        );
    }
}
