@props(['number', 'tokens' => null, 'fallback' => 'Not assigned'])
{{-- A worker's BHC No. as plain text (not a link). $tokens is accepted for older callers but unused. --}}
<span {{ $attributes }}>{{ $number ?: $fallback }}</span>
