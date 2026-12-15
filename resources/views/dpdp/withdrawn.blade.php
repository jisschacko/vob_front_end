@extends('layouts.app')

@section('title', 'Consent withdrawn')

@push('head')
    <link rel="stylesheet" href="{{ asset('css/dpdp.css') }}?v={{ filemtime(public_path('css/dpdp.css')) }}">
@endpush

@section('content')
    @include('dpdp._header')
    <article class="dpdp" lang="{{ $result['language'] ?? 'en' }}">
        <h1>{{ $result['message'] ?? 'Your consent has been withdrawn.' }}</h1>

        <p class="dpdp-request">{{ $labels['request_number'] ?? 'Your request number' }}: <strong>{{ $result['request_id'] ?? '' }}</strong></p>

        @if (! empty($result['confirmation_email_sent']))
            <p>A confirmation e-mail has been sent to you with this number.</p>
        @endif

        <ul class="dpdp-outcome">
            @foreach ((array) ($result['outcome'] ?? []) as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>

        @if (! empty($result['retained_signed_tots']))
            <h2>Signed Terms of Trade</h2>
            <ul class="dpdp-outcome">
                @foreach ($result['retained_signed_tots'] as $tot)
                    <li>TOT {{ $tot['tot_number'] ?? '' }} ({{ $tot['financial_year'] ?? '' }}): until {{ $tot['retained_until'] ?? '' }}</li>
                @endforeach
            </ul>
        @endif
        @if (! empty($result['retained_until']))<p>Kept until {{ $result['retained_until'] }}.</p>@endif

        <p class="muted">You have been signed out and cannot sign in with this e-mail address again.</p>
    </article>
@endsection
