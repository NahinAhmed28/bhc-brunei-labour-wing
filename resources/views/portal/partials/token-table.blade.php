<div class="table-responsive">
    <table class="table mb-0">
        <thead>
            <tr>
                <th class="ps-4" scope="col">Token</th>
                <th scope="col">Company / agency</th>
                <th scope="col">Status</th>
                <th scope="col">Submitted</th>
                <th class="pe-4" scope="col">Action</th>
            </tr>
        </thead>
        <tbody>
            @forelse($tokens as $listedToken)
                <tr>
                    <td class="ps-4">
                        <a class="fw-semibold" href="{{ route('portal.tokens.show', $listedToken) }}">{{ $listedToken->token_number }}</a>
                        <div class="small text-secondary">{{ $listedToken->category?->name }}</div>
                    </td>
                    <td><strong>{{ $listedToken->company?->name ?? 'Company unavailable' }}</strong><div class="small text-secondary">{{ $listedToken->agency?->name ?? 'Agency unavailable' }}</div></td>
                    <td>
                        <span class="status {{ \App\Models\Token::statusBadge($listedToken->file_status) }}">{{ $listedToken->file_status === 'approved' ? 'Accepted by BHC' : \App\Models\Token::statusLabel($listedToken->file_status) }}</span>
                        @if(($listedToken->action_needed_count ?? $listedToken->open_feedback_count) > 0)
                            <div class="mt-1"><span class="status status-warning">Action needed</span></div>
                        @elseif($listedToken->open_feedback_count > 0)
                            <div class="small text-secondary mt-1">Feedback under review</div>
                        @endif
                    </td>
                    <td class="text-nowrap">{{ $listedToken->created_at?->format('d M Y') }}</td>
                    <td class="pe-4"><a class="btn btn-sm btn-outline-primary" href="{{ route('portal.tokens.show', $listedToken) }}" aria-label="View token {{ $listedToken->token_number }}">View token</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="px-4 py-5 text-center text-secondary">No tokens found. <a href="{{ route('portal.tokens.create') }}">Create a new token</a> to submit demand information.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
