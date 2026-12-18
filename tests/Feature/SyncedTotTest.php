<?php

use App\Models\ApiLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\TotFixtures as T;

uses(RefreshDatabase::class);

function syncedPage(array $tot, array $form = [], array $extra = [])
{
    T::fake([], T::detail(['tot' => $tot + ['editable' => false], 'form' => $form] + $extra));

    return test()->withSession(T::session())->get('/home');
}

describe('the status bar of a TOT synced to SAP', function () {
    it('replaces the approval stages by "TOT Agreement Completed" and the partner code', function () {
        $html = syncedPage(['status' => 'synced_to_sap', 'status_label' => 'Synced to SAP'], ['vendor_details' => ['vendor_code' => '100045']])->getContent();

        expect($html)->toContain('TOT Agreement Completed')->toContain('Your Partner Code : 100045')
            ->not->toContain('Buyer review')->not->toContain('Vendor details');
    });

    it('keeps the approval stages until the vendor code exists', function () {
        $html = syncedPage(['status' => 'synced_to_sap'], ['vendor_details' => ['vendor_code' => '']])->getContent();

        expect($html)->toContain('Buyer review')->not->toContain('Your Partner Code')->not->toContain('TOT Agreement Completed');
    });

    it('shows nothing new before the sync, even when e-sign is complete', function () {
        $html = syncedPage(['status' => 'esign_completed'], ['vendor_details' => ['vendor_code' => '100045']], ['esign' => ['status' => 'completed']])->getContent();

        expect($html)->toContain('Buyer review')->not->toContain('Your Partner Code')->not->toContain('TOT Agreement Completed');
    });
});

describe('View Signed TOT', function () {
    it('is offered once every signer has signed, and not before', function () {
        expect(syncedPage(['status' => 'esign_completed'])->getContent())->toContain('View Signed TOT');
        expect(syncedPage(['status' => 'synced_to_sap'])->getContent())->toContain('View Signed TOT');
        expect(syncedPage(['status' => 'esign_initiated'])->getContent())->not->toContain('View Signed TOT');
        expect(syncedPage(['status' => 'pending_buyer'])->getContent())->not->toContain('View Signed TOT');
    });

    it('opens a viewer without any save or print route and no TOT id in the URL', function () {
        T::fake([]);
        $html = $this->withSession(T::session())->get('/tot/signed')->assertOk()->getContent();

        expect($html)->toContain('toolbar=0')->toContain('signed-viewer.js')->not->toContain(T::TOT_ID)->not->toContain('download');
    });

    it('passes the PDF on inline, never cached, without a file name, and keeps the file out of api_logs', function () {
        T::fake(['GET tots/'.T::TOT_ID.'/signed-agreement' => Http::response('%PDF-1.4 SECRETPDFBYTES', 200, ['Content-Type' => 'application/pdf'])]);

        $response = $this->withSession(T::session())->get('/tot/signed/file')->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toBe('inline')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->getContent())->toContain('SECRETPDFBYTES')
            ->and(ApiLog::query()->where('url', 'like', '%signed-agreement%')->get()->pluck('response_body')->implode(' '))->not->toContain('SECRETPDFBYTES');
    });

    it('shows a neutral page when the Admin has no signed agreement', function () {
        T::fake(['GET tots/'.T::TOT_ID.'/signed-agreement' => Http::response(['error' => 'not_found'], 404)]);

        $this->withSession(T::session())->get('/tot/signed/file')->assertStatus(404)->assertSee('The signed agreement is not available');
    });

    it('needs a signed-in vendor', function () {
        $this->get('/tot/signed')->assertRedirect(route('login'));
        $this->get('/tot/signed/file')->assertRedirect(route('login'));
    });
});

describe('framing', function () {
    it('lets only the signed PDF be framed, by our own page; every other page stays unframeable', function () {
        T::fake(['GET tots/'.T::TOT_ID.'/signed-agreement' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf'])]);

        $pdf = $this->withSession(T::session())->get('/tot/signed/file');
        expect($pdf->headers->get('X-Frame-Options'))->toBe('SAMEORIGIN')->and($pdf->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'self'");

        $page = $this->withSession(T::session())->get('/tot/signed');
        expect($page->headers->get('X-Frame-Options'))->toBe('DENY')->and($page->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
    });
});
