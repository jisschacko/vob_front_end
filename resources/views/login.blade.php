@extends('layouts.auth')

@section('title', 'Sign in')

@section('content')
    <div class="auth-head">
        <h1>Welcome back</h1>
        <p>Sign in to your PartnerOne account</p>
    </div>
    @include('auth._otp-steps')
@endsection

@push('scripts')
    <script src="{{ asset('js/auth.js') }}"></script>
    <script src="{{ asset('js/secure-form.js') }}"></script>
@endpush
