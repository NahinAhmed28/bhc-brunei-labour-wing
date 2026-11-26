@php($canEdit = auth()->user()->hasAnyRole('super-admin', 'administrator', 'data-entry'))
<div class="px-4 py-3 border-bottom bg-body-tertiary" aria-live="polite">
    <strong>{{ number_format($workers->total()) }}</strong> {{ $workers->total() === 1 ? 'worker' : 'workers' }} found for the current filters.
</div>

<div class="table-responsive">
    <table class="table table-hover mb-0">
        <thead>
        <tr>
            <th class="ps-4">Worker Info</th>
            <th>Token No.</th>
            <th>BHC No.</th>
            <th>Agency / Company</th>
            <th>Flight Date</th>
            <th>Registration Date</th>
            <th>Mark Registered</th>
            <th>IC / Insurance</th>
            <th class="pe-4">Actions</th>
        </tr>
        </thead>
        <tbody>
        @forelse($workers as $worker)
            {{-- Click or Enter: details pop-up. Ctrl/Cmd/Shift or middle click: full page in a new tab. --}}
            <tr class="row-link token-row" tabindex="0" data-row-href="{{ route('workers.show', $worker) }}" data-token-modal-url="{{ route('workers.modal', $worker) }}" data-modal-label="worker" aria-label="Show details for {{ $worker->full_name }}">
                <td class="ps-4">
                    <a class="fw-bold text-decoration-none" href="{{ route('workers.show', $worker) }}" data-token-modal-url="{{ route('workers.modal', $worker) }}" data-modal-label="worker">{{ $worker->full_name }}</a>
                    <div class="small text-secondary">{{ $worker->passport_number }}</div>
                </td>
                <td class="text-nowrap" data-worker-token>
                    @if($worker->token)
                        <x-token-link :token="$worker->token" :tokens="$worker->token->bhc_number ? ($bhcTokens[\App\Services\BhcReferenceService::normalize($worker->token->bhc_number)] ?? null) : null" />
                    @else
                        <span class="text-secondary">Not linked</span>
                    @endif
                </td>
                <td class="text-nowrap" data-worker-bhc>
                    @if($worker->token)
                        @php($bhcNumber = $worker->token->bhc_number)
                        @if($bhcNumber)
                            <x-bhc-token-link :number="$bhcNumber" :tokens="$bhcTokens[\App\Services\BhcReferenceService::normalize($bhcNumber)] ?? collect([$worker->token])" />
                        @else
                            <span class="text-secondary">No BHC No.</span>
                        @endif
                    @else
                        {{ $worker->source_bhc_no ?: '—' }}
                        <div class="small text-secondary">Not linked</div>
                    @endif
                </td>
                <td>{{ ($worker->token?->agency?->name ?? $worker->source_agency_name) }}<div class="small text-secondary">{{ ($worker->token?->company?->name ?? $worker->source_company_name) }}</div></td>
                <td>{{ optional($worker->flight_date)->format('d M Y') ?: '—' }}<div class="small text-secondary">{{ ucfirst($worker->flight_status) }}</div></td>
                <td>{{ optional($worker->registration_date)->format('d M Y') ?: '—' }}<div class="small text-secondary">{{ $worker->registration_number ?: 'Not marked' }}</div></td>
                <td class="text-nowrap" data-worker-mark-registered>
                    @if($worker->registration_date)
                        <span class="status status-success"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Registered</span>
                    @elseif($canEdit)
                        <form method="post" action="{{ route('workers.mark-registered', $worker) }}" data-confirm="Mark {{ $worker->full_name }} as registered today?">
                            @csrf
                            <input type="hidden" name="return_to" value="list">
                            <button class="btn btn-sm btn-outline-primary"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Mark registered</button>
                        </form>
                    @else
                        <span class="status status-warning">Pending</span>
                    @endif
                </td>
                <td><small>IC: {{ ucfirst($worker->ic_status) }}<br>Insurance: {{ ucfirst($worker->insurance_status) }}</small></td>
                <td class="pe-4 text-nowrap">
                    @if($canEdit)
                        <a class="btn btn-sm btn-light" href="{{ route('workers.edit', $worker) }}"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit</a>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="9" class="text-center text-secondary py-5">No workers match these filters.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<x-list-pagination :paginator="$workers" />
