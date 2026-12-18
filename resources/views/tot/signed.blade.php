@extends('layouts.app')

@section('title', 'Signed Terms of Trade')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/signed.css') }}?v={{ filemtime(public_path('css/signed.css')) }}">
    <script src="{{ asset('js/signed-viewer.js') }}?v={{ filemtime(public_path('js/signed-viewer.js')) }}" defer></script>
@endpush

@section('content')
    <div class="signed" data-signed-viewer>
        <header class="signed-logo">
            <a href="{{ route('home') }}" aria-label="Back to my Terms of Trade"><img src="{{ asset('images/lulu-logo.png') }}" alt="LuLu – Where the world comes to shop"></a>
        </header>
        <h1>Signed Terms of Trade</h1>
        <p class="muted">For reading only. Downloading, printing and copying are not allowed.</p>
        <div class="signed-stage">
            <iframe class="signed-frame" title="Signed Terms of Trade" src="{{ route('tot.signed.file') }}#toolbar=0&amp;navpanes=0&amp;scrollbar=1&amp;view=FitH" referrerpolicy="no-referrer"></iframe>
            {{-- Watermark over the pages (it does not stop a photo of the screen, but every capture carries who viewed it and when) --}}
            <div class="signed-mark" aria-hidden="true">
                @for ($i = 0; $i < 12; $i++)<span>{{ $viewerName }} &middot; {{ $viewedAt }}</span>@endfor
            </div>
            <div class="signed-hidden" hidden>Hidden while the window is not in focus.</div>
        </div>
        <p class="signed-back"><a class="signed-btn" href="{{ route('home') }}">View TOT</a></p>
    </div>
@endsection
