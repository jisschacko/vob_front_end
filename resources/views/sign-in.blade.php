@extends('layouts.auth')

@section('title', 'Sign in')

@section('content')
    <div class="auth-head">
        <h1>Welcome</h1>
        <p>Sign in to your PartnerOne account</p>
    </div>

    <div class="auth-msg auth-msg-info">
        Terms of Trade {{ $link['financial_year'] }}@if (! empty($link['region'])) &middot; {{ $link['region'] }}@endif{{ ($link['type'] ?? null) === 'renew' ? ' (renewal)' : '' }}@if (! empty($link['agreement_no'])) &middot; TOT NO {{ $link['agreement_no'] }}@endif<br>
        <strong>{{ $link['vendor_name'] }}</strong>
        @if ($link['email_hint'])
            <br>Invitation sent to {{ $link['email_hint'] }}
        @endif
    </div>
    @if (! $pending)
        <p class="auth-head-note">{{ $link['first_time_login'] ? 'Welcome. ' : '' }}Enter your email and we will send you a one-time code.</p>
    @endif

    @include('auth._otp-steps')
@endsection

@push('scripts')
    <script src="{{ asset('js/auth.js') }}"></script>
    <script src="{{ asset('js/secure-form.js') }}"></script>
@endpush
