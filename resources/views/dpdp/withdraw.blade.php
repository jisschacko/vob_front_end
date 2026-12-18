@extends('layouts.app')

@section('title', data_get($notice, 'labels.withdraw_title', 'Withdraw consent'))

@push('head')
    <link rel="stylesheet" href="{{ asset('css/dpdp.css') }}?v={{ filemtime(public_path('css/dpdp.css')) }}">
@endpush

@section('content')
    @include('dpdp._header')
    <article class="dpdp" lang="{{ $lang }}">
        @include('dpdp._languages', ['route' => 'dpdp.withdraw'])

        <h1>{{ data_get($notice, 'labels.withdraw_title', 'Withdraw your consent') }}</h1>

        {{-- What happens, from the Admin's own text, shown BEFORE anything is asked --}}
        <ul class="dpdp-outcome">
            @foreach ((array) data_get($notice, 'withdrawal.outcome', []) as $line)
                <li>{{ $line }}</li>
            @endforeach
        </ul>

        @if ($signedIn)
            <form method="POST" action="{{ route('dpdp.withdraw.store') }}" class="dpdp-actions">
                @csrf
                <input type="hidden" name="language" value="{{ $lang }}">
                <label class="dpdp-confirm">
                    <input type="checkbox" name="confirm" value="1" required>
                    <span>{{ data_get($notice, 'labels.withdraw_confirm', 'I understand and want to withdraw my consent.') }}</span>
                </label>
                @error('confirm') <p class="dpdp-error" role="alert">{{ $message }}</p> @enderror
                <button type="submit" class="btn btn-warm">{{ data_get($notice, 'labels.withdraw_button', 'Withdraw consent') }}</button>
            </form>
        @else
            <p>To continue, sign in with your e-mail address and the one-time code we send you. You will come back to this page.</p>
            <p class="dpdp-signin"><a class="btn" href="{{ route('login', ['next' => 'withdraw']) }}">Sign in</a></p>
        @endif

        @if ($signedIn)<p><a href="{{ route('home') }}">Back to my Terms of Trade</a></p>@endif
        <p><a href="{{ route('dpdp.notice', ['lang' => $lang]) }}">{{ data_get($notice, 'title', 'Data protection notice') }}</a></p>
    </article>
@endsection
