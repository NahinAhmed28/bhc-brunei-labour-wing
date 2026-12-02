@if(auth()->user()->isAdmin())
    <div class="card mb-4" id="feedback">
        <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Portal feedback</h2></div>
        <div class="card-body p-4">
            @if($token->isAwaitingReceipt())
                <div class="alert alert-info">This portal submission is waiting to be received.</div>
                <form method="post" action="{{ route('tokens.receive', $token) }}" class="mb-4" data-receive-form>
                    @csrf
                    <button class="btn btn-primary">Receive submission</button>
                </form>
            @endif
            @forelse($token->feedback as $feedback)
                <div class="border-bottom pb-3 mb-3">
                    <strong>Feedback round {{ $feedback->round }}</strong>
                    <span class="badge {{ $feedback->resolved_at ? 'text-bg-success' : 'text-bg-warning' }}">{{ $feedback->resolved_at ? 'Resolved' : ($feedback->resubmitted_at ? 'Resubmitted' : 'Action needed') }}</span>
                    <p class="mt-2 mb-1 text-break">{{ $feedback->message }}</p>
                    <div class="small text-secondary">{{ $feedback->creator?->name }} &middot; {{ $feedback->created_at->format('d M Y, H:i') }}</div>
                    @if($feedback->resolved_at)
                        <div class="small text-secondary">Resolved by {{ $feedback->resolver?->name }} &middot; {{ $feedback->resolved_at->format('d M Y, H:i') }}</div>
                    @else
                        <form method="post" action="{{ route('tokens.feedback.resolve', ['token' => $token, 'feedback' => $feedback]) }}" class="mt-2">
                            @csrf @method('patch')
                            <button class="btn btn-sm btn-outline-primary">Mark resolved</button>
                        </form>
                    @endif
                </div>
            @empty
                <p class="text-secondary">No feedback has been sent.</p>
            @endforelse
            <form method="post" action="{{ route('tokens.feedback.store', $token) }}">
                @csrf
                <label for="feedback-message" class="form-label">Feedback message</label>
                <textarea id="feedback-message" class="form-control mb-3" name="message" rows="3" maxlength="5000" required>{{ old('message') }}</textarea>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" id="feedback-return" name="return_token" value="1" @checked(old('return_token'))>
                    <label class="form-check-label" for="feedback-return">Set token status to Returned</label>
                </div>
                <button class="btn btn-primary">Send feedback</button>
                <div class="form-text mt-2">Sending feedback lets the agency edit this token and upload a new demand letter until they resubmit.</div>
            </form>
        </div>
    </div>
@endif
