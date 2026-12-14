{{-- The two sign-in steps. $page = 'login' | 'sign-in' (names the routes), $pending = the e-mail a code was asked for (or null), $firstTime (optional). --}}

@if (! $pending)
    <form method="POST" action="{{ route($page.'.code') }}" class="auth-form" autocomplete="on">
        @csrf
        @include('auth._secure', ['secureFields' => 'email'])
        <div class="auth-field">
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" placeholder="name@company.com" required autofocus autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="254">
            @error('email') <p class="auth-error" role="alert">{{ $message }}</p> @enderror
        </div>
        <p class="auth-head-note">We will email you a one-time code to sign in. There is no password.</p>

        <button type="submit" class="auth-submit">
            <span>Send code</span>
            @include('auth._arrow')
        </button>
    </form>
@else
    @php
        [$local, $domain] = array_pad(explode('@', $pending['email'], 2), 2, '');
        $hint = mb_substr($local, 0, 1).'***@'.$domain;
        $wait = max(0, $pending['resend_at'] - time());
    @endphp
    <p class="auth-head-note">Enter the code we sent to <strong>{{ $hint }}</strong>. It can be used once and expires in {{ max(1, (int) ceil(($pending['expires_at'] - time()) / 60)) }} minutes.</p>

    <form method="POST" action="{{ route($page.'.verify') }}" class="auth-form" autocomplete="off">
        @csrf
        @include('auth._secure', ['secureFields' => 'otp'])
        <div class="auth-field">
            <label for="otp">Sign-in code</label>
            <input id="otp" name="otp" type="text" inputmode="numeric" pattern="[0-9]*" placeholder="6-digit code" required autofocus autocomplete="one-time-code" maxlength="10" spellcheck="false">
            @if ($errors->first('otp') || $errors->first('email'))<p class="auth-error" role="alert">{{ $errors->first('otp') ?: $errors->first('email') }}</p>@endif
        </div>

        <button type="submit" class="auth-submit">
            <span>Sign in</span>
            @include('auth._arrow')
        </button>
    </form>

    <div class="auth-otp-actions">
        <form method="POST" action="{{ route($page.'.resend') }}">
            @csrf
            <button type="submit" class="auth-link-btn" data-resend data-seconds="{{ $wait }}" @if ($wait > 0) disabled @endif>Send the code again<span data-resend-timer>@if ($wait > 0) ({{ $wait }}s)@endif</span></button>
        </form>
        <form method="POST" action="{{ route($page.'.change') }}">
            @csrf
            <button type="submit" class="auth-link-btn">Use a different email</button>
        </form>
    </div>
@endif
