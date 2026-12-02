@if(auth()->user()->isSuperAdmin() && $token->file_status !== 'cancelled')
    <div class="card border-danger-subtle">
        <div class="card-body">
            <h2 class="section-title text-danger">Cancel token</h2>
            <p class="small text-secondary">The token remains searchable and its history is preserved.</p>
            <form method="post" action="{{ route('tokens.cancel', $token) }}" data-confirm="Cancel this token?">
                @csrf
                <input class="form-control mb-2" name="reason" placeholder="Reason for cancellation" required>
                <button class="btn btn-outline-danger w-100">Cancel token</button>
            </form>
        </div>
    </div>
@endif
