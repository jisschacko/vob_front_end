{{-- Language switch: the Admin lists the languages; picking one loads the same page with ?lang= (English on first load). --}}
@php $languages = (array) data_get($notice, 'languages', []) @endphp
@if (count($languages) > 1)
    <nav class="dpdp-lang" aria-label="{{ data_get($notice, 'labels.language', 'Language') }}">
        <span>{{ data_get($notice, 'labels.language', 'Language') }}:</span>
        @foreach ($languages as $l)
            @if (($l['code'] ?? null) === $lang)
                <strong aria-current="true">{{ $l['name'] ?? $l['code'] }}</strong>
            @else
                <a href="{{ route($route, ['lang' => $l['code'] ?? 'en']) }}" lang="{{ $l['code'] ?? 'en' }}">{{ $l['name'] ?? $l['code'] }}</a>
            @endif
        @endforeach
    </nav>
@endif
