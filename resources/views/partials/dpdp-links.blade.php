{{-- Footer links on every page, also before sign-in (docs/API_CONTRACT.md "DPDP consent"): the notice and the withdrawal page. --}}
<nav class="dpdp-links" aria-label="Data protection">
    <a href="{{ route('dpdp.notice') }}">DPDP notice</a>
    <span aria-hidden="true">·</span>
    <a href="{{ route('dpdp.withdraw') }}">Withdraw DPDP consent</a>
</nav>
