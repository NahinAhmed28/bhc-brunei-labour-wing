{{-- Status history (Send to BOESL and token status): old → new, who, when, note. Visible to everyone who can see the token. --}}
@forelse($token->statusHistories as $history)
    @php($privateFeedbackNote = !auth()->user()->isAdmin() && $token->activities->contains(fn ($activity) => in_array($activity->event, [\App\TokenActivityEvent::FeedbackSent, \App\TokenActivityEvent::Resubmitted], true) && ($activity->changes['status_history_id'] ?? null) === $history->id))
    <div class="{{ $itemClass ?? 'timeline-item' }}" data-token-status-history>
        @isset($marker)<span class="token-history-marker" aria-hidden="true"></span><div>@endisset
        <strong>{{ $history->field === 'boesl_status' ? 'Send to BOESL' : 'Token status' }}:</strong>
        @php($label = fn ($value) => $history->field === 'boesl_status' ? \App\Models\Token::boeslLabel($value) : \App\Models\Token::statusLabel($value))
        {{ $label($history->previous_value) }} → <span class="status {{ \App\Models\Token::statusBadge($history->new_value) }}">{{ $label($history->new_value) }}</span>
        <div class="small text-secondary">{{ $history->changedBy?->name ?? 'System' }} · {{ $history->created_at->format('d M Y, H:i') }}</div>
        @if($history->note && !$privateFeedbackNote)<div class="small mt-1" style="white-space: pre-line">Note: {{ $history->note }}</div>@endif
        @isset($marker)</div>@endisset
    </div>
@empty
    <p class="text-secondary mb-0">No status change has been recorded.</p>
@endforelse
