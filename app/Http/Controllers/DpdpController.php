<?php

namespace App\Http\Controllers;

use App\Models\ApiLog;
use App\Services\AdminApi\AdminApiClient;
use App\Services\AdminApi\AdminSession;
use App\Services\AdminApi\AdminApiException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * DPDP consent for vendors (docs/API_CONTRACT.md "DPDP consent"). The notice text, its languages, the consent log and the withdrawal are all
 * the Admin's: VOB only shows the notice as the Admin sends it, passes on the vendor's choice together with the vendor's own IP and browser
 * (VOB is the only caller, so the Admin cannot see them), and removes its own copies of the vendor's data after a withdrawal.
 */
class DpdpController extends Controller
{
    private const LANGUAGES = ['en', 'hi'];

    public function __construct(private readonly AdminApiClient $api, private readonly AdminSession $session) {}

    /** The notice, standalone, in English until the vendor picks another language. Public: also linked from every page's footer. */
    public function notice(Request $request)
    {
        $lang = $this->language($request->query('lang'));

        return view('dpdp.notice', [
            'notice' => $this->fetchNotice($lang),
            'lang' => $lang,
            'signedIn' => $this->session->check(),
            'consentRequired' => $this->session->check() && $this->session->consentRequired(),
        ]);
    }

    /** "I agree" / "I do not agree". */
    public function decide(Request $request)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:accept,decline'],
            'language' => ['required', 'in:'.implode(',', self::LANGUAGES)],
            'notice_version' => ['required', 'string', 'max:20'],
        ]);
        $accepted = $data['decision'] === 'accept';

        $response = $this->api->consent($data['notice_version'], $data['language'], $accepted, (string) $request->ip(), $this->userAgent($request));

        if ($response->status() === 409) { // the notice changed while the vendor was reading
            $this->forgetNotice();

            return redirect()->route('dpdp.notice', ['lang' => $data['language']])->with('status', 'The notice was updated. Please read it again.');
        }

        if ($response->successful() && $accepted) {
            $this->session->markConsentAccepted((array) $response->json('consent', []));

            return redirect()->route('home');
        }

        if ($response->successful()) { // declined: the Admin revoked the token
            $this->session->forget();

            return redirect()->route('dpdp.notice', ['lang' => $data['language']])->with('status', 'You need to accept to use the platform.');
        }

        return redirect()->route('dpdp.notice', ['lang' => $data['language']])->withErrors(['consent' => 'We could not record your choice right now. Please try again.']);
    }

    /** Withdrawal page. Explains the outcome first; the vendor signs in (normal e-mail + code, no consent needed) and confirms. */
    public function withdrawForm(Request $request)
    {
        $lang = $this->language($request->query('lang'));
        $signedIn = $this->session->check();
        if (! $signedIn) {
            session()->put('dpdp.after_login', true); // after the sign-in come straight back here
        }

        return view('dpdp.withdraw', ['notice' => $this->fetchNotice($lang), 'lang' => $lang, 'signedIn' => $signedIn]);
    }

    public function withdraw(Request $request)
    {
        $data = $request->validate([
            'confirm' => ['accepted'],
            'language' => ['required', 'in:'.implode(',', self::LANGUAGES)],
        ], ['confirm.accepted' => 'Please tick the box to confirm.']);

        $user = $this->session->user();
        $response = $this->api->withdraw($data['language'], (string) $request->ip(), $this->userAgent($request));

        if (! $response->successful()) {
            return redirect()->route('dpdp.withdraw', ['lang' => $data['language']])->withErrors(['confirm' => $response->status() === 422
                ? 'Please tick the box to confirm.'
                : 'We could not process your request right now. Please try again later.']);
        }

        $result = (array) $response->json();
        $this->eraseLocalCopies((string) ($user['id'] ?? ''), (string) ($user['email'] ?? ''));

        // end the VOB session and everything cached for this vendor; the confirmation is shown once from a fresh session
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('dpdp.withdrawn', $result + ['language' => $data['language']]);

        return redirect()->route('dpdp.withdrawn');
    }

    public function withdrawn(Request $request)
    {
        $result = session('dpdp.withdrawn');
        if (! is_array($result)) {
            return redirect('/');
        }
        $request->session()->reflash(); // survive a refresh of this page within the same request chain only

        return view('dpdp.withdrawn', ['result' => $result, 'labels' => (array) data_get($this->fetchNotice($this->language($result['language'] ?? 'en')), 'labels', [])]);
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------------

    private function language(mixed $lang): string
    {
        return is_string($lang) && in_array($lang, self::LANGUAGES, true) ? $lang : 'en';
    }

    /** The notice carries no personal data, so it is cached for a few minutes like the masters. @return array<string,mixed> */
    private function fetchNotice(string $lang): array
    {
        return Cache::remember('vob.dpdp.notice.'.$lang, now()->addMinutes((int) config('vob.masters_cache_minutes')), function () use ($lang) {
            $response = $this->api->dpdpNotice($lang);
            if (! $response->successful() || ! is_array($response->json())) {
                throw new AdminApiException('The DPDP notice could not be loaded.');
            }

            return (array) $response->json();
        });
    }

    private function forgetNotice(): void
    {
        foreach (self::LANGUAGES as $lang) {
            Cache::forget('vob.dpdp.notice.'.$lang);
        }
    }

    private function userAgent(Request $request): string
    {
        return Str::limit((string) $request->userAgent(), 500, '');
    }

    /** VOB's own copies of the vendor's data: its API log rows (the Admin's answers carry the contacts) and the sign-in e-mail inside any row. */
    private function eraseLocalCopies(string $userPublicId, string $email): void
    {
        ApiLog::query()->where(function ($q) use ($userPublicId, $email) {
            if ($userPublicId !== '') {
                $q->orWhere('user_public_id', $userPublicId);
            }
            if ($email !== '') {
                $q->orWhere('request_body', 'like', '%'.addcslashes($email, '%_\\').'%')->orWhere('response_body', 'like', '%'.addcslashes($email, '%_\\').'%');
            }
        })->when($userPublicId === '' && $email === '', fn ($q) => $q->whereRaw('1 = 0'))->delete();
    }
}
