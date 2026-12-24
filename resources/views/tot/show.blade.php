@extends('layouts.app')

@section('title', 'Terms of Trade')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/tot.css') }}?v={{ filemtime(public_path('css/tot.css')) }}">
    <script src="{{ asset('js/tot-form.js') }}?v={{ filemtime(public_path('js/tot-form.js')) }}" defer></script>
    <script src="{{ asset('js/sku-data.js') }}?v={{ filemtime(public_path('js/sku-data.js')) }}" defer></script>
    <script src="{{ asset('js/field-verify.js') }}?v={{ filemtime(public_path('js/field-verify.js')) }}" defer></script>
@endpush

@section('content')
<div class="tot">
    <div class="topbar">
        <img class="logo" src="{{ asset('images/lulu-hypermarket.jpg') }}" alt="LuLu Group International">
        <div>
            <h1>Business Development Agreement &mdash; Terms of Trade (TOT)</h1>
            <p>Central Buying Division: Lulu India &nbsp;&middot;&nbsp; Lulu International Shopping Malls Private Limited</p>
        </div>
    </div>

    @if ($page->totNo() !== '')<p class="tot-no"><strong>TOT NO:</strong> {{ $page->totNo() }}</p>@endif
    <p class="muted"><strong>Status:</strong> {{ $tot['status_label'] ?? ucfirst(str_replace('_', ' ', (string) ($tot['status'] ?? ''))) }}</p>

    @if (! $page->editable())
        <div class="status-card" role="status">
            <strong>{{ ! empty($tot['submitted_at']) ? 'Submitted' : 'Not editable' }}</strong>
            @if (! empty($tot['submitted_at']))
                on {{ \Illuminate\Support\Carbon::parse($tot['submitted_at'])->setTimezone(config('vob.display_timezone'))->format('d-M-Y, h:i A') }}.
            @endif
            It is now <strong>{{ strtolower($tot['status_label'] ?? 'under review') }}</strong> and can no longer be edited. Follow its progress on the left.
            You will be asked to update it only if a reviewer sends it back.
        </div>
    @elseif ($page->isResubmission())
        <div class="status-card status-card-warn" role="status">
            A reviewer sent this Terms of Trade back to you. Read the comments below, update the form and press <strong>Resubmit</strong>.
            @if ($page->resubmitTo()) It will go back to <strong>{{ $page->resubmitTo() }}</strong>, the stage that returned it. @endif
        </div>
    @endif

    @if (session('submit_warnings'))
        <div class="dev-note dev-note-block" role="status">
            <strong>Submitted. Development mode only:</strong> these items were still incomplete, and the checks are switched off.
            <ul>@foreach (session('submit_warnings') as $warning)<li>{{ $warning }}</li>@endforeach</ul>
        </div>
    @endif

    @foreach ($page->switchMismatches() as $mismatch)
        <div class="dev-note">{{ $mismatch }}</div>
    @endforeach

    @if ($page->reviewerComments() !== [])
        {{-- Native <details>: opens expanded, the header toggles it, no script needed. --}}
        <details class="card comments-card" open>
            <summary class="card-header">Reviewer comments <span class="comments-count">({{ count($page->reviewerComments()) }})</span></summary>
            <div class="card-body">
                @foreach ($page->reviewerComments() as $comment)
                    <blockquote>{{ $comment['comments'] ?? '' }}@if (! empty($comment['section_note']))<span class="section-note">{{ $comment['section_note'] }}</span>@endif<footer>{{ $comment['by'] ?? '' }}@if (! empty($comment['stage'])), rejected at {{ $comment['stage'] }}@endif @if (! empty($comment['at'])), {{ \Illuminate\Support\Carbon::parse($comment['at'])->setTimezone(config('vob.display_timezone'))->format('d-M-Y, h:i A') }}@endif @if (! empty($comment['status']))&middot; now: {{ $comment['status'] }}@endif</footer></blockquote>
                @endforeach
            </div>
        </details>
    @endif

    {{-- File upload / removal problems are a toast (like the success message), because the page is scrolled to the section, not at the top. --}}
    @php
        $uploadError = $errors->first('document') ?: $errors->first('file');
        $otherErrors = collect($errors->getMessages())->except(['document', 'file'])->isNotEmpty();
    @endphp
    @if ($uploadError)
        <div class="flash flash-error" role="alert">{{ $uploadError }}</div>
    @endif

    @if ($otherErrors)
        <div class="error-summary" role="alert">
            @php $special = collect(['form'])->first(fn ($k) => $errors->has($k)) @endphp
            @if ($errors->has('submit'))
                <strong>{{ $errors->first('submit') }} Your draft was saved.</strong>
                <ul>@foreach ($errors->getMessages() as $key => $messages)@if ($key !== 'submit')<li>{{ $messages[0] }}</li>@endif @endforeach</ul>
            @else
                <strong>{{ $special ? $errors->first($special) : 'Some values need correcting. Nothing was saved.' }}</strong>
                @unless ($special)
                    <ul>@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
                @endunless
            @endif
        </div>
    @endif

    <form id="tot-form" method="POST" action="{{ route('tot.draft') }}" data-autosave="{{ route('tot.autosave') }}" novalidate>
        @csrf
        @foreach ($page->maskedPaths() as $maskedPath)
            <input type="hidden" name="masked[]" value="{{ $maskedPath }}">
        @endforeach

        @foreach (\App\Services\Tot\TotLayout::cards() as $item)
            @if (isset($item['divider']))
                <div class="page-divider">{{ $item['divider'] }}</div>
            @elseif (isset($item['view']))
                @include($item['view'])
            @else
                @include('tot._card', ['card' => $item])
            @endif
        @endforeach

        <div class="actionbar">
            @if ($page->editable())
                <button type="submit" class="btn">Save Draft</button>
                <button type="submit" class="btn btn-warm" formaction="{{ route('tot.submit') }}" data-submit
                        data-confirm="{{ $page->isResubmission() ? 'Resubmit this Terms of Trade for review? You will not be able to edit it afterwards unless a reviewer sends it back again.' : 'Submit this Terms of Trade for review? You will not be able to edit it afterwards unless a reviewer sends it back.' }}">{{ $page->isResubmission() ? 'Resubmit' : 'Submit' }}</button>
            @endif
            <span id="autosave-status" class="muted" aria-live="polite">
                @if ($draftSavedAt) Draft saved {{ \Illuminate\Support\Carbon::parse($draftSavedAt)->setTimezone(config('vob.display_timezone'))->format('d-M-Y, h:i A') }} @endif
            </span>
        </div>
    </form>

    {{-- Document forms live outside the main form (forms cannot nest); the file inputs above point at them with form="..." --}}
    @if ($page->editable())
        @foreach (array_keys(\App\Services\Tot\TotLayout::documents()) as $type)
            <form id="doc-up-{{ $type }}" method="POST" action="{{ route('tot.documents.store') }}" enctype="multipart/form-data">
                @csrf <input type="hidden" name="type" value="{{ $type }}">
            </form>
            <form id="doc-rm-{{ $type }}" method="POST" action="{{ route('tot.documents.destroy') }}">
                @csrf <input type="hidden" name="type" value="{{ $type }}">
            </form>
        @endforeach
        <form id="doc-up-additional" method="POST" action="{{ route('tot.documents.store') }}" enctype="multipart/form-data">
            @csrf <input type="hidden" name="type" value="{{ \App\Services\Tot\TotLayout::ADDITIONAL }}">
        </form>
        @foreach (collect($page->documents())->where('type', \App\Services\Tot\TotLayout::ADDITIONAL)->values() as $i => $extra)
            <form id="doc-rm-extra-{{ $i }}" method="POST" action="{{ route('tot.documents.destroy') }}">
                @csrf <input type="hidden" name="type" value="{{ \App\Services\Tot\TotLayout::ADDITIONAL }}"><input type="hidden" name="document" value="{{ $extra['id'] ?? '' }}">
            </form>
        @endforeach
    @endif

    <p class="footer-note">Lulu International Shopping Malls Private Limited &nbsp;&middot;&nbsp; Business Development Agreement / Terms of Trade (TOT)</p>
</div>

{{-- Back to top: arrow only, floating in the right margin outside the form; appears once the page is scrolled (tot-form.js). --}}
<button type="button" class="back-to-top" data-back-to-top title="Back to top" aria-label="Back to top" hidden>
    <svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" d="M12 19V5M5 12l7-7 7 7"/></svg>
</button>
@endsection
