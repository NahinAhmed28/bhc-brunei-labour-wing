@extends('layouts.app')

@section('title', $worker->full_name)

@section('content')
    @php
        $canEdit = auth()->user()->hasAnyRole('super-admin', 'administrator', 'data-entry');
        $canRemoveDocuments = auth()->user()->hasAnyRole('super-admin', 'administrator');
        $bhcNumber = $worker->token?->bhc_number ?? $worker->source_bhc_no;
        $date = fn ($value, string $empty = '—') => $value ? $value->format('d M Y') : $empty;
        $badge = fn (?string $value) => match ($value) {
            'received', 'complete', 'cleared', 'departed', 'submitted' => 'status-success',
            'in-progress', 'processing', 'booked' => 'status-info',
            'rejected', 'failed', 'cancelled', 'returned' => 'status-danger',
            'pending' => 'status-warning',
            default => '',
        };
        $documentGroups = $worker->documents->sortByDesc('version')->groupBy('type');
    @endphp

    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <a class="small text-decoration-none" href="{{ route('workers.index') }}"><i class="bi bi-arrow-left me-1"></i>BHC Workers List</a>
            <div class="page-eyebrow mt-3"><x-bhc-token-link :number="$bhcNumber" :tokens="$bhcTokens" fallback="BHC number pending" /> · <x-token-link :token="$worker->token" :tokens="$bhcTokens" /></div>
            <h1 class="page-title">{{ $worker->full_name }}</h1>
            <p class="page-lead mb-0">Passport {{ $worker->passport_number }}</p>
        </div>
        <div class="d-flex gap-2">
            @if($canEdit)
                <a class="btn btn-primary" href="{{ route('workers.edit', $worker) }}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit worker</a>
            @endif
            <div class="dropdown">
                <button class="btn btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown">Letters</button>
                <div class="dropdown-menu dropdown-menu-end">
                    <a class="dropdown-item" href="{{ route('workers.letter', [$worker, 'd1']) }}">Download updated D1 letter</a>
                    <a class="dropdown-item" href="{{ route('workers.letter', [$worker, 'confirmation']) }}">Download confirmation letter</a>
                </div>
            </div>
        </div>
    </div>

    @if($bhcTokens->count() > 1)
        <div class="alert alert-warning mb-4" data-bhc-token-fallback role="status" hidden>
            <p>Your browser blocked some token tabs. Allow pop-ups for this site or open each token below.</p>
            <ul class="mb-0">
                @foreach($bhcTokens as $bhcToken)
                    <li><a href="{{ route('tokens.show', $bhcToken) }}" target="_blank" rel="noopener noreferrer">{{ $bhcToken->token_number }}</a></li>
                @endforeach
            </ul>
        </div>
    @endif

    @php
        // Sections follow the Applicant Entry order (Worker Info → Update Details → Update Tracking Status).
        // Personal/passport and employment details are not used for workers; their columns are kept, not shown.
        // Each row: [label, value, column class, html?].
        $sections = [
            'applicant-info' => ['Worker Info', [
                ['Token No.', null, 'col-sm-6 col-lg-4', 'token'],
                ['BHC No.', null, 'col-sm-6 col-lg-4', 'bhc'],
                ['Applicant Name', $worker->full_name],
                ['Passport No.', $worker->passport_number],
                ['Agency Name', $worker->token?->agency?->name ?? $worker->source_agency_name ?: '—'],
                ['Company Name', $worker->token?->company?->name ?? $worker->source_company_name ?: '—'],
                ['Flight Date', $date($worker->flight_date, 'Not booked')],
            ]],
            'update-details' => ['Update Details', [
                ['Phone Number', $worker->phone ?: '—'],
                ['Registration No.', $worker->registration_number ?: '—'],
                ['Registration Date', $date($worker->registration_date, 'Not registered')],
                ['Email', $worker->email ?: '—'],
            ]],
            'tracking-status' => ['Update Tracking Status', [
                ['IC Card Received', null, 'col-sm-6 col-lg-4', 'ic'],
                ['Insurance Received', null, 'col-sm-6 col-lg-4', 'insurance'],
                ['Tracking Status', null, 'col-sm-6 col-lg-4', 'status:tracking_status'],
                ['Visa Status', null, 'col-sm-6 col-lg-4', 'status:visa_status'],
                ['Flight Status', null, 'col-sm-6 col-lg-4', 'status:flight_status'],
                ['Medical Status', null, 'col-sm-6 col-lg-4', 'status:medical_status'],
                ['BOESL Status', null, 'col-sm-6 col-lg-4', 'status:boesl_status'],
                ['Remarks', $worker->remarks ?: '—', 'col-12'],
            ]],
        ];
    @endphp

    <div class="row g-4">
        <div class="col-xl-8">
            @foreach($sections as $sectionId => [$sectionTitle, $rows])
                <section class="card mb-4" id="{{ $sectionId }}" aria-labelledby="{{ $sectionId }}-title">
                    <div class="card-header bg-white p-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <h2 class="section-title mb-0" id="{{ $sectionId }}-title">{{ $sectionTitle }}</h2>
                        <div class="d-flex gap-2">
                            @if($sectionId === 'tracking-status' && $canEdit && $worker->registration_date === null)
                                <form method="post" action="{{ route('workers.mark-registered', $worker) }}" data-confirm="Mark this worker as registered today?">
                                    @csrf
                                    <button class="btn btn-sm btn-outline-primary"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Mark registered</button>
                                </form>
                            @endif
                            @if($canEdit)
                                <a class="btn btn-sm btn-light" href="{{ route('workers.edit', $worker) }}#{{ $sectionId }}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit<span class="visually-hidden"> {{ $sectionTitle }}</span></a>
                            @endif
                        </div>
                    </div>
                    <div class="card-body p-4">
                        <div class="row g-4">
                            @foreach($rows as $row)
                                @php
                                    [$label, $value] = $row;
                                    $col = $row[2] ?? 'col-sm-6 col-lg-4';
                                    $kind = $row[3] ?? null;
                                @endphp
                                <div class="{{ $col }}">
                                    <div class="detail-label">{{ $label }}</div>
                                    <div class="detail-value">
                                        @if($kind === 'token')
                                            <x-token-link :token="$worker->token" :tokens="$bhcTokens" />
                                        @elseif($kind === 'bhc')
                                            <x-bhc-token-link :number="$bhcNumber" :tokens="$bhcTokens" />
                                        @elseif($kind === 'ic')
                                            <span class="status {{ $badge($worker->ic_status) }}">{{ \App\Models\Worker::optionLabel($worker->ic_status) }}</span>
                                            @if($worker->ic_received_date)<span class="small text-secondary ms-1">{{ $date($worker->ic_received_date) }}</span>@endif
                                        @elseif($kind === 'insurance')
                                            <span class="status {{ $badge($worker->insurance_status) }}">{{ \App\Models\Worker::optionLabel($worker->insurance_status) }}</span>
                                            @if($worker->insurance_date)<span class="small text-secondary ms-1">{{ $date($worker->insurance_date) }}</span>@endif
                                        @elseif($kind && str_starts_with($kind, 'status:'))
                                            @php($field = substr($kind, 7))
                                            <span class="status {{ $badge($worker->$field) }}">{{ \App\Models\Worker::optionLabel($worker->$field) }}</span>
                                        @else
                                            <span style="white-space: pre-line">{{ $value }}</span>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endforeach

            <section class="card" id="documents" aria-labelledby="documents-title">
                <div class="card-header bg-white p-4">
                    <h2 class="section-title mb-0" id="documents-title">Documents</h2>
                </div>
                <div class="card-body p-4">
                    @php($uploadErrors = $errors->getBag('documentUpload'))
                    <div class="list-group list-group-flush mb-4">
                        @forelse($documentGroups as $type => $versions)
                            @php($current = $versions->first())
                            @php($formKey = 'replace-'.$type)
                            <div class="list-group-item px-0 py-3">
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                    <div>
                                        <strong>{{ \App\Models\Worker::DOCUMENT_TYPES[$type] ?? ucwords(str_replace('-', ' ', $type)) }}</strong>
                                        <span class="badge text-bg-light ms-1">v{{ $current->version }}</span>
                                        <small class="d-block text-secondary">{{ $current->original_name }} · {{ number_format($current->size / 1024, 1) }} KB · {{ $current->created_at->format('d M Y') }}{{ $current->uploader ? ' · '.$current->uploader->name : '' }}</small>
                                    </div>
                                    <div class="d-flex flex-wrap gap-2">
                                        @if($current->mime_type === 'application/pdf' || in_array($current->mime_type, ['image/jpeg', 'image/png'], true))
                                            <a class="btn btn-sm btn-light" href="{{ route('documents.preview', $current) }}" target="_blank" rel="noopener noreferrer"><i class="bi bi-eye me-1" aria-hidden="true"></i>View</a>
                                        @endif
                                        <a class="btn btn-sm btn-light" href="{{ route('documents.download', $current) }}"><i class="bi bi-download me-1" aria-hidden="true"></i>Download</a>
                                        @if($canEdit)
                                            <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#{{ $formKey }}" aria-expanded="{{ old('form_key') === $formKey ? 'true' : 'false' }}" aria-controls="{{ $formKey }}"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Replace</button>
                                        @endif
                                        @if($canRemoveDocuments)
                                            <form method="post" action="{{ route('documents.destroy', [$worker, $current]) }}" data-confirm="Remove this document{{ $versions->count() > 1 ? ' and all '.$versions->count().' versions' : '' }}?">
                                                @csrf
                                                @method('delete')
                                                <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash me-1" aria-hidden="true"></i>Remove</button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                                @if($canEdit)
                                    <form class="collapse mt-3{{ old('form_key') === $formKey ? ' show' : '' }}" id="{{ $formKey }}" method="post" enctype="multipart/form-data" action="{{ route('documents.store', $worker) }}">
                                        @csrf
                                        <input type="hidden" name="type" value="{{ $type }}">
                                        <input type="hidden" name="form_key" value="{{ $formKey }}">
                                        <div class="row g-2">
                                            <div class="col-md-8">
                                                <label class="visually-hidden" for="{{ $formKey }}-file">Replacement file</label>
                                                <input class="form-control{{ old('form_key') === $formKey && $uploadErrors->has('file') ? ' is-invalid' : '' }}" id="{{ $formKey }}-file" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png" required>
                                                @if(old('form_key') === $formKey && $uploadErrors->has('file'))<div class="invalid-feedback">{{ $uploadErrors->first('file') }}</div>@endif
                                                <div class="form-text">PDF, JPG or PNG, up to {{ \App\Models\Worker::DOCUMENT_MAX_KB / 1024 }} MB. The current file is kept as an earlier version.</div>
                                            </div>
                                            <div class="col-md-4"><button class="btn btn-primary w-100">Upload replacement</button></div>
                                        </div>
                                    </form>
                                @endif
                                @if($versions->count() > 1)
                                    <details class="mt-2 small">
                                        <summary class="text-secondary">Earlier versions ({{ $versions->count() - 1 }})</summary>
                                        <ul class="list-unstyled mt-2 mb-0">
                                            @foreach($versions->slice(1) as $older)
                                                <li><a href="{{ route('documents.download', $older) }}">v{{ $older->version }} · {{ $older->original_name }}</a> <span class="text-secondary">· {{ $older->created_at->format('d M Y') }}</span></li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                            </div>
                        @empty
                            <p class="text-secondary mb-0">No documents uploaded.</p>
                        @endforelse
                    </div>

                    @if($canEdit)
                        @php($isNewForm = old('form_key', 'new') === 'new')
                        <form method="post" enctype="multipart/form-data" action="{{ route('documents.store', $worker) }}">
                            @csrf
                            <input type="hidden" name="form_key" value="new">
                            <h3 class="h6 mb-2">Upload a document</h3>
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <label class="visually-hidden" for="document-type">Document type</label>
                                    <select class="form-select{{ $isNewForm && $uploadErrors->has('type') ? ' is-invalid' : '' }}" id="document-type" name="type" required>
                                        @foreach(\App\Models\Worker::DOCUMENT_TYPES as $key => $label)
                                            <option value="{{ $key }}" @selected($isNewForm && old('type') === $key)>{{ $label }}{{ $documentGroups->has($key) ? ' (replace)' : '' }}</option>
                                        @endforeach
                                    </select>
                                    @if($isNewForm && $uploadErrors->has('type'))<div class="invalid-feedback">{{ $uploadErrors->first('type') }}</div>@endif
                                </div>
                                <div class="col-md-5">
                                    <label class="visually-hidden" for="document-file">File</label>
                                    <input class="form-control{{ $isNewForm && $uploadErrors->has('file') ? ' is-invalid' : '' }}" id="document-file" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png" required>
                                    @if($isNewForm && $uploadErrors->has('file'))<div class="invalid-feedback">{{ $uploadErrors->first('file') }}</div>@endif
                                    <div class="form-text">PDF, JPG or PNG, up to {{ \App\Models\Worker::DOCUMENT_MAX_KB / 1024 }} MB.</div>
                                </div>
                                <div class="col-md-3"><button class="btn btn-outline-primary w-100">Upload</button></div>
                            </div>
                        </form>
                    @endif
                </div>
            </section>
        </div>

        <div class="col-xl-4">
            <section class="card mb-4" aria-labelledby="record-info-title">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0" id="record-info-title">Read-Only Info</h2></div>
                <div class="card-body p-4">
                    <div class="row g-3">
                        <div class="col-6"><div class="detail-label">Token</div><div class="detail-value"><x-token-link :token="$worker->token" :tokens="$bhcTokens" fallback="Not linked" /></div></div>
                        <div class="col-6"><div class="detail-label">Applicant Entry ID</div><div class="detail-value">{{ $worker->applicant_entry_id ?? '—' }}</div></div>
                        <div class="col-6"><div class="detail-label">Last synced</div><div class="detail-value">{{ $worker->applicant_entry_synced_at?->format('d M Y, H:i') ?? '—' }}</div></div>
                        <div class="col-6"><div class="detail-label">Last updated</div><div class="detail-value">{{ $worker->updated_at?->format('d M Y, H:i') ?? '—' }}</div></div>
                        @if($worker->applicant_entry_id)
                            <div class="col-12" data-applicant-entry-push>
                                <div class="detail-label">BHC edits sent to Applicant Entry</div>
                                <div class="detail-value">
                                    @switch($worker->applicant_entry_push_status)
                                        @case('pending')
                                            <span class="status status-warning">Waiting to send</span>
                                            <span class="small text-secondary d-block mt-1">{{ collect((array) $worker->applicant_entry_push_fields)->map(fn ($field) => ucwords(str_replace('_', ' ', $field)))->implode(', ') }}</span>
                                            @break
                                        @case('failed')
                                            <span class="status status-danger">Not sent</span>
                                            <span class="small text-secondary d-block mt-1">{{ $worker->applicant_entry_push_error }}</span>
                                            @break
                                        @case('synced')
                                            <span class="status status-success">Sent</span>
                                            <span class="small text-secondary ms-1">{{ $worker->applicant_entry_pushed_at?->format('d M Y, H:i') }}</span>
                                            @break
                                        @default
                                            <span class="text-secondary">No edits sent yet</span>
                                    @endswitch
                                </div>
                            </div>
                        @endif
                    </div>
                </div>
            </section>
            {{-- One entry per save (rows that share an audit entry), newest first. --}}
            @php($historyEvents = $worker->changeHistories->groupBy(fn ($change) => $change->audit_log_id ?? 'row-'.$change->id))
            @php($historyStartedAt = $worker->changeHistories->min('created_at'))
            @php($earlierStatusChanges = $historyStartedAt ? $worker->statusHistories->where('created_at', '<', $historyStartedAt) : $worker->statusHistories)
            <section class="card" id="history" aria-labelledby="history-title">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0" id="history-title">Edit history</h2></div>
                <div class="card-body p-4">
                    <div class="timeline">
                        @forelse($historyEvents as $changes)
                            @php($first = $changes->first())
                            <div class="timeline-item" data-history-event>
                                <strong>{{ \App\Services\WorkerHistoryService::ACTION_LABELS[$first->action] ?? ucfirst(str_replace('-', ' ', $first->action)) }}</strong>
                                <div class="small text-secondary">{{ $first->user?->name ?? 'System' }} · {{ $first->created_at->format('d M Y, H:i') }}</div>
                                @if($first->field !== 'record')
                                    <ul class="list-unstyled small mt-1 mb-0">
                                        @foreach($changes as $change)
                                            <li class="mt-1">
                                                <span class="fw-semibold">{{ \App\Services\WorkerHistoryService::fieldLabel($change->field) }}:</span>
                                                <span class="text-secondary text-decoration-line-through" style="white-space: pre-line">{{ \Illuminate\Support\Str::limit(\App\Services\WorkerHistoryService::displayValue($change->field, $change->old_value), 160) }}</span>
                                                <span aria-label="changed to">→</span>
                                                <span style="white-space: pre-line">{{ \Illuminate\Support\Str::limit(\App\Services\WorkerHistoryService::displayValue($change->field, $change->new_value), 160) }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                            </div>
                        @empty
                            <p class="text-secondary mb-0">No edits recorded yet.</p>
                        @endforelse
                    </div>
                    @if($earlierStatusChanges->isNotEmpty())
                        <details class="mt-3 small">
                            <summary class="text-secondary">Earlier status changes ({{ $earlierStatusChanges->count() }})</summary>
                            <div class="timeline mt-2">
                                @foreach($earlierStatusChanges as $h)
                                    <div class="timeline-item">
                                        <strong>{{ ucwords(str_replace('_', ' ', $h->field)) }}</strong>
                                        <div class="small">{{ ucfirst($h->previous_value ?: 'unset') }} → {{ ucfirst($h->new_value ?: 'unset') }}</div>
                                        <div class="small text-secondary">{{ $h->user?->name ?? 'System' }} · {{ $h->created_at->format('d M Y, H:i') }}</div>
                                    </div>
                                @endforeach
                            </div>
                        </details>
                    @endif
                </div>
            </section>
        </div>
    </div>
@endsection
