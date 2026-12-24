<?php

use App\Models\ApiLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\TotFixtures as T;

uses(RefreshDatabase::class);

function page(?array $detail = null)
{
    T::fake([], $detail);

    return test()->withSession(T::session())->get('/home');
}

describe('the form page', function () {
    it('renders the reference form from the API data: values, masters, tracker, clauses', function () {
        $html = page()->assertOk()->getContent();

        expect($html)
            ->toContain('Business Development Agreement')
            ->toContain('value="" ') // sanity: inputs render
            ->toContain('Acme Foods Pvt Ltd')                         // vendor name value
            ->toContain('Draft saved 20-Oct-2026, 10:42 AM')
            ->toContain('class="tracker"')->toContain('Vendor Submission')
            ->toContain('Terms of Trade 2026-27')
            ->toContain('Kerala')->toContain('Karnataka')               // /masters states
            ->toContain('Merchandise Vendor')                           // vendor accounting groups
            ->toContain('Gro- Food')->toContain('Toys')                 // categories from masters
            ->toContain('End Cap')->toContain('Pallett')                // deliverable assets from masters
            ->toContain('1. Supply &amp; Invoicing')->toContain('14. Governing Law')  // legal clauses
            ->toContain('L01')->toContain('L02')->toContain('L03')->toContain('V01') // e-sign anchors
            ->toContain('Annexure A')->toContain('Annexure B')
            ->toContain('Status:')->toContain('Pending with vendor');
    });

    it('greys out the locked fields and shows them as (Filled by Lulu)', function () {
        $html = page()->getContent();

        // company code chips (read-only) and the three locked selects/fields are disabled, others are not
        expect($html)->toContain('chip-code">9000')->toContain('chip-code">9001')->toContain('title="9000 - Lulu Regional Office (Kochi)"');

        // Purchase Organization is now a read-only list of codes (form.purchase_orgs), like Company Code
        expect($html)->toContain('id="f-purchase-orgs"')->toContain('chip-code">9000')->toContain('Purchase Organization');

        foreach (['f-vendor-details-vendor-accounting-group', 'f-payment-terms-reconciliation-type'] as $id) {
            expect($html)->toMatch('/<select[^>]*id="'.$id.'"[^>]*disabled/');
        }
        expect($html)->not->toMatch('/id="f-vendor-details-vendor-name"[^>]*disabled/')
            ->and(substr_count($html, '(Filled by Lulu)'))->toBeGreaterThanOrEqual(4);
    });

    it('keeps the buyer-only fields disabled even when the API sends no locked_fields (TOT returned to the vendor)', function () {
        $detail = T::detail();
        $detail['locked_fields'] = [];
        $html = page($detail)->getContent();

        foreach (['f-vendor-details-vendor-accounting-group', 'f-payment-terms-reconciliation-type'] as $id) {
            expect($html)->toMatch('/<select[^>]*id="'.$id.'"[^>]*disabled/');
        }
        foreach (['f-vendor-details-agreement-no', 'f-vendor-details-vendor-code'] as $id) {
            expect($html)->toMatch('/<(?:input|textarea)[^>]*id="'.$id.'"[^>]*disabled/');
        }
        expect($html)->toMatch('/class="chip-box disabled" id="f-company-codes"/')
            ->toMatch('/class="chip-box disabled" id="f-purchase-orgs"/')
            ->not->toMatch('/id="f-vendor-details-vendor-name"[^>]*disabled/');
    });

    it('lists states for Scope Type State, regions for Regional and nothing for PAN India in the scope select', function () {
        $select = function (string $scope) {
            $html = page(T::detail(['form' => ['vendor_details' => ['scope_type' => $scope, 'scope_state' => '']]]))->getContent();
            preg_match('/<select[^>]*id="f-vendor-details-scope-state"[^>]*>(.*?)<\/select>/s', $html, $m);

            return [$m[1] ?? '', $html];
        };

        [$state, $html] = $select('State');
        expect($state)->toContain('>Kerala<')->toContain('>Karnataka<')->not->toContain('>South<');
        expect($html)->toContain('data-scope-state')->toContain('data-scope-type')
            ->toContain('State / Region');

        [$regional] = $select('Regional');
        expect($regional)->toContain('>South<')->not->toContain('>Kerala<');

        [$panIndia] = $select('PAN India');
        expect($panIndia)->not->toContain('>South<')->not->toContain('>Kerala<');
    });

    it('has a SKU Data button on the Margin & Rebate header that opens a popup with 8 rows, typed article and description', function () {
        $html = page()->getContent();

        expect($html)->toMatch('/<div class="card-header has-action"[^>]*>\s*<span>Margin &amp; Rebate<\/span>\s*<button type="button" class="sku-open" data-sku-open[^>]*>SKU Data<\/button>/')
            ->toContain('id="sku-dialog"')->toContain('data-rows="8"')->toContain('<th>Article</th><th>Description</th><th>Front End Margin</th><th>Back End Margin</th>')
            ->toContain('data-sku-add')->toContain('data-sku-cancel')->toContain('data-sku-confirm')->toContain('+ Add more')->toContain('Add these to Margin &amp; Rebate?')
            ->toContain('js/sku-data.js');
        // no auto-complete, no article list
        expect(file_get_contents(public_path('js/sku-data.js')))->not->toContain('combobox')->not->toContain('articles')
            ->and(config('sku.articles'))->toBeNull()->and(config('sku.popup_rows'))->toBe(8);
        // only the Margin & Rebate card gets it, and the popup's inputs are never posted (they have no name)
        expect(substr_count($html, 'data-sku-open'))->toBe(1);
        preg_match('/<dialog id="sku-dialog".*?<\/dialog>/s', $html, $m);
        expect($m[0] ?? '')->not->toContain('name="');
    });

    it('shows Material Category, Brand, Article and its description as separate columns of a margin row', function () {
        $html = page()->getContent();

        expect($html)->toContain('>Material Category</th>')->toContain('>Brand</th>')->toContain('>Article Description</th>')->toContain('>Front End Margin</th>')->toContain('>Back End Margin</th>')
            ->toContain('name="form[margins][0][material_category]"')->toContain('name="form[margins][0][brand]"')
            ->toContain('name="form[margins][0][article]"')->toContain('name="form[margins][0][article_description]"')
            ->not->toContain('material_category_brand');
    });

    it('opens Margin & Rebate on Material Category with radio buttons, and no SKU Data button', function () {
        $html = page()->getContent();

        expect($html)->toMatch('/<input type="radio" name="ui_margin_mode" value="material_category"[^>]*checked/')
            ->toMatch('/<input type="radio" name="ui_margin_mode" value="brand"(?![^>]*checked)/')
            ->toMatch('/<input type="radio" name="ui_margin_mode" value="article"(?![^>]*checked)/')
            ->toContain('data-margin-mode="material_category"')->toMatch('/class="sku-open" data-sku-open\s+hidden/');
    });

    it('opens on the kind a saved TOT uses, and shows SKU Data for Article', function () {
        $brand = page(T::detail(['form' => ['margins' => [['brand' => 'Parle', 'front_end_margin' => '5']]]]))->getContent();
        expect($brand)->toContain('data-margin-mode="brand"')->toMatch('/value="brand"[^>]*checked/')->toMatch('/data-sku-open\s+hidden/');

        $article = page(T::detail(['form' => ['margins' => [['article' => '2592106', 'article_description' => 'Phone', 'front_end_margin' => '5']]]]))->getContent();
        expect($article)->toContain('data-margin-mode="article"')->toMatch('/value="article"[^>]*checked/')->not->toMatch('/data-sku-open\s+hidden/');
    });

    it('has the script that shows one kind of column at a time', function () {
        $js = file_get_contents(public_path('js/tot-form.js'));

        expect($js)->toContain('ui_margin_mode')->toContain("data-margin-mode")->toContain('removes the values already entered');
        expect(file_get_contents(public_path('css/tot.css')))->toContain('table[data-margin-mode="brand"] .col-brand');
    });

    it('sends the three margin columns and the description in the draft', function () {
        $payload = (new \App\Services\Tot\TotFormMapper)->payload(['margins' => [['material_category' => '', 'brand' => 'Parle', 'article' => '', 'article_description' => '', 'front_end_margin' => '5', 'back_end_margin' => '1']]], [], [], []);

        expect($payload['form']['margins'][0])->toMatchArray(['brand' => 'Parle', 'front_end_margin' => '5'])->toHaveKeys(['material_category', 'article', 'article_description'])
            ->not->toHaveKey('material_category_brand');
    });

    it('shows the one-of-three error from the Admin under the row', function () {
        $msg = 'Enter only one of Material Category, Brand or Article for each row.';
        T::fake(['PUT tots/'.T::TOT_ID.'/draft' => Http::response(['message' => 'x', 'errors' => ['margins.0.material_category' => [$msg]]], 422)]);
        $this->withSession(T::session())->get('/home');

        $this->postJson('/tot/autosave', ['form' => ['margins' => [['material_category' => 'A', 'brand' => 'B']]]])
            ->assertStatus(422)->assertJson(['errors' => ['margins.0.material_category' => $msg]]);
    });
    it('offers no SKU Data button when the TOT can no longer be edited', function () {
        $html = page(T::detail(['tot' => ['editable' => false, 'status' => 'pending_buyer', 'status_label' => 'Pending with buyer']]))->getContent();

        expect($html)->not->toContain('data-sku-open')->not->toContain('id="sku-dialog"');
    });

    it('puts the chosen articles into the margin table without a page reload (script contract)', function () {
        $js = file_get_contents(public_path('js/sku-data.js'));

        expect($js)->toContain('showModal')->toContain('form[margins][')->toContain('article_description')
            ->toContain('data-sku-confirm-yes')->not->toContain('location.reload')->toContain('Enter at least one article.');
    });

    it('disables the State / Region select for PAN India only', function () {
        $tag = function (string $scope) {
            $html = page(T::detail(['form' => ['vendor_details' => ['scope_type' => $scope, 'scope_state' => '']]]))->getContent();
            preg_match('/<select[^>]*id="f-vendor-details-scope-state"[^>]*>/', $html, $m);

            return $m[0] ?? '';
        };

        expect($tag('PAN India'))->toContain('disabled')
            ->and($tag('State'))->not->toContain('disabled')
            ->and($tag('Regional'))->not->toContain('disabled');

        $js = file_get_contents(public_path('js/tot-form.js'));
        expect($js)->toContain("scopeType.value === 'PAN India'");
    });

    it('keeps the reviewer comments open on every page load, even if the browser restores a collapsed one', function () {
        $html = page(T::detail(['tot' => ['submitted_at' => '2026-10-21T05:00:00+00:00'], 'reviewer_comments' => [['status' => 'pending_vendor', 'comments' => 'Fix it', 'by' => 'Buyer', 'at' => '2026-10-21']]]))->getContent();

        expect($html)->toMatch('/<details class="card comments-card" open>/')
            ->and(file_get_contents(public_path('js/tot-form.js')))->toContain('details.comments-card')->toContain('pageshow');
    });

    it('carries both lists to the script so the choices follow the Scope Type', function () {
        $html = page()->getContent();

        expect($html)->toMatch('/data-scope-options="[^"]*Kerala[^"]*South/')
            ->and(file_get_contents(public_path('js/tot-form.js')))->toContain('data-scope-type');
    });

    it('puts asterisks only on the fields the API lists as required', function () {
        $html = page()->getContent();

        expect($html)->toMatch('/for="f-vendor-details-vendor-name">Vendor Name\s*<span class="req"/')
            ->and($html)->not->toMatch('/for="f-vendor-details-agreement-no">Vendor Agreement No\s*<span class="req"/')
            ->and($html)->toMatch('/for="f-contacts-sales-phone">Sales Contact No\s*<span class="req"/')
            ->and($html)->toContain('Select one of the six payment term fields');
    });

    it('hides the GST number asterisk for GST Unregistered vendors', function () {
        $html = page(T::detail(['form' => ['vendor_details' => ['gst_type' => 'GST Unregistered']]]))->getContent();

        expect($html)->toMatch('/id="gst-regn-req"\s+hidden/');
    });

    it('shows required documents with a mark, depending on GST / MSME type', function () {
        $html = page()->getContent(); // GST Registered, no MSME type

        expect($html)->toMatch('/PAN Certificate<span class="req">/')
            ->and($html)->toMatch('/GST Certificate<span class="req"\s+id="gst-cert-req"\s*>/')
            ->and($html)->not->toMatch('/MSME Certificate<span class="req">/')
            ->and($html)->toContain('Uploaded: pan.pdf (2 KB)');
    });

    it('pre-selects stored categories, outlets, margins, deliverables and rebate lines', function () {
        $html = page()->getContent();

        expect($html)->toMatch('/id="cat-food"[^>]*>\s*<option value=""><\/option>\s*<option value="Yes" selected/')
            ->and($html)->toContain('name="form[outlets][0][state]"')->toContain('name="form[outlets][1][state]"') // + one blank row
            ->and($html)->toContain('Biscuits')
            ->and($html)->toContain('name="form[deliverables][end_cap][numbers]"')
            ->and($html)->toContain('name="form[rebate_lines][rebate:fixed_rebate][on_invoice]"')
            ->and($html)->toMatch('/name="form\[rebate_lines\]\[rebate:fixed_rebate\]\[on_invoice\]"[^>]*value="2.5"/')
            ->and($html)->toMatch('/name="form\[payment_terms\]\[apply_15_day_rule\]".*?<option value="Yes" selected/s');
    });

    it('shows one Invoice Frequency dropdown (codes) instead of Monthly / Quarterly / Yearly columns', function () {
        $html = page(T::detail(['form' => ['rebate_lines' => [['group' => 'rebate', 'kind' => 'fixed_rebate', 'invoice_frequency' => 'QTLY']]]]))->getContent();

        expect($html)->toContain('Invoice Frequency')
            ->and($html)->not->toContain('name="form[rebate_lines][rebate:fixed_rebate][monthly]"')
            ->and($html)->not->toContain('name="form[rebate_lines][rebate:fixed_rebate][quarterly]"')
            ->and($html)->not->toContain('name="form[rebate_lines][rebate:fixed_rebate][yearly]"')
            ->and($html)->toMatch('/name="form\[rebate_lines\]\[rebate:fixed_rebate\]\[invoice_frequency\]".*?<option value="HALFYR"[^>]*>Half yearly<\/option>\s*<option value="MNTHLY"[^>]*>Monthly<\/option>\s*<option value="QTLY" selected>Quarterly<\/option>\s*<option value="YEARLY"[^>]*>Yearly<\/option>/s')
            ->and($html)->toContain('name="form[rebate_lines][stock_correction:stock_correction][half_yearly]"')
            ->and($html)->toContain('name="form[rebate_lines][stock_correction:stock_correction][yearly]"');
    });

    it('does not show a masked account number and tells the browser not to resend it', function () {
        $html = page(T::detail(['form' => ['bank' => ['account_no' => '********9012']]]))->getContent();

        expect($html)->toContain('placeholder="********9012 (leave blank to keep)"')
            ->and($html)->toContain('name="masked[]" value="bank.account_no"')
            ->and($html)->not->toMatch('/name="form\[bank\]\[account_no\]"[^>]*value="\*/');
    });

    it('is read-only once the TOT is no longer editable', function () {
        $html = page(T::detail(['tot' => ['editable' => false, 'status' => 'pending_buyer', 'status_label' => 'Pending with buyer']]))->getContent();

        expect($html)->toContain('can no longer be edited')
            ->and($html)->not->toContain('Save Draft')->not->toContain('doc-up-pan_certificate')
            ->and($html)->toMatch('/id="f-vendor-details-vendor-name"[^>]*disabled/');
    });

    it('shows reviewer comments (no action-needed note on the status bar)', function () {
        $html = page(T::detail(['tot' => ['submitted_at' => '2026-10-21T05:00:00+00:00'], 'reviewer_comments' => [['status' => 'pending_vendor', 'comments' => 'Fix the GST number', 'by' => 'Buyer One', 'at' => '2026-10-21']]]))->getContent();

        expect($html)->toContain('Reviewer comments')->toContain('Fix the GST number')->not->toContain('Action needed');
        // collapsible, and expanded when the page loads
        expect($html)->toMatch('/<details class="card comments-card" open>\s*<summary class="card-header">Reviewer comments/');
    });

    it('caches the masters between page loads', function () {
        T::fake();
        $this->withSession(T::session())->get('/home')->assertOk();
        $this->get('/home')->assertOk();

        $masterCalls = collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/masters'))->count();
        expect($masterCalls)->toBe(1);
    });

    it('never puts the TOT id, a document id or a token in the page URLs or markup', function () {
        $html = page()->getContent();

        expect($html)->not->toContain(T::TOT_ID)->not->toContain(T::TOKEN)->not->toContain('/77');
    });

    it('shows a neutral page when the masters cannot be loaded', function () {
        T::fake(['GET masters' => Http::response([], 500)]);

        $this->withSession(T::session())->get('/home')->assertStatus(503);
    });
});

describe('Save Draft', function () {
    function post_form(array $form, array $extra = [])
    {
        return test()->post('/tot/draft', ['form' => $form] + $extra);
    }

    it('sends the posted sections to PUT /draft and returns to the form', function () {
        T::fake();
        $this->withSession(T::session())->get('/home'); // loads the locked list into the session

        post_form([
            'vendor_details' => ['vendor_name' => 'Acme Foods', 'pan_no' => 'ABCDE1234F', 'brand' => ''],
            'contacts' => ['sales' => ['name' => 'Sam', 'phone' => '+919999999999']],
            'payment_terms' => ['apply_15_day_rule' => 'Yes', 'days_from_grn' => '30'],
            'categories' => ['food' => 'Yes', 'toys' => 'No'],
        ])->assertRedirect(route('home'))->assertSessionHas('status', 'Draft saved.');

        $sent = T::sent('PUT', 'tots/'.T::TOT_ID.'/draft');
        expect($sent['form']['vendor_details'])->toEqual(['vendor_name' => 'Acme Foods', 'pan_no' => 'ABCDE1234F', 'brand' => null])
            ->and($sent['form']['contacts'])->toBe([['type' => 'sales', 'name' => 'Sam', 'phone' => '+919999999999']])
            ->and($sent['form']['payment_terms']['apply_15_day_rule'])->toBeTrue()
            ->and($sent['form']['categories'])->toBe(['food']);
    });

    it('never sends the buyer-only fields even if the browser posts them', function () {
        T::fake();
        $this->withSession(T::session())->get('/home');

        post_form([
            'company_codes' => ['1234'],
            'purchase_orgs' => ['9999'],
            'vendor_details' => ['vendor_name' => 'Acme', 'vendor_accounting_group' => 'SOR'],
            'payment_terms' => ['reconciliation_type' => 'Tenant Payable', 'payment_mode' => 'ePayment'],
        ])->assertRedirect();

        $form = T::sent('PUT', 'tots/'.T::TOT_ID.'/draft')['form'];
        expect($form)->not->toHaveKey('company_codes')->not->toHaveKey('purchase_orgs')
            ->and($form['vendor_details'])->toBe(['vendor_name' => 'Acme'])
            ->and($form['payment_terms'])->toBe(['payment_mode' => 'ePayment']);
    });

    it('does not resend a masked account number the vendor left blank', function () {
        T::fake();
        $this->withSession(T::session())->get('/home');

        post_form(['bank' => ['account_no' => '', 'account_name' => 'Acme']], ['masked' => ['bank.account_no']])->assertRedirect();

        expect(T::sent('PUT', 'tots/'.T::TOT_ID.'/draft')['form']['bank'])->toBe(['account_name' => 'Acme']);
    });

    it('keeps what the vendor typed and shows the Admin format errors beside the fields', function () {
        T::fake(['PUT tots/'.T::TOT_ID.'/draft' => Http::response(['errors' => [
            'vendor_details.pan_no' => ['The PAN is not in the right format.'],
            'contacts.1.phone' => ['The phone number is invalid.'],
        ]], 422)]);
        $this->withSession(T::session())->get('/home');

        $response = $this->from('/home')->post('/tot/draft', ['form' => [
            'vendor_details' => ['pan_no' => 'WRONG', 'vendor_name' => 'Typed Name'],
            'contacts' => ['sales' => ['name' => 'Sam'], 'finance' => ['phone' => '12']],
        ]]);

        $response->assertRedirect('/home')->assertSessionHasErrors(['vendor_details.pan_no', 'contacts.finance.phone']);

        $html = $this->get('/home')->getContent();
        expect($html)->toContain('The PAN is not in the right format.')->toContain('The phone number is invalid.')
            ->and($html)->toContain('Typed Name')->and($html)->toMatch('/name="form\[vendor_details\]\[pan_no\]"[^>]*value="WRONG"/')
            ->and($html)->toContain('Nothing was saved');
    });

    it('tells the vendor when the TOT can no longer be edited (409) or the Admin fails', function (int $status, string $message) {
        T::fake(['PUT tots/'.T::TOT_ID.'/draft' => Http::response(['error' => 'x'], $status)]);
        $this->withSession(T::session())->get('/home');

        $this->from('/home')->post('/tot/draft', ['form' => ['vendor_details' => ['vendor_name' => 'A']]])
            ->assertSessionHasErrors(['form' => $message]);
    })->with([[409, 'This Terms of Trade can no longer be edited.'], [500, 'We could not save right now. Please try again.']]);

    it('does not call the Admin when nothing was posted', function () {
        T::fake();

        $this->withSession(T::session())->post('/tot/draft', [])->assertRedirect();
        expect(T::sent('PUT', 'tots/'.T::TOT_ID.'/draft'))->toBeNull();
    });

    it('is POST only and needs a signed-in vendor', function () {
        $this->get('/tot/draft')->assertStatus(405);
        $this->post('/tot/draft', ['form' => []])->assertRedirect(route('login'));
    });

    it('logs the draft calls without account, PAN or password values', function () {
        T::fake();
        $this->withSession(T::session())->get('/home');
        post_form(['vendor_details' => ['pan_no' => 'ABCDE1234F'], 'bank' => ['account_no' => '123456789012']]);

        $log = ApiLog::where('method', 'PUT')->sole();
        expect($log->request_body)->not->toContain('ABCDE1234F')->not->toContain('123456789012')
            ->and($log->request_body)->toContain('******234F')->toContain('********9012');
    });
});

describe('autosave', function () {
    it('answers JSON with the save time', function () {
        T::fake();
        $this->withSession(T::session())->get('/home');

        $this->postJson('/tot/autosave', ['form' => ['vendor_details' => ['vendor_name' => 'A']]])
            ->assertOk()->assertJson(['saved' => true])->assertJsonStructure(['saved_at']);
    });

    it('answers 422 JSON with the field errors', function () {
        T::fake(['PUT tots/'.T::TOT_ID.'/draft' => Http::response(['errors' => ['vendor_details.pin' => ['Bad PIN']]], 422)]);
        $this->withSession(T::session())->get('/home');

        $this->postJson('/tot/autosave', ['form' => ['vendor_details' => ['pin' => 'x']]])
            ->assertStatus(422)->assertJson(['saved' => false, 'errors' => ['vendor_details.pin' => 'Bad PIN']]);
    });

    it('passes the Parent Code error back so it shows under the field', function () {
        $msg = 'Parent code is invalid. Enter the vendor code of the parent business.';
        T::fake(['PUT tots/'.T::TOT_ID.'/draft' => Http::response(['errors' => ['vendor_details.parent_code' => [$msg]]], 422)]);
        $this->withSession(T::session())->get('/home');

        $this->postJson('/tot/autosave', ['form' => ['vendor_details' => ['parent_code' => 'NOPE']]])
            ->assertStatus(422)->assertJson(['saved' => false, 'errors' => ['vendor_details.parent_code' => $msg]]);
    });

    it('answers 401 JSON (not a redirect) when the Admin session has ended', function () {
        T::fake(['PUT tots/'.T::TOT_ID.'/draft' => Http::response(['error' => 'unauthenticated'], 401)]);

        $this->withSession(T::session())->postJson('/tot/autosave', ['form' => ['vendor_details' => ['vendor_name' => 'A']]])
            ->assertStatus(401)->assertJson(['error' => 'session_ended']);
    });

    it('answers 401 JSON when the VOB session itself has expired', function () {
        $this->postJson('/tot/autosave', ['form' => []])->assertStatus(401);
    });
});

it('serves the form script and styles from the same origin (no inline script or style attributes)', function () {
    $html = page()->getContent();

    expect($html)->toContain('/js/tot-form.js')->toContain('/css/tot.css')
        ->and($html)->not->toMatch('/<script(?![^>]*\ssrc=)/i')
        ->and($html)->not->toMatch('/\sstyle="/i')
        ->and($html)->not->toMatch('/\sonclick=|\sonchange=/i');
    expect(file_exists(public_path('js/tot-form.js')))->toBeTrue();
});

it('sends form posts to the Admin signed and with the bearer token', function () {
    T::fake();
    $this->withSession(T::session())->get('/home');
    $this->post('/tot/draft', ['form' => ['vendor_details' => ['vendor_name' => 'A']]]);

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r->hasHeader('Authorization', 'Bearer '.T::TOKEN) && $r->hasHeader('X-Signature'));
});

describe('bank details, mandatory rules and signatories', function () {
    it('shows Account No twice (the second masked) and the IFS Code limited to 11 characters', function () {
        $html = page()->getContent();

        expect($html)->toMatch('/<input[^>]*type="password"[^>]*id="f-bank-account-no-confirm"/')
            ->toMatch('/<input[^>]*id="f-bank-ifsc"[^>]*maxlength="11"[^>]*data-ifsc/')
            ->toContain('importance-box');
    });

    it('rejects a badly formed IFS Code and capitalises a good one', function () {
        T::fake();
        $this->withSession(T::session())->get('/home');

        $this->from('/home')->post('/tot/draft', ['form' => ['bank' => ['ifsc' => 'HDFC1001234']]])->assertSessionHasErrors('bank.ifsc');
        foreach (['HDFC0001234', 'hdfc0abc123'] as $ok) {
            $this->post('/tot/draft', ['form' => ['bank' => ['ifsc' => $ok]]])->assertSessionDoesntHaveErrors();
        }
        $sent = collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'PUT')->map(fn ($p) => $p[0]->data()['form']['bank']['ifsc'])->values()->all();
        expect($sent)->toBe(['HDFC0001234', 'HDFC0ABC123']);
    });

    it('rejects an account number that differs from its confirmation', function () {
        T::fake();
        $this->withSession(T::session())->get('/home');

        $this->from('/home')->post('/tot/draft', ['form' => ['bank' => ['account_no' => '123456789', 'account_no_confirm' => '123456780']]])
            ->assertSessionHasErrors('bank.account_no_confirm');
        $this->post('/tot/draft', ['form' => ['bank' => ['account_no' => '123456789', 'account_no_confirm' => '123456789']]])->assertSessionDoesntHaveErrors();
    });

    it('marks Vendor Type mandatory, and GST Regn. No only for GST Registered', function () {
        $html = page()->getContent();
        expect($html)->toMatch('/for="f-vendor-details-entity-type">Vendor Type\s*<span class="req"\s*>/')
            ->toMatch('/for="f-vendor-details-gst-regn-no">GST Regn\. No\s*<span class="req"\s+id="gst-regn-req"\s*>/');

        foreach (['GST Unregistered', 'GST Compounding'] as $type) {
            $detail = T::detail();
            $detail['form']['vendor_details']['gst_type'] = $type;
            expect(page($detail)->getContent())->toMatch('/id="gst-regn-req"\s*hidden/');
        }
    });

    it('keeps the Lulu signatory fields inactive for the vendor', function () {
        $html = page()->getContent();

        foreach (['name', 'designation', 'contact-no', 'signed-date', 'company-stamp'] as $f) {
            expect($html)->toMatch('/<(?:input|textarea)[^>]*id="f-signatories-bda-lulu-'.$f.'"[^>]*disabled/');
        }
        expect($html)->not->toMatch('/<(?:input|textarea)[^>]*id="f-signatories-bda-vendor-name"[^>]*disabled/');
    });
});

it('has an arrow-only Back to top button floating outside the form', function () {
    $html = page()->getContent();

    expect($html)->toMatch('/<button type="button" class="back-to-top" data-back-to-top[^>]*aria-label="Back to top"[^>]*hidden>/')
        ->and(preg_match('/<form[^>]*id="tot-form".*?<\/form>/s', $html, $m) ? $m[0] : '')->not->toContain('back-to-top');
    expect(file_get_contents(public_path('js/tot-form.js')))->toContain('data-back-to-top')->toContain('scrollTo');
    expect(file_get_contents(public_path('css/tot.css')))->toMatch('/\.back-to-top \{ position:fixed; right:\d+px;/');
});

it('still renders the GST Regn. No asterisk (hidden) when the Admin did not list it, so choosing GST Registered can show it without a reload', function () {
    $detail = T::detail(['form' => ['vendor_details' => ['gst_type' => 'GST Unregistered']]]);
    $detail['required_fields'] = array_values(array_diff($detail['required_fields'], ['vendor_details.gst_regn_no']));

    expect(page($detail)->getContent())->toMatch('/<span class="req"\s+id="gst-regn-req"\s+hidden\s*>/');

    // submit also asks for it only for GST Registered
    $registered = T::detail(['form' => ['vendor_details' => ['gst_type' => 'GST Registered', 'gst_regn_no' => null]]]);
    $registered['required_fields'] = array_values(array_diff($registered['required_fields'], ['vendor_details.gst_regn_no']));
    $missing = app(\App\Services\Tot\SubmitReadiness::class)->missing($registered, true, false);
    expect($missing)->toHaveKey('vendor_details.gst_regn_no');
});

describe('Vendor Payment Terms dropdowns (API_CONTRACT.md "Vendor Payment Terms")', function () {
    it('shows six dropdowns of "code - description" from /masters and a Reset button', function () {
        $html = page()->getContent();

        expect($html)->toContain('D030 - Pay within 30 days')->toContain('Y030 - Y 30 days')->toContain('L030 - SOR 30 days')
            ->and(substr_count($html, 'data-payment-term>'))->toBe(0)
            ->and($html)->toContain('data-payment-term-reset');
    });

    it('disables the other five once one holds a code', function () {
        $html = page(T::detail(['form' => ['payment_terms' => ['days_from_grn' => null, 'y_days' => 'Y030']]]))->getContent();

        expect($html)->toMatch('/<select[^>]*name="form\[payment_terms\]\[z_days\]"[^>]* disabled/')
            ->and($html)->not->toMatch('/<select[^>]*name="form\[payment_terms\]\[y_days\]"[^>]* disabled/');
    });
});

describe('Margin & Rebate "Add more" and no past dates', function () {
    it('offers an Add more button under the margins table', function () {
        $html = page()->getContent();

        expect($html)->toContain('data-list-add="margins"')->toContain('data-list-rows="margins"')
            ->and(file_get_contents(public_path('js/tot-form.js')))->toContain('data-list-add');
    });

    it('sets min to today on date inputs, except where the saved date is already earlier', function () {
        $today = now(config('vob.display_timezone'))->format('Y-m-d');
        $html = page(T::detail(['form' => ['business_terms' => ['period_from' => '2020-01-01', 'period_to' => null]]]))->getContent();

        expect($html)->toMatch('/<input[^>]*name="form\[business_terms\]\[period_to\]"[^>]*min="'.$today.'"/')
            ->and($html)->not->toMatch('/<input[^>]*name="form\[business_terms\]\[period_from\]"[^>]*min=/')
            ->and($html)->toContain('data-orig="2020-01-01"');
    });
});

describe('Renewal TOTs (API_CONTRACT.md "Renewal TOTs")', function () {
    function renewalPage(): string
    {
        return page(T::detail([
            'tot' => ['type' => 'renew', 'financial_year' => '2027-28'],
            'form' => [
                'vendor_details' => ['agreement_no' => 'TOT/2027/0042', 'registration_type' => 'Renewal', 'vendor_name' => 'Acme Foods Pvt Ltd'],
                'bank' => ['account_name' => null, 'bank_name_address' => null, 'account_no' => null, 'ifsc' => null, 'verification_status' => 'pending'],
            ],
            'documents' => [['id' => 78, 'type' => 'gst_certificate', 'name' => 'gst-2026.pdf', 'size' => 2048, 'uploaded_at' => '2026-10-20']],
            'required_documents' => ['pan_certificate', 'cancelled_cheque', 'rtgs_form'],
        ]))->getContent();
    }

    it('labels the renewal in the header and shows its own TOT NO', function () {
        $html = renewalPage();

        expect($html)->toContain('Terms of Trade 2027-28 (Renewal)')->toContain('TOT NO:')->toContain('TOT/2027/0042');
    });

    it('leaves the bank section empty, tells the vendor to enter the account and shows verification as pending', function () {
        $html = renewalPage();

        expect($html)->toContain('On a renewal the bank details start empty')->toContain('Pending')
            ->toMatch('/name="form\[bank\]\[account_no\]"[^>]*value=""/');
    });

    it('shows the copied certificate as uploaded with Replace, and the cheque and RTGS form as still to upload', function () {
        $html = renewalPage();

        expect($html)->toContain('gst-2026.pdf')->toContain('Replace File')->toContain('No file uploaded yet.');
    });

    it('shows Registration Type as a disabled, buyer-selected field', function () {
        $html = renewalPage();

        expect($html)->toMatch('/<select[^>]*name="form\[vendor_details\]\[registration_type\]"[^>]*disabled/');
    });

    it('does not mention renewal on an ordinary TOT', function () {
        $html = page()->getContent();

        expect($html)->not->toContain('(Renewal)')->not->toContain('On a renewal the bank details');
    });
});
