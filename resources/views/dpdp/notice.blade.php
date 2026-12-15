@extends('layouts.app')

@section('title', data_get($notice, 'title', 'Data protection notice'))

@push('head')
    <link rel="stylesheet" href="{{ asset('css/dpdp.css') }}?v={{ filemtime(public_path('css/dpdp.css')) }}">
@endpush

@section('content')
    @include('dpdp._header')
    <article class="dpdp" lang="{{ $lang }}">
        @include('dpdp._languages', ['route' => 'dpdp.notice'])

        <h1>{{ data_get($notice, 'title') }}</h1>
        @if (data_get($notice, 'organisation'))<p class="dpdp-org">{{ data_get($notice, 'organisation') }}</p>@endif
        <p class="dpdp-version">Version {{ data_get($notice, 'version') }}</p>

        @foreach ((array) data_get($notice, 'intro', []) as $paragraph)
            <p>{{ $paragraph }}</p>
        @endforeach

        @if (! empty($notice['data_items']))
            <table class="dpdp-table">
                <tbody>
                @foreach ($notice['data_items'] as $item)
                    <tr><td>{{ $item['data'] ?? '' }}</td><td>{{ $item['purpose'] ?? '' }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @foreach ((array) data_get($notice, 'sections', []) as $section)
            <section>
                <h2>{{ $section['heading'] ?? '' }}</h2>
                @foreach ((array) ($section['body'] ?? []) as $paragraph)
                    <p>{{ $paragraph }}</p>
                @endforeach
            </section>
        @endforeach

        @if ($officer = data_get($notice, 'grievance_officer'))
            <section>
                <h2>{{ data_get($notice, 'labels.grievance_officer', 'Grievance Officer') }}</h2>
                <p>
                    {{ $officer['name'] ?? '' }}<br>
                    @if (! empty($officer['email']))<a href="mailto:{{ $officer['email'] }}">{{ $officer['email'] }}</a><br>@endif
                    @if (! empty($officer['phone'])){{ $officer['phone'] }}<br>@endif
                    {{ $officer['address'] ?? '' }}
                </p>
            </section>
        @endif

        <section>
            <p><a href="{{ route('dpdp.withdraw', ['lang' => $lang]) }}">{{ data_get($notice, 'labels.withdraw_link', 'Withdraw consent') }}</a></p>
        </section>

        @error('consent') <p class="dpdp-error" role="alert">{{ $message }}</p> @enderror

        @if ($consentRequired)
            {{-- The only way on for a signed-in vendor who has not accepted the current notice. The language sent is the one on screen. --}}
            <form method="POST" action="{{ route('dpdp.consent') }}" class="dpdp-actions">
                @csrf
                <input type="hidden" name="language" value="{{ $lang }}">
                <input type="hidden" name="notice_version" value="{{ data_get($notice, 'version') }}">
                <button type="submit" name="decision" value="accept" class="btn">{{ data_get($notice, 'labels.accept', 'I agree') }}</button>
                <button type="submit" name="decision" value="decline" class="btn btn-secondary">{{ data_get($notice, 'labels.decline', 'I do not agree') }}</button>
            </form>
        @elseif (! $signedIn)
            <p class="dpdp-signin"><a class="btn" href="{{ route('login') }}">Sign in</a></p>
        @endif
    </article>
@endsection
