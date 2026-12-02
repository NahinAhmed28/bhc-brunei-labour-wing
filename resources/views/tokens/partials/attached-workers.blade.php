<div class="card">
    <div class="card-header bg-white p-4 d-flex justify-content-between align-items-center">
        <div><h2 class="section-title mb-0">Attached workers</h2><small class="text-secondary">{{ $token->workers->count() }} of {{ $token->approved_workers ?: ($token->demanded_workers ?? $token->required_visa_attestation ?? $token->required_worker_changes ?? 'unlimited') }} permitted</small></div>
        @if(auth()->user()->hasAnyRole('super-admin', 'administrator', 'data-entry'))
            <a class="btn btn-sm btn-primary" href="{{ route('workers.create', ['token_id' => $token->id]) }}">Add worker</a>
        @endif
    </div>
    <div class="table-responsive">
        <table class="table mb-0">
            <thead><tr><th class="ps-4">Worker</th><th>Passport</th><th>Registration</th><th>Visa</th><th class="pe-4">Action</th></tr></thead>
            <tbody>
                @forelse($token->workers as $worker)
                    <tr><td class="ps-4"><strong>{{ $worker->full_name }}</strong></td><td>{{ $worker->passport_number }}</td><td>{{ $worker->registration_number ?: '—' }}</td><td><span class="status">{{ ucfirst($worker->visa_status) }}</span></td><td class="pe-4"><a class="btn btn-sm btn-light" href="{{ route('workers.show', $worker) }}">View</a></td></tr>
                @empty
                    <tr><td colspan="5" class="text-center text-secondary py-4">No workers linked yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
