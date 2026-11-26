<div class="timeline" data-token-timeline>
    @forelse($timeline as $entry)
        <div class="timeline-item" data-token-event="{{ $entry['key'] }}">
            <strong>{{ $entry['title'] }}</strong>
            @if($entry['round'])<span class="badge text-bg-light">Feedback round {{ $entry['round'] }}</span>@endif
            <div class="small text-secondary">
                <time datetime="{{ $entry['at']->toIso8601String() }}">{{ $entry['at']->format('d M Y, H:i') }}</time>
                @if($entry['actor']) &middot; {{ $entry['actor'] }}@endif
            </div>
            @if($entry['from'] || $entry['to'])
                <div class="small">{{ $entry['from'] ?: 'Unassigned' }} &rarr; {{ $entry['to'] ?: 'Unassigned' }}</div>
            @endif
            @if($entry['note'])<p class="small mt-1 mb-0 text-break">{{ $entry['note'] }}</p>@endif
            @if(isset($entry['status']))<div class="small">Token status: {{ \App\Models\Token::statusLabel($entry['status']) }}</div>@endif
            @if($entry['fields'] || $entry['documents'])
                <details class="small mt-2">
                    <summary>What changed</summary>
                    @if($entry['fields'])
                        <dl class="mt-2 mb-0">
                            @foreach($entry['fields'] as $change)
                                <dt>{{ $change['label'] }}</dt>
                                <dd>{{ is_bool($change['old']) ? ($change['old'] ? 'Yes' : 'No') : ($change['old'] ?? 'Not set') }} &rarr; {{ is_bool($change['new']) ? ($change['new'] ? 'Yes' : 'No') : ($change['new'] ?? 'Not set') }}</dd>
                            @endforeach
                        </dl>
                    @endif
                    @foreach($entry['documents'] as $change)
                        <div class="mt-2 text-break">
                            <strong>{{ ucwords(str_replace('-', ' ', $change['type'])) }}</strong>: {{ $change['name'] }}
                            <a href="{{ ($portal ?? false) ? route('portal.tokens.documents.download', ['token' => $token->id, 'document' => $change['document_id']]) : route('documents.download', $change['document_id']) }}">Version {{ $change['version'] }}</a>
                            @if($change['replaced_version'])
                                (replaced <a href="{{ ($portal ?? false) ? route('portal.tokens.documents.download', ['token' => $token->id, 'document' => $change['replaced_document_id']]) : route('documents.download', $change['replaced_document_id']) }}">version {{ $change['replaced_version'] }}</a>)
                            @endif
                        </div>
                    @endforeach
                </details>
            @endif
        </div>
    @empty
        <p class="text-secondary mb-0">No token activity has been recorded.</p>
    @endforelse
</div>
