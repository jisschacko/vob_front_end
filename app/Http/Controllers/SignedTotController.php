<?php

namespace App\Http\Controllers;

use App\Services\AdminApi\AdminApiClient;
use App\Services\AdminApi\AdminSession;
use Symfony\Component\HttpFoundation\Response;

/**
 * "View Signed TOT": the vendor reads the signed agreement, nothing more. The Admin streams the PDF (docs/ADMIN_PANEL_CHANGES.md 23);
 * VOB passes it on inline (no file name, no attachment, never cached) inside a viewer page that hides the browser's save / print tools.
 * No TOT id appears in a URL: the TOT is the one chosen in the session.
 */
class SignedTotController extends Controller
{
    public function __construct(
        private readonly AdminApiClient $api,
        private readonly AdminSession $session,
    ) {}

    public function show()
    {
        if ($this->session->tot() === null) {
            return redirect()->route('home');
        }

        return view('tot.signed', [
            'viewerName' => $this->session->user()['name'] ?? $this->session->user()['email'] ?? '',
            'viewedAt' => now(config('vob.display_timezone'))->format('d-M-Y, h:i A'),
        ]);
    }

    public function file(): Response
    {
        $tot = $this->session->tot();
        if ($tot === null) {
            return response('', 404);
        }

        $response = $this->api->get('tots/'.$tot['id'].'/signed-agreement');
        if (! $response->successful() || ! str_contains(strtolower((string) $response->header('Content-Type')), 'pdf')) {
            return response()->view('errors.signed-unavailable', [], $response->status() === 404 ? 404 : 503);
        }

        return response($response->body(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0, private',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, noarchive',
        ]);
    }
}
