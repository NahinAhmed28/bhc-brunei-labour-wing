{{-- Worker details pop-up for the worker list. Loaded into the shared modal shell (layouts.app). --}}
@php
    $canEdit = auth()->user()->hasAnyRole('super-admin', 'administrator', 'data-entry');
    $bhcNumber = $worker->token?->bhc_number ?? $worker->source_bhc_no;
    $date = fn ($value, string $empty = '—') => $value ? $value->format('d M Y') : $empty;
    $badge = fn (?string $value) => match ($value) {
        'received', 'complete', 'cleared', 'departed', 'submitted' => 'status-success',
        'in-progress', 'processing', 'booked' => 'status-info',
        'rejected', 'failed', 'cancelled', 'returned' => 'status-danger',
        'pending' => 'status-warning',
        default => '',
    };
    $status = fn (string $field) => '<span class="status '.$badge($worker->$field).'">'.e(\App\Models\Worker::optionLabel($worker->$field)).'</span>';
    $documentGroups = $worker->documents->sortByDesc('version')->groupBy('type');
    $historyEvents = $worker->changeHistories->groupBy(fn ($change) => $change->audit_log_id ?? 'row-'.$change->id)->take(5);
@endphp
<div class="modal-header token-modal-header">
    <div>
        <div class="page-eyebrow">Worker details</div>
        <h2 class="modal-title" id="tokenDetailsModalLabel">{{ $worker->full_name }}</h2>
        <p class="mb-0">Passport {{ $worker->passport_number }} · <x-token-link class="link-light" :token="$worker->token" :tokens="$bhcTokens" /></p>
    </div>
    <button class="btn-close btn-close-white" type="button" data-bs-dismiss="modal" aria-label="Close worker details"></button>
</div>

<div class="modal-body p-0">
    <div class="row g-0 token-modal-layout">
        <div class="col-lg-7 token-modal-details">
            @foreach([
                ['Worker Info', [
                    ['Token No.', 'token'],
                    ['BHC No.', 'bhc'],
                    ['Applicant Name', e($worker->full_name)],
                    ['Passport No.', e($worker->passport_number)],
                    ['Agency Name', e($worker->token?->agency?->name ?? $worker->source_agency_name ?: '—')],
                    ['Company Name', e($worker->token?->company?->name ?? $worker->source_company_name ?: '—')],
                    ['Flight Date', e($date($worker->flight_date, 'Not booked'))],
                ]],
                ['Update Details', [
                    ['Phone Number', e($worker->phone ?: '—')],
                    ['Registration No.', e($worker->registration_number ?: '—')],
                    ['Registration Date', e($date($worker->registration_date, 'Not registered'))],
                    ['Email', e($worker->email ?: '—')],
                ]],
                ['Tracking Status', [
                    ['IC Card Received', $status('ic_status').($worker->ic_received_date ? ' <span class="small text-secondary">'.e($date($worker->ic_received_date)).'</span>' : '')],
                    ['Insurance Received', $status('insurance_status').($worker->insurance_date ? ' <span class="small text-secondary">'.e($date($worker->insurance_date)).'</span>' : '')],
                    ['Tracking Status', $status('tracking_status')],
                    ['Visa Status', $status('visa_status')],
                    ['Flight Status', $status('flight_status')],
                    ['Medical Status', $status('medical_status')],
                    ['BOESL Status', $status('boesl_status')],
                ]],
            ] as [$title, $rows])
                <section class="token-modal-section">
                    <h3 class="token-modal-section-title mb-3">{{ $title }}</h3>
                    <dl class="token-detail-grid mb-0">
                        @foreach($rows as [$label, $html])
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd>@if($html === 'token')<x-token-link :token="$worker->token" :tokens="$bhcTokens" fallback="Not linked" />@elseif($html === 'bhc')<x-bhc-token-link :number="$bhcNumber" :tokens="$bhcTokens" fallback="Pending" />@else{!! $html !!}@endif</dd>
                            </div>
                        @endforeach
                    </dl>
                    @if($title === 'Tracking Status' && $worker->remarks)
                        <div class="mt-3"><div class="small text-secondary">Remarks</div><div style="white-space: pre-line">{{ $worker->remarks }}</div></div>
                    @endif
                </section>
            @endforeach
        </div>

        <div class="col-lg-5 token-modal-details">
            <section class="token-modal-section">
                <h3 class="token-modal-section-title mb-3">Documents</h3>
                <ul class="list-unstyled mb-0">
                    @forelse($documentGroups as $type => $versions)
                        @php($current = $versions->first())
                        <li class="mb-2">
                            <strong>{{ \App\Models\Worker::DOCUMENT_TYPES[$type] ?? ucwords(str_replace('-', ' ', $type)) }}</strong> <span class="badge text-bg-light">v{{ $current->version }}</span>
                            <div class="small">
                                @if($current->mime_type === 'application/pdf' || in_array($current->mime_type, ['image/jpeg', 'image/png'], true))
                                    <a href="{{ route('documents.preview', $current) }}" target="_blank" rel="noopener noreferrer">View</a> ·
                                @endif
                                <a href="{{ route('documents.download', $current) }}">Download</a>
                            </div>
                        </li>
                    @empty
                        <li class="text-secondary">No documents uploaded.</li>
                    @endforelse
                </ul>
            </section>

            <section class="token-modal-section">
                <h3 class="token-modal-section-title mb-3">Recent edits</h3>
                @forelse($historyEvents as $changes)
                    @php($first = $changes->first())
                    <div class="mb-2 small">
                        <strong>{{ \App\Services\WorkerHistoryService::ACTION_LABELS[$first->action] ?? ucfirst(str_replace('-', ' ', $first->action)) }}</strong>
                        <span class="text-secondary">· {{ $first->user?->name ?? 'System' }} · {{ $first->created_at->format('d M Y, H:i') }}</span>
                        @if($first->field !== 'record')
                            <div class="text-secondary">{{ $changes->map(fn ($change) => \App\Services\WorkerHistoryService::fieldLabel($change->field))->implode(', ') }}</div>
                        @endif
                    </div>
                @empty
                    <p class="text-secondary small mb-0">No edits recorded yet.</p>
                @endforelse
            </section>

            <section class="token-modal-section">
                <dl class="token-detail-grid mb-0">
                    <div><dt>Applicant Entry ID</dt><dd>{{ $worker->applicant_entry_id ?? '—' }}</dd></div>
                    <div><dt>Last updated</dt><dd>{{ $worker->updated_at?->format('d M Y, H:i') ?? '—' }}</dd></div>
                </dl>
            </section>
        </div>
    </div>
</div>

<div class="modal-footer">
    <a class="btn btn-light" href="{{ route('workers.show', $worker) }}"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open full page</a>
    @if($canEdit)
        <a class="btn btn-primary" href="{{ route('workers.edit', $worker) }}"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit worker</a>
    @endif
</div>
