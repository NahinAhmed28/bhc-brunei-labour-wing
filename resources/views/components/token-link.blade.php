@props(['token', 'tokens' => null, 'fallback' => 'Token not linked'])
{{--
    A worker's token number(s), each opening its token in a new tab (like x-bhc-token-link for BHC numbers).
    $token is the linked token; $tokens (optional) are all tokens sharing the worker's BHC No. — they are
    listed too, the linked one first.
--}}
@php
    $allTokens = collect([$token])->merge($tokens ?? [])->filter()->unique('id')->values();
@endphp
@if($allTokens->isNotEmpty())
    <span class="d-inline-flex flex-wrap gap-1 align-items-center" data-token-links="{{ $allTokens->count() }}">
        @foreach($allTokens as $index => $linkToken)
            <a {{ $attributes->merge(['class' => 'text-decoration-none']) }} href="{{ route('tokens.show', $linkToken) }}" target="_blank" rel="noopener noreferrer" data-token-link>{{ $linkToken->token_number }}<i class="bi bi-box-arrow-up-right ms-1" aria-hidden="true"></i><span class="visually-hidden"> (opens the token in a new tab)</span></a>@if(! $loop->last)<span class="text-secondary" aria-hidden="true">,</span>@endif
        @endforeach
    </span>
@else
    {{ $fallback }}
@endif
