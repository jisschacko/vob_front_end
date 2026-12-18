<?php

use App\Models\ApiLog;
use App\Services\AdminApi\AdminSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\Rsa;
use Tests\Support\TotFixtures as T;

uses(RefreshDatabase::class);

function dpdpNotice(string $lang = 'en'): array
{
    return [
        'version' => '1.0', 'language' => $lang, 'languages' => [['code' => 'en', 'name' => 'English'], ['code' => 'hi', 'name' => 'हिन्दी']], 'hash' => 'h-'.$lang,
        'title' => $lang === 'hi' ? 'डेटा संरक्षण सूचना' : 'Data protection notice', 'organisation' => 'Lulu Group India',
        'intro' => ['We process vendor data for onboarding.'],
        'data_items' => [['data' => 'Contact e-mail', 'purpose' => 'Sign-in codes and notices']],
        'sections' => [['heading' => 'Your rights', 'body' => ['You may withdraw consent at any time.', 'Signed TOTs keep data until 31 March.']]],
        'grievance_officer' => ['name' => 'G. Officer', 'email' => 'grievance@lulu.test', 'phone' => '+91 90000 00000', 'address' => 'Kochi'],
        'withdrawal' => ['url' => '/dpdp/withdraw', 'outcome' => ['You can no longer sign in.', 'Open TOTs stop.']],
        'labels' => ['language' => 'Language', 'accept' => 'I agree', 'decline' => 'I do not agree', 'grievance_officer' => 'Grievance Officer', 'withdraw_link' => 'Withdraw consent',
            'withdraw_title' => 'Withdraw your consent', 'withdraw_confirm' => 'I understand', 'withdraw_button' => 'Withdraw now', 'request_number' => 'Your request number'],
    ];
}

function consentSession(bool $required = true): array
{
    return ['admin_api.user' => ['id' => 'USERPUBLICID0001', 'name' => 'Acme', 'email' => 'sales@acme.test'], 'admin_api.consent' => ['required' => $required]] + T::session();
}

beforeEach(function () {
    $keys = Rsa::pair();
    config(['admin_api.rsa_public_key_path' => $keys['publicPath']]);
    Cache::flush();
    T::fake([
        'GET dpdp/notice' => function (Request $r) {
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

            return Http::response(dpdpNotice($query['lang'] ?? 'en'));
        },
        'POST vendor/consent' => Http::response(['consent' => ['required' => false, 'notice_version' => '1.0', 'accepted_version' => '1.0'], 'signed_out' => false]),
        'POST vendor/consent/withdraw' => Http::response(['message' => 'Your consent has been withdrawn.', 'request_id' => 'DPDP-20261215-7K3QX9', 'language' => 'en', 'confirmation_email_sent' => true,
            'retained_until' => '2027-03-31', 'signed_out' => true, 'outcome' => ['Account erased.'], 'retained_signed_tots' => [['tot_number' => 5, 'financial_year' => '2026-27', 'retained_until' => '2027-03-31']]]),
    ]);
});

describe('the gate', function () {
    it('keeps a vendor who has not consented on the notice, for pages and for JSON calls', function () {
        $this->withSession(consentSession())->get('/home')->assertRedirect(route('dpdp.notice'));
        $this->get('/tots')->assertRedirect(route('dpdp.notice'));
        $this->postJson('/tot/autosave', ['form' => []])->assertStatus(403)->assertJson(['error' => 'consent_required']);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/tots/'));
    });

    it('lets a vendor who accepted through, and still allows sign-out and the withdrawal', function () {
        $this->withSession(consentSession(false))->get('/home')->assertOk();
        $this->flushSession()->withSession(consentSession())->post('/logout')->assertRedirect(route('login'));
        $this->withSession(consentSession())->get('/dpdp/withdraw')->assertOk();
    });

    it('takes the flag from the login answer', function () {
        T::fake(['POST vendor/login' => Http::response([
            'access_token' => T::TOKEN, 'token_type' => 'Bearer', 'expires_in' => 1800, 'user' => ['id' => 'USERPUBLICID0001', 'name' => 'Acme', 'email' => 'sales@acme.test'],
            'tot' => null, 'tots' => [], 'consent' => ['required' => true, 'notice_version' => '1.0'],
        ])]);

        $this->withSession(['otp.pending' => ['email' => 'sales@acme.test', 'resend_at' => time() + 60, 'expires_at' => time() + 600]])->post('/login', ['otp' => '482915'])->assertRedirect(route('home'));
        expect(app(AdminSession::class)->consentRequired())->toBeTrue();
        $this->get('/home')->assertRedirect(route('dpdp.notice'));
    });

    it('sends the vendor to the notice when the Admin answers 403 consent_required in the middle of a session', function () {
        T::fake(['GET tots/'.T::TOT_ID => Http::response(['error' => 'consent_required', 'notice_version' => '1.1'], 403)]);

        $this->withSession(consentSession(false))->get('/home')->assertRedirect(route('dpdp.notice'));
        expect(app(AdminSession::class)->consentRequired())->toBeTrue();
    });
});

describe('the notice page', function () {
    it('is public, standalone, in English first, with everything the Admin sends', function () {
        $html = $this->get('/dpdp-notice')->assertOk()->getContent();

        expect($html)->toContain('Data protection notice')->toContain('Lulu Group India')->toContain('Contact e-mail')->toContain('Sign-in codes and notices')
            ->toContain('Your rights')->toContain('Signed TOTs keep data until 31 March.')->toContain('grievance@lulu.test')->toContain('Version 1.0')
            ->not->toContain('I agree')->toContain('href="'.route('login').'"');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/dpdp/notice') && ! $r->hasHeader('Authorization') && $r->hasHeader('X-Signature'));
    });

    it('switches language by asking the Admin again, and falls back to English for an unknown one', function () {
        $this->get('/dpdp-notice?lang=hi')->assertOk()->assertSee('डेटा संरक्षण सूचना')->assertSee('lang="hi"', false);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'lang=hi'));

        $this->get('/dpdp-notice?lang=xx')->assertOk()->assertSee('Data protection notice');
        $this->get('/dpdp-notice')->assertSee('href="'.route('dpdp.notice', ['lang' => 'hi']).'"', false);
    });

    it('shows the agree / do not agree buttons only to a vendor who still has to consent', function () {
        $html = $this->withSession(consentSession())->get('/dpdp-notice?lang=hi')->getContent();

        expect($html)->toContain('I agree')->toContain('I do not agree')->toContain('name="language" value="hi"')->toContain('name="notice_version" value="1.0"');
        $this->flushSession()->withSession(consentSession(false))->get('/dpdp-notice')->assertDontSee('I agree');
    });

    it('has the footer links on the landing, sign-in and form pages', function () {
        foreach (['/', '/login'] as $path) {
            $this->get($path)->assertSee(route('dpdp.notice'), false)->assertSee(route('dpdp.withdraw'), false)->assertSee('Withdraw DPDP consent');
        }
        $this->withSession(consentSession(false))->get('/home')->assertSee('Withdraw DPDP consent');
    });
});

describe('accepting and declining', function () {
    it('records the acceptance with the language on screen and the vendor\'s own address and browser, then opens the TOT', function () {
        $this->withSession(consentSession())->withHeader('User-Agent', 'TestBrowser/1.0')->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/dpdp-notice', ['decision' => 'accept', 'language' => 'hi', 'notice_version' => '1.0'])->assertRedirect(route('home'));

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/consent') && $r['notice_version'] === '1.0' && $r['language'] === 'hi' && $r['accepted'] === true
            && $r['client_ip'] === '203.0.113.9' && $r['user_agent'] === 'TestBrowser/1.0' && $r->hasHeader('Authorization'));
        expect(app(AdminSession::class)->consentRequired())->toBeFalse();
        $this->get('/home')->assertOk();
    });

    it('records a refusal, signs the vendor out and says the notice must be accepted', function () {
        T::fake(['POST vendor/consent' => Http::response(['signed_out' => true])]);

        $this->withSession(consentSession())->post('/dpdp-notice', ['decision' => 'decline', 'language' => 'en', 'notice_version' => '1.0'])
            ->assertRedirect(route('dpdp.notice', ['lang' => 'en']))->assertSessionHas('status', 'You need to accept to use the platform.');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/consent') && $r['accepted'] === false);
        expect(app(AdminSession::class)->check())->toBeFalse();
    });

    it('asks the vendor to read the notice again when the version changed (409)', function () {
        T::fake(['POST vendor/consent' => Http::response(['error' => 'notice_changed'], 409), 'GET dpdp/notice' => Http::response(dpdpNotice())]);
        Cache::put('vob.dpdp.notice.en', dpdpNotice(), 600);

        $this->withSession(consentSession())->post('/dpdp-notice', ['decision' => 'accept', 'language' => 'en', 'notice_version' => '0.9'])
            ->assertRedirect(route('dpdp.notice', ['lang' => 'en']))->assertSessionHas('status', 'The notice was updated. Please read it again.');
        expect(Cache::has('vob.dpdp.notice.en'))->toBeFalse();
    });

    it('validates the choice and the language, and needs a signed-in vendor', function () {
        $this->withSession(consentSession())->post('/dpdp-notice', ['decision' => 'maybe', 'language' => 'fr', 'notice_version' => '1.0'])->assertSessionHasErrors(['decision', 'language']);
        $this->flushSession()->post('/dpdp-notice', ['decision' => 'accept', 'language' => 'en', 'notice_version' => '1.0'])->assertRedirect(route('login'));
    });
});

describe('withdrawing consent', function () {
    it('does not send a vendor to the withdrawal page just because it was viewed earlier', function () {
        $this->get('/dpdp/withdraw')->assertOk();
        expect(session('dpdp.after_login'))->toBeNull();

        $this->withSession(['dpdp.after_login' => true])->get('/login')->assertOk(); // a plain visit to the sign-in page clears a stale flag
        expect(session('dpdp.after_login'))->toBeNull();
    });

    it('offers a way back to the Terms of Trade once signed in', function () {
        $this->withSession(consentSession())->get('/dpdp/withdraw')->assertOk()->assertSee('Back to my Terms of Trade');
    });

    it('shows the outcome first and sends a vendor who is not signed in to sign in, then back here', function () {
        $this->get('/dpdp/withdraw')->assertOk()->assertSee('You can no longer sign in.')->assertSee('Open TOTs stop.')->assertDontSee('Withdraw now');
        $this->get('/login?next=withdraw')->assertOk();
        expect(session('dpdp.after_login'))->toBeTrue();

        T::fake(['POST vendor/login' => Http::response([
            'access_token' => T::TOKEN, 'token_type' => 'Bearer', 'expires_in' => 1800, 'user' => ['id' => 'USERPUBLICID0001', 'name' => 'Acme', 'email' => 'sales@acme.test'],
            'tot' => null, 'tots' => [], 'consent' => ['required' => true],
        ])]);
        $this->withSession(['otp.pending' => ['email' => 'sales@acme.test', 'resend_at' => time() + 60, 'expires_at' => time() + 600]])->post('/login', ['otp' => '482915'])
            ->assertRedirect(route('dpdp.withdraw'));
        $this->get('/dpdp/withdraw')->assertOk()->assertSee('Withdraw now'); // reachable although consent is still missing
    });

    it('needs the confirmation box before calling the Admin', function () {
        $this->withSession(consentSession())->post('/dpdp/withdraw', ['language' => 'en'])->assertSessionHasErrors('confirm');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/consent/withdraw'));
    });

    it('withdraws, ends the session, erases VOB\'s own copies and shows the request number once', function () {
        ApiLog::create(['service' => 'admin_api', 'method' => 'GET', 'url' => 'https://admin.test/api/v1/tots/X', 'user_public_id' => 'USERPUBLICID0001', 'response_body' => '{"contacts":[{"email":"sales@acme.test"}]}']);
        ApiLog::create(['service' => 'admin_api', 'method' => 'POST', 'url' => 'https://admin.test/api/v1/vendor/login', 'response_body' => '{"user":{"email":"sales@acme.test"}}']);
        ApiLog::create(['service' => 'admin_api', 'method' => 'GET', 'url' => 'https://admin.test/api/v1/masters', 'response_body' => '{"states":[]}']);

        $response = $this->withSession(consentSession())->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
            ->post('/dpdp/withdraw', ['confirm' => '1', 'language' => 'en']);

        $response->assertRedirect(route('dpdp.withdrawn'));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/vendor/consent/withdraw') && $r['confirm'] === true && $r['language'] === 'en' && $r['client_ip'] === '203.0.113.9');
        expect(app(AdminSession::class)->check())->toBeFalse();
        expect(ApiLog::where('url', 'like', '%masters')->count())->toBe(1);
        expect(ApiLog::where('user_public_id', 'USERPUBLICID0001')->count())->toBe(0);
        expect(ApiLog::where('response_body', 'like', '%sales@acme.test%')->count())->toBe(0);

        $this->get('/dpdp/withdrawn')->assertOk()->assertSee('DPDP-20261215-7K3QX9')->assertSee('Your request number')->assertSee('Account erased.')
            ->assertSee('TOT 5')->assertSee('2027-03-31')->assertSee('confirmation e-mail has been sent');
    });

    it('shows a message instead of a result when the Admin cannot process it, and keeps the session', function () {
        T::fake(['POST vendor/consent/withdraw' => Http::response(['error' => 'x'], 500)]);

        $this->withSession(consentSession())->post('/dpdp/withdraw', ['confirm' => '1', 'language' => 'en'])->assertRedirect(route('dpdp.withdraw', ['lang' => 'en']))
            ->assertSessionHasErrors('confirm');
        expect(app(AdminSession::class)->check())->toBeTrue();
    });

    it('has no result page without a result', function () {
        $this->get('/dpdp/withdrawn')->assertRedirect('/');
    });
});

it('only changes state with POST', function () {
    $this->get('/dpdp-notice')->assertOk();
    $this->put('/dpdp-notice')->assertStatus(405);
    $this->delete('/dpdp/withdraw')->assertStatus(405);
});

it('has a logo header on the notice and withdrawal pages that leads to the sign-in page', function () {
    foreach (['/dpdp-notice', '/dpdp-notice?lang=hi', '/dpdp/withdraw'] as $path) {
        $this->get($path)->assertOk()->assertSee('class="dpdp-header"', false)
            ->assertSee('<a href="'.route('login').'" aria-label="Go to the sign-in page"><img src="', false);
    }
});
