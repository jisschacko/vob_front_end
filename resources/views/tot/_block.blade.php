@php $kind = $b[0] @endphp

@if ($kind === 'grid')
    <div class="{{ $b[1] === 3 ? 'field-grid-3' : 'field-grid' }}">
        @foreach ($b[2] as $f)
            @include('tot._field', ['f' => $f])
        @endforeach
    </div>

@elseif ($kind === 'split')
    <div class="bank-split">
        <div class="split-left">
            @foreach ($b[1] as $f)
                @include('tot._field', ['f' => $f])
            @endforeach
        </div>
        {{-- "For failed validations": only offered when the bank could not confirm the account (shown / hidden by field-verify.js) --}}
        <div class="split-right" data-override-box @unless ($page->showBankOverride()) hidden @endunless>
            <div class="importance-box">
                @foreach ($b[2] as $f)
                    @include('tot._field', ['f' => $f])
                @endforeach
            </div>
        </div>
    </div>

@elseif ($kind === 'note')
    <div class="card-note">{{ $b[1] }}</div>

@elseif ($kind === 'heading')
    <p class="flabel block-heading @if (($b[2] ?? null) === 'divider') block-divider @endif">{{ $b[1] }}</p>

@elseif ($kind === 'view')
    @include($b[1])

@elseif ($kind === 'payment_terms_note')
    <div class="card-note">
        @if ($page->paymentTermsRequired())Select one of the six payment term fields<span class="req">*</span>. @endif
        Only one can be chosen; use Reset to choose another.
        @if ($page->editable())<button type="button" class="btn btn-reset-days" data-payment-term-reset>Reset Days Selected</button>@endif
    </div>

@elseif ($kind === 'bank_status')
    @php $status = $page->bankStatus() @endphp
    <p class="help bank-status">Bank account verification:
        <strong>{{ ['verified' => 'Verified', 'failed' => 'Verification failed', 'pending' => 'Pending'][$status] ?? ucfirst($status) }}</strong>.
        @if ($status === 'verified' && ($ref = $page->bankVerification())['reference']) (reference {{ $ref['reference'] }}@if ($ref['verified_at']), {{ \Illuminate\Support\Carbon::parse($ref['verified_at'])->setTimezone(config('vob.display_timezone'))->format('d-M-Y, h:i A') }}@endif) @endif
        Changing the account name, number or IFS code resets it.@if ($page->isRenewal()) On a renewal the bank details start empty: enter the account again, it is verified before you submit.@endif</p>
    {{-- No "Verify bank account" button: Cashfree checks the account in the background when the vendor leaves the bank fields (field-verify.js). --}}

@elseif ($kind === 'table')
    <div class="table-scroll">
        <table class="mini" @isset($b[3]) id="{{ $b[3] }}" @endisset>
            @if (array_filter($b[1], fn ($h) => $h !== ''))
                <tr>@foreach ($b[1] as $h)<th>{{ $h }}</th>@endforeach</tr>
            @endif
            @foreach ($b[2] as $row)
                <tr>
                    @foreach ($row as $cell)
                        @if (is_array($cell))
                            <td @if (($cell['colspan'] ?? 1) > 1) colspan="{{ $cell['colspan'] }}" @endif>@include('tot._field', ['f' => $cell])</td>
                        @else
                            <td>{{ $cell }}</td>
                        @endif
                    @endforeach
                </tr>
            @endforeach
        </table>
    </div>

@elseif ($kind === 'list_table')
    @php $rows = $page->listRows($b[1], $b[2]) @endphp
    @php
        $addMore = $b[1] === 'margins' && ! $page->isLocked('margins');
        $isMargins = $b[1] === 'margins';
        $mode = $isMargins ? $page->marginMode() : null;
        $columns = array_keys($b[4]);
    @endphp
    @if ($isMargins)
        {{-- One kind of margin row at a time (API_CONTRACT.md "Margin & Rebate rows"); the columns of the other kinds are hidden --}}
        <fieldset class="margin-mode" data-margin-mode-choice>
            <legend class="flabel">Margins by</legend>
            @foreach (['material_category' => 'Material Category', 'brand' => 'Brand', 'article' => 'Article'] as $key => $label)
                <label class="margin-mode-opt"><input type="radio" name="ui_margin_mode" value="{{ $key }}" @checked($mode === $key) @disabled(! $addMore)> {{ $label }}</label>
            @endforeach
        </fieldset>
    @endif
    <div class="table-scroll">
        <table class="mini" @if ($addMore) data-list-rows="{{ $b[1] }}" @endif @if ($isMargins) data-margin-mode="{{ $mode }}" @endif>
            <tr>@foreach ($b[3] as $n => $h)<th @if ($isMargins) class="col-{{ $columns[$n] }}" @endif>{{ $h }}</th>@endforeach</tr>
            @foreach ($rows as $i => $row)
                <tr>
                    @foreach ($b[4] as $column => $def)
                        <td @if ($isMargins) class="col-{{ $column }}" @endif>@include('tot._field', ['f' => \App\Services\Tot\TotLayout::cell("{$b[1]}.$i.$column", $def[0], 1, $def[1] ?? [])])</td>
                    @endforeach
                </tr>
            @endforeach
        </table>
    </div>
    @if ($addMore)
        <p><button type="button" class="btn btn-secondary" data-list-add="{{ $b[1] }}">+ Add more</button></p>
    @else
        <p class="help">Save the draft to get an extra blank row.</p>
    @endif

@elseif ($kind === 'categories')
    <div class="toggle-grid">
        @foreach ($page->masterOptions('categories') as $code => $label)
            <div class="toggle-item">
                <label for="cat-{{ $code }}">{{ $label }}</label>
                <select class="f" id="cat-{{ $code }}" name="form[categories][{{ $code }}]" @if ($page->isLocked('categories')) disabled @endif>
                    @php $v = $page->categoryValue((string) $code) @endphp
                    <option value=""></option>
                    <option value="Yes" @selected($v === 'Yes')>Yes</option>
                    <option value="No" @selected($v === 'No')>No</option>
                </select>
                @if ($page->error("categories.$code"))<span class="error" role="alert">{{ $page->error("categories.$code") }}</span>@endif
            </div>
        @endforeach
    </div>

@elseif ($kind === 'deliverables')
    <div class="table-scroll">
        <table class="mini">
            <tr><th>Asset</th><th>Nos</th><th>Brand</th><th>Paid/ToT</th><th>Duration</th><th>Payment Terms</th></tr>
            @foreach ($page->masterOptions('deliverable_assets') as $code => $label)
                <tr>
                    <td>{{ $label }}</td>
                    @foreach (['numbers', 'brand', 'paid_total', 'duration'] as $col)
                        <td>@include('tot._field', ['f' => \App\Services\Tot\TotLayout::cell("deliverables.$code.$col", 'text')])</td>
                    @endforeach
                    <td>@include('tot._field', ['f' => \App\Services\Tot\TotLayout::cell("deliverables.$code.payment_terms", 'select', 1, ['options' => ['Debit', 'Cheque/RTGS']])])</td>
                </tr>
            @endforeach
        </table>
    </div>

@elseif ($kind === 'esign')
    <div class="esign-grid">
        <div class="esign-side">
            <p class="esign-head">For &amp; On behalf of Lulu</p>
            <div class="esign-sub-grid">
                @foreach ([['Central Buyer/ Regional Buying Manager', 'L01'], ['Manager Central Buying', 'L02'], ['GM-Buying / Director', 'L03']] as [$role, $anchor])
                    <div class="esign-sub">
                        <div class="esign-space"></div>
                        <p class="esign-desig">{{ $role }}</p>
                        <p class="esign-id">{{ $anchor }}</p>
                    </div>
                @endforeach
            </div>
        </div>
        <div class="esign-side esign-vendor">
            <p class="esign-head">For &amp; On behalf of Vendor</p>
            <div class="esign-space"></div>
            <p class="esign-desig">Authorised Signatory</p>
            <p class="esign-id">V01</p>
        </div>
    </div>

@elseif ($kind === 'documents')
    <div class="field-grid">
        @foreach ($b[1] as $type)
            @php
                $doc = $page->document($type);
                [$label, $help] = (\App\Services\Tot\TotLayout::documents()[$type] + [1 => null]);
                $required = $page->documentRequired($type);
                $word = in_array('docx', \App\Services\Tot\TotLayout::allowedExtensions($type), true); // RTGS form: Word too
            @endphp
            <div class="field-wrap">
                <label class="flabel">{{ $label }}{!! $type === 'gst_certificate' ? '<span class="req" id="gst-cert-req"'.($required ? '' : ' hidden').'>*</span>' : ($required ? '<span class="req">*</span>' : '') !!}</label>
                <p class="help-top">
                    @if ($doc) Uploaded: {{ $doc['name'] ?? '' }}@if (! empty($doc['size'])) ({{ number_format($doc['size'] / 1024, 0) }} KB)@endif
                    @else No file uploaded yet. @endif
                </p>
                <div class="field-row">
                    @if ($type === 'rtgs_form')
                        <a class="file-btn" href="{{ asset('downloads/RTGS_template.docx') }}" download="RTGS_template.docx">Download Sample</a>
                    @endif
                    @if ($page->editable())
                        <label class="file-btn">{{ $doc ? 'Replace File' : 'Choose File' }}<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp{{ $word ? ',.docx' : '' }}" form="doc-up-{{ $type }}" data-doc-input></label>
                        @if ($doc)<button type="submit" class="file-btn danger" form="doc-rm-{{ $type }}">Remove</button>@endif
                    @endif
                </div>
                <p class="help">PDF, JPG, PNG, WEBP{{ $word ? ' or Word (.docx)' : '' }}, up to {{ config('vob.docs_max_kb') / 1024 }} MB.@if ($help) {{ $help }}@endif</p>
            </div>
        @endforeach
    </div>
@elseif ($kind === 'additional_documents')
    @php
        $extras = collect($page->documents())->where('type', \App\Services\Tot\TotLayout::ADDITIONAL)->values();
        $maxExtras = (int) config('vob.docs_additional_max');
        $room = $page->editable() && $extras->count() < $maxExtras;
    @endphp
    <div class="extra-docs" data-extra-docs>
        <p class="flabel">Additional files</p>
        @forelse ($extras as $i => $extra)
            <div class="extra-doc">
                <span class="extra-doc-name">{{ $extra['name'] ?? 'File' }}@if (! empty($extra['size'])) ({{ number_format($extra['size'] / 1024, 0) }} KB)@endif</span>
                @if ($page->editable())
                    <button type="submit" class="file-btn danger" form="doc-rm-extra-{{ $i }}">Delete</button>
                @endif
            </div>
        @empty
            <p class="help-top">No additional files uploaded yet.</p>
        @endforelse

        @if ($room)
            <div class="extra-doc-new">
                {{-- A plain label around the file input: it opens the file picker by itself (no script needed). Same button, first "Choose File", then "Upload another file". --}}
                <label class="file-btn">{{ $extras->isEmpty() ? 'Choose File' : 'Upload another file' }}<input type="file" name="file" accept=".pdf,.jpg,.jpeg,.png,.webp,.docx" form="doc-up-additional" data-doc-input></label>
            </div>
            <p class="help">PDF, JPG, PNG, WEBP or Word (.docx), up to {{ config('vob.docs_max_kb') / 1024 }} MB each.</p>
        @elseif ($page->editable())
            <p class="help">The limit of {{ $maxExtras }} additional files is reached. Delete one to add another.</p>
        @endif
    </div>
@endif
