<?php

use App\Models\ApiLog;
use App\Services\AdminApi\AdminSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\Rsa;

uses(RefreshDatabase::class);

const LINK = 'ENCRYPTED-LINK-TOKEN-abcdefghij==';
const ACCESS = 'ACCESS-TOKEN-0123456789-0123456789-0123456789-0123456789-abcd';

function resolved(array $over = []): array
{
    return $over + ['valid' => true, 'financial_year' => '2026-27', 'type' => 'new', 'vendor_name' => 'Acme Foods Pvt Ltd', 'email_hint' => 's***@a***.com', 'first_time_login' => true];
}

function loginResponse(): array
{
    return [
        'access_token' => ACCESS, 'token_type' => 'Bearer', 'expires_in' => 1800,
        'user' => ['id' => 'USERPUBLICID0001', 'name' => 'Acme', 'email' => 'sales@acme.test'],
        'tot' => ['id' => 'TOTPUBLICID00001', 'tot_number' => 12, 'financial_year' => '2026-27', 'type' => 'new', 'vendor_name' => 'Acme Foods Pvt Ltd', 'status' => 'pending_vendor', 'status_label' => 'Pending with vendor', 'editable' => true],
    ];
}

function totDetail(): array
{
    return [
        'tot' => ['id' => 'TOTPUBLICID00001', 'financial_year' => '2026-27', 'vendor_name' => 'Acme Foods Pvt Ltd', 'status' => 'pending_vendor', 'status_label' => 'Pending with vendor', 'submitted_at' => '2026-10-20T08:00:00+00:00'],
        'draft_saved_at' => '2026-10-20T05:12:00+00:00',
        'progress' => ['current' => 'vendor', 'steps' => [
            ['key' => 'initiated', 'label' => 'TOT initiated', 'state' => 'done', 'entered_at' => '2026-10-20T09:00:00+00:00'],
            ['key' => 'vendor', 'label' => 'Vendor details & submission', 'state' => 'current', 'entered_at' => null],
            ['key' => 'buyer', 'label' => 'Buyer review', 'state' => 'pending', 'entered_at' => null],
        ]],
        'reviewer_comments' => [['status' => 'pending_vendor', 'comments' => 'Please fix the GST number', 'by' => 'Buyer One', 'at' => '2026-10-21']],
    ];
}

/** A browser session that has opened the link and (optionally) signed in. */
function linkSession(): array
{
    return ['admin_api.link' => ['token' => LINK, 'vendor_name' => 'Acme Foods Pvt Ltd', 'email_hint' => 's***@a***.com', 'financial_year' => '2026-27', 'type' => 'new', 'first_time_login' => true]];
}

/** A vendor who asked for a code (step 1 done). */
function codePending(): array
{
    return ['otp.pending' => ['email' => 'sales@acme.test', 'resend_at' => time() + 60, 'expires_at' => time() + 600]];
}

function signedInSession(): array
{
    return linkSession() + [
        'admin_api.token' => ACCESS,
        'admin_api.user' => ['id' => 'USERPUBLICID0001', 'name' => 'Acme', 'email' => 'sales@acme.test'],
        'admin_api.tot' => loginResponse()['tot'],
    ];
}

/** The fields a call carried inside its encrypted X-Auth-Data header (opened with the test private key). */
function authFields(Request $r, string $privatePem): array
{
    $envelope = json_decode(base64_decode(strtr($r->header('X-Auth-Data')[0], '-_', '+/')), true);
    openssl_private_decrypt(base64_decode($envelope['ek']), $aesKey, $privatePem, OPENSSL_PKCS1_OAEP_PADDING);

    return json_decode(openssl_decrypt(base64_decode($envelope['ct']), 'aes-256-gcm', $aesKey, OPENSSL_RAW_DATA, base64_decode($envelope['iv']), base64_decode($envelope['tag'])), true);
}

beforeEach(function () {
    $this->keys = Rsa::pair();
    config(['admin_api.rsa_public_key_path' => $this->keys['publicPath']]);
});

describe('invitation link', function () {
    it('resolves the token with the Admin, keeps it server-side and moves to sign-in', function () {
        Http::fake(['admin.test/*' => Http::response(resolved())]);

        $this->get('/onboard/'.LINK)->assertRedirect(route('sign-in'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/links/resolve') && $r['token'] === LINK && $r->hasHeader('X-Signature'));
        expect(app(AdminSession::class)->link()['token'])->toBe(LINK);

        $this->get('/sign-in')->assertOk()
            ->assertSee('Acme Foods Pvt Ltd')->assertSee('s***@a***.com')->assertSee('2026-27')
            ->assertSee('Welcome.')->assertSee('one-time code')->assertDontSee('temporary password')->assertDontSee('type="password"', false)
            ->assertDontSee(LINK);
    });

    it('shows the existing-vendor wording when it is not a first login', function () {
        Http::fake(['admin.test/*' => Http::response(resolved(['first_time_login' => false, 'type' => 'renew', 'agreement_no' => '2026113001']))]);

        $this->get('/onboard/'.LINK);
        $this->get('/sign-in')->assertSee('Enter your email and we will send you a one-time code')->assertSee('(renewal)')->assertSee('TOT NO 2026113001')->assertDontSee('Welcome.')->assertDontSee('temporary password');
    });

    it('shows "ask your Lulu contact" for an invalid link', function () {
        Http::fake(['admin.test/*' => Http::response(['valid' => false, 'error' => 'link_invalid'], 422)]);

        $this->get('/onboard/'.LINK)->assertStatus(410)->assertSee('ask your Lulu contact to resend the invitation')->assertSee('newer invitation email');
        expect(app(AdminSession::class)->link())->toBeNull();
    });

    it('shows a neutral page when the Admin rejects the request (404) or is down', function (int $status) {
        Http::fake(['admin.test/*' => Http::response([], $status)]);

        $this->get('/onboard/'.LINK)->assertStatus(503)->assertSee('Temporarily unavailable')->assertDontSee('404');
    })->with([404, 500]);

    it('shows a neutral page when the Admin cannot be reached or is not configured', function () {
        Http::fake(fn () => throw new ConnectionException('boom'));
        $this->get('/onboard/'.LINK)->assertStatus(503)->assertDontSee('boom');

        config(['admin_api.hmac_secret' => null]);
        $this->get('/onboard/'.LINK)->assertStatus(503)->assertDontSee('HMAC');
    });

    it('sends someone without a link back to the landing page', function () {
        $this->get('/sign-in')->assertRedirect(route('login'));
        $this->post('/sign-in/code', ['email' => 'a@b.test'])->assertRedirect(route('login'));
        $this->post('/sign-in', ['otp' => '123456'])->assertRedirect(route('login'));
    });
});

describe('asking for a code', function () {
    it('asks the Admin for a code, always shows the neutral message and moves to the code step', function () {
        Http::fake(['admin.test/*' => Http::response(['message' => 'ok', 'expires_in' => 600, 'resend_after' => 45])]);

        $this->withSession(linkSession())->post('/sign-in/code', ['email' => 'sales@acme.test'])->assertRedirect(route('sign-in'))
            ->assertSessionHas('status', 'If the address belongs to a vendor account, a sign-in code has been sent to it.');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/otp/request') && $r->hasHeader('X-Auth-Data') && $r->hasHeader('X-Signature') && ! $r->hasHeader('Authorization')
            && ! str_contains($r->body(), 'sales@acme.test') && ! str_contains($r->body(), LINK) && ! str_contains($r->url(), LINK));
        expect(app(AdminSession::class)->otpRequest()['email'])->toBe('sales@acme.test')
            ->and(app(AdminSession::class)->otpRequest()['resend_at'] - time())->toBeBetween(40, 45);

        $this->get('/sign-in')->assertOk()->assertSee('s***@acme.test')->assertSee('name="otp"', false)->assertDontSee('sales@acme.test');
    });

    it('sends the invitation token only for the link sign-in, and never for /login', function () {
        Http::fake(['admin.test/*' => Http::response(['message' => 'ok'])]);

        $this->withSession(linkSession())->post('/login/code', ['email' => 'sales@acme.test'])->assertRedirect(route('login'));
        $this->post('/sign-in/code', ['email' => 'sales@acme.test'])->assertRedirect(route('sign-in'));

        $sent = [];
        Http::assertSent(function (Request $r) use (&$sent) {
            $sent[] = authFields($r, $this->keys['privatePem']);

            return true;
        });
        expect($sent)->toHaveCount(2)
            ->and(array_key_exists('link_token', $sent[0]))->toBeFalse()   // /login: no link
            ->and($sent[1]['link_token'])->toBe(LINK);                      // /sign-in: the invitation token
    });

    it('shows a wait message on 429 and a generic one when the Admin refuses or is down', function (int $status, array $body, string $expected) {
        Http::fake(['admin.test/*' => Http::response($body, $status)]);

        $this->withSession(linkSession())->from('/sign-in')->post('/sign-in/code', ['email' => 'sales@acme.test'])
            ->assertRedirect('/sign-in')->assertSessionHasErrors(['email' => $expected]);
        expect(app(AdminSession::class)->otpRequest())->toBeNull();
    })->with([
        'too many requests' => [429, ['error' => 'too_many_attempts', 'retry_after' => 37], 'Please wait, try again in 37 seconds.'],
        'rejected' => [404, [], 'We could not send a code right now. Please try again later.'],
        'down' => [500, [], 'We could not send a code right now. Please try again later.'],
    ]);

    it('validates the e-mail before calling the Admin', function () {
        Http::fake();

        $this->withSession(linkSession())->post('/sign-in/code', ['email' => 'not-an-email'])->assertSessionHasErrors('email');
        Http::assertNothingSent();
    });

    it('sends the code again to the e-mail kept in the session, and can go back to change it', function () {
        Http::fake(['admin.test/*' => Http::response(['message' => 'ok', 'expires_in' => 600, 'resend_after' => 60])]);

        $this->withSession(linkSession() + codePending())->post('/sign-in/resend')->assertRedirect(route('sign-in'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/otp/request'));

        $this->post('/sign-in/change-email')->assertRedirect(route('sign-in'));
        expect(app(AdminSession::class)->otpRequest())->toBeNull();
        $this->get('/sign-in')->assertSee('name="email"', false)->assertDontSee('name="otp"', false);
    });

    it('has no password pages any more', function () {
        foreach (['/password', '/forgot-password', '/reset-password', '/reset-password/'.str_repeat('a', 40)] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/password')->assertStatus(404);
    });
});

describe('sign-in', function () {
    it('signs in with the code, keeps the token out of the browser and goes straight to the home page', function () {
        Http::fake(['admin.test/*' => Http::response(loginResponse())]);

        $response = $this->withSession(linkSession() + codePending())->post('/sign-in', ['otp' => '482915']);

        $response->assertRedirect(route('home'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/login')
            && $r->hasHeader('X-Auth-Data')
            && ! str_contains($r->body(), '482915') && ! str_contains($r->body(), 'sales@acme.test'));

        expect(app(AdminSession::class)->token())->toBe(ACCESS)->and(app(AdminSession::class)->otpRequest())->toBeNull();
        // nothing sensitive is ever sent to the browser
        expect($response->headers->get('Location').json_encode($response->headers->all()))->not->toContain(ACCESS)->not->toContain('482915');
        // ...nor stored in the log
        expect(ApiLog::all()->toJson())->not->toContain(ACCESS)->not->toContain('482915')->not->toContain(LINK);
    });

    it('passes the link token to the Admin inside the encrypted header only', function () {
        Http::fake(['admin.test/*' => Http::response(loginResponse())]);

        $this->withSession(linkSession() + codePending())->post('/sign-in', ['otp' => '482915']);

        Http::assertSent(fn (Request $r) => ! str_contains($r->body(), LINK) && ! str_contains($r->url(), LINK));
    });

    it('shows one generic message for failures and does not echo the code', function (int $status, string $expected) {
        Http::fake(['admin.test/*' => Http::response(['error' => 'x'], $status)]);

        $this->withSession(linkSession() + codePending())->from('/sign-in')
            ->post('/sign-in', ['otp' => '000000'])
            ->assertRedirect('/sign-in')->assertSessionHasErrors(['otp' => $expected])->assertSessionMissing('_old_input.otp');

        expect(app(AdminSession::class)->check())->toBeFalse();
    })->with([
        'wrong, expired or used code' => [401, 'The code is not correct or has expired. Request a new code.'],
        'locked out' => [429, 'Too many unsuccessful attempts. Please wait 15 minutes and try again.'],
        'request rejected' => [404, 'We could not sign you in right now. Please try again later.'],
    ]);

    it('drops the link and says it is invalid when the Admin returns link_invalid', function () {
        Http::fake(['admin.test/*' => Http::response(['error' => 'link_invalid'], 422)]);

        $this->withSession(linkSession() + codePending())->post('/sign-in', ['otp' => '482915'])->assertRedirect(route('link.invalid'));
        expect(app(AdminSession::class)->link())->toBeNull();
    });

    it('validates the code before calling the Admin and needs a code request first', function () {
        Http::fake();

        $this->withSession(linkSession() + codePending())->post('/sign-in', ['otp' => 'abc'])->assertSessionHasErrors('otp');
        $this->flushSession()->withSession(linkSession())->post('/sign-in', ['otp' => '482915'])->assertSessionHasErrors('email');
        Http::assertNothingSent();
    });

    it('leaves account lockout to the Admin: the same e-mail can try more than 5 times, but one IP is limited per minute', function () {
        Http::fake(['admin.test/*' => Http::response(['error' => 'invalid_credentials'], 401)]);

        foreach (range(1, 10) as $i) {
            $this->withSession(linkSession() + codePending())->post('/sign-in', ['otp' => '00000'.($i % 10)])->assertStatus(302);
        }
        $this->withSession(linkSession() + codePending())->post('/sign-in', ['otp' => '000009'])->assertStatus(429)->assertSee('Too many attempts');
        Http::assertSentCount(10);
    });
});

describe('session expiry settings', function () {
    it('ends the session after the configured idle time and keeps the invitation link', function () {
        config(['vob.session_idle_minutes' => 10]);
        Http::fake(['admin.test/*' => Http::response(totDetail())]);

        $this->withSession(signedInSession() + ['admin_api.started_at' => time() - 3600, 'admin_api.last_seen' => time() - 11 * 60])
            ->get('/home')->assertRedirect(route('sign-in'))->assertSessionHas('status', 'Your session has ended. Please sign in again.');

        expect(app(AdminSession::class)->check())->toBeFalse()->and(app(AdminSession::class)->link())->not->toBeNull();
        Http::assertNothingSent();
    });

    it('keeps an active vendor signed in and refreshes the idle clock', function () {
        config(['vob.session_idle_minutes' => 10]);
        Http::fake(['admin.test/*' => Http::response(totDetail())]);

        $this->withSession(signedInSession() + ['admin_api.started_at' => time() - 3600, 'admin_api.last_seen' => time() - 9 * 60])
            ->get('/home')->assertOk();

        expect(time() - session('admin_api.last_seen'))->toBeLessThan(5);
    });

    it('ends the session after the absolute limit even if the vendor is active', function () {
        config(['vob.session_absolute_minutes' => 60]);
        Http::fake();

        $this->withSession(signedInSession() + ['admin_api.started_at' => time() - 61 * 60, 'admin_api.last_seen' => time()])
            ->get('/home')->assertRedirect(route('sign-in'));
    });

    it('stamps both clocks at sign-in', function () {
        Http::fake(['admin.test/*' => Http::response(loginResponse())]);

        $this->withSession(linkSession() + codePending())->post('/sign-in', ['otp' => '482915']);

        expect(time() - session('admin_api.started_at'))->toBeLessThan(5)->and(time() - session('admin_api.last_seen'))->toBeLessThan(5);
    });

    it('has defaults of 30 minutes idle and 8 hours absolute', function () {
        expect(config('vob.session_idle_minutes'))->toBe(30)->and(config('vob.session_absolute_minutes'))->toBe(480);
    });
});

describe('after sign-in', function () {
    it('shows the home page with the tracker, draft time and reviewer comments from the API', function () {
        Http::fake(['admin.test/*' => Http::response(totDetail())]);

        $this->withSession(signedInSession())->get('/home')->assertOk()
            ->assertSee('class="tracker"', false)->assertSee('Vendor Submission', false)
            ->assertSee('Draft saved 20-Oct-2026, 10:42 AM')->assertSee('Pending with vendor')
            ->assertSee('Please fix the GST number')->assertSee('Terms of Trade 2026-27')
            ->assertDontSee(ACCESS);

        Http::assertSent(fn (Request $r) => $r->url() === 'https://admin.test/api/v1/tots/TOTPUBLICID00001' && $r->hasHeader('Authorization', 'Bearer '.ACCESS));
    });

    it('sends the vendor back to sign-in when the Admin session has expired, keeping the link', function () {
        Http::fake(['admin.test/*' => Http::response(['error' => 'unauthenticated'], 401)]);

        $this->withSession(signedInSession())->get('/home')
            ->assertRedirect(route('sign-in'))->assertSessionHas('status', 'Your session has ended. Please sign in again.');

        expect(app(AdminSession::class)->check())->toBeFalse()
            ->and(app(AdminSession::class)->link()['token'])->toBe(LINK);
    });

    it('shows a neutral page if the TOT cannot be loaded', function () {
        Http::fake(['admin.test/*' => Http::response(['error' => 'x'], 404)]);

        $this->withSession(signedInSession())->get('/home')->assertStatus(503);
    });

    it('signs out: ends the Admin session and wipes the browser session', function () {
        Http::fake(['admin.test/*' => Http::response(['message' => 'bye'])]);

        $this->withSession(signedInSession())->post('/logout')->assertRedirect(route('login'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/logout') && $r->hasHeader('Authorization', 'Bearer '.ACCESS));
        expect(app(AdminSession::class)->check())->toBeFalse()->and(app(AdminSession::class)->link())->toBeNull();
        $this->get('/home')->assertRedirect(route('login'));
    });

    it('still signs out locally when the Admin is unreachable', function () {
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->withSession(signedInSession())->post('/logout')->assertRedirect(route('login'));
        expect(app(AdminSession::class)->check())->toBeFalse();
    });

    it('never puts ids, emails or tokens in a URL', function () {
        Http::fake(['admin.test/*' => Http::response(totDetail())]);

        $html = $this->withSession(signedInSession())->get('/home')->getContent();

        expect($html)->not->toContain('TOTPUBLICID00001')->not->toContain('sales@acme.test')->not->toContain('USERPUBLICID0001');
    });
});

it('uses POST for every browser action that changes state (no PUT, PATCH or DELETE routes)', function () {
    $stateChanging = collect(app('router')->getRoutes()->getRoutes())
        ->flatMap(fn ($route) => collect($route->methods())->reject(fn ($m) => in_array($m, ['GET', 'HEAD']))->map(fn ($m) => $m.' '.$route->uri()))
        ->values()->all();

    expect($stateChanging)->each->toStartWith('POST ');
});
