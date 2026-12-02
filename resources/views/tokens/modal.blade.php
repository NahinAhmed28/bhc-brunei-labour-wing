<div class="modal-header token-modal-header">
    <div>
        <div class="page-eyebrow">Token dossier</div>
        <h2 class="modal-title" id="tokenDetailsModalLabel">{{ $token->token_number }}</h2>
        @if($token->isPortalSubmission())<span class="badge text-bg-info">Submitted by agency</span>@endif
        <p class="mb-0">{{ $token->company->name }} · {{ $token->agency->name }}</p>
    </div>
    <button class="btn-close btn-close-white" type="button" data-bs-dismiss="modal" aria-label="Close token details"></button>
</div>

<div class="modal-body p-0">
    <div class="row g-0 token-modal-layout">
        <div class="col-lg-7 token-modal-details">
            <section class="token-modal-section">
                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <h3 class="token-modal-section-title mb-0">Submission details</h3>
                    <span class="status {{ \App\Models\Token::statusBadge($token->file_status) }}" title="Token status">
                        Token {{ \App\Models\Token::statusLabel($token->file_status) }}
                    </span>
                </div>
                <dl class="token-detail-grid mb-0">
                    @foreach([
                        ['Token category', $token->category->name],
                        ['Company', $token->company->name],
                        ['Agency', $token->agency->name],
                        ['File holder', $token->currentHolder?->name ?: 'Unassigned'],
                        ['Received on', $token->received_on->format('d M Y')],
                        [$token->isVA() ? 'Required visa attestations' : ($token->isChangePreWorker() ? 'Workers requiring change' : 'Demanded workers'), number_format($token->required_visa_attestation ?? $token->required_worker_changes ?? $token->demanded_workers ?? 0)],
                        ['Approved workers', number_format($token->approved_workers)],
                        ['Pre selected worker', $token->pre_selected ? 'Yes' : 'No'],
                        ...($token->supportsRecommendedWorkers() ? [['Recommended workers', $token->recommended_workers ?? 'Not given']] : []),
                        ['BHC number', $token->bhc_number ?: 'Pending'],
                    ] as [$label, $value])
                        <div>
                            <dt>{{ $label }}</dt>
                            <dd>{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            <section class="token-modal-section">
                <h3 class="token-modal-section-title">Processing details</h3>
                <dl class="token-detail-grid mb-0">
                    @foreach([
                        ['Send to BOESL', \App\Models\Token::boeslLabel($token->boesl_status)],
                        ['Token status', \App\Models\Token::statusLabel($token->file_status)],
                        ['BOESL date', $token->boesl_date?->format('d M Y') ?: 'Not recorded'],
                        ['Received by', $token->received_by ?: 'Not recorded'],
                        ['Visa status', ucwords(str_replace('-', ' ', $token->visa_status))],
                        ['Site visit required', $token->site_visit_required ? 'Yes' : 'No'],
                        ['Site visit date', $token->site_visit_date?->format('d M Y') ?: 'Not recorded'],
                        ['Site visit by', $token->site_visit_by ?: 'Not recorded'],
                        ['Cancelled at', $token->cancelled_at?->format('d M Y, H:i') ?: 'Not cancelled'],
                    ] as [$label, $value])
                        <div>
                            <dt>{{ $label }}</dt>
                            <dd>{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>
                <div class="token-modal-note mt-3">
                    <span>Remarks</span>
                    <p class="mb-0">{{ $token->remarks ?: 'No remarks recorded.' }}</p>
                </div>
                @if($token->portal_notes)
                    <div class="token-modal-note mt-3">
                        <span>Note / Description from agency</span>
                        <p class="mb-0 text-break" style="white-space: pre-line">{{ $token->portal_notes }}</p>
                    </div>
                @endif
            </section>

            @include('tokens.partials.required-documents', ['checklistRows' => $checklistRows, 'variant' => 'modal'])

            @php
                $tokenWorkers = $token->workers;
                $workerStats = [
                    ['Registered', $tokenWorkers->whereNotNull('registration_date')->count(), ['registered' => 'yes'], 'bi-person-check'],
                    ['IC received', $tokenWorkers->where('ic_status', 'received')->count(), ['ic' => 'yes'], 'bi-person-vcard'],
                    ['Insurance received', $tokenWorkers->where('insurance_status', 'received')->count(), ['insurance' => 'yes'], 'bi-shield-check'],
                    ['Departed', $tokenWorkers->where('flight_status', 'departed')->count(), ['flight_status' => 'departed'], 'bi-airplane'],
                ];
            @endphp
            <section class="token-modal-section">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                    <h3 class="token-modal-section-title mb-0">Workers</h3>
                    <span class="token-modal-count" title="Workers linked to this token">{{ $tokenWorkers->count() }}</span>
                </div>
                @if($tokenWorkers->isEmpty())
                    <p class="text-secondary mb-0">No workers are linked to this token yet.</p>
                @else
                    <a class="token-workers-link" href="{{ route('workers.index', ['token' => $token->id]) }}">
                        <span class="token-workers-link-total">
                            <strong>{{ number_format($tokenWorkers->count()) }}</strong>
                            <span>
                                {{ $tokenWorkers->count() === 1 ? 'worker' : 'workers' }} linked
                                @if($token->approved_workers)
                                    <small>of {{ number_format($token->approved_workers) }} approved</small>
                                @endif
                            </span>
                        </span>
                        <span class="token-workers-link-cta">Open in Workers List<i class="bi bi-arrow-right" aria-hidden="true"></i></span>
                    </a>
                    <div class="token-worker-stats">
                        @foreach($workerStats as [$label, $count, $filter, $icon])
                            <a class="token-worker-stat" href="{{ route('workers.index', ['token' => $token->id] + $filter) }}" title="{{ $label }}: show these workers in the Workers List">
                                <i class="bi {{ $icon }}" aria-hidden="true"></i>
                                <strong>{{ number_format($count) }}</strong>
                                <span>{{ $label }}</span>
                            </a>
                        @endforeach
                    </div>
                @endif
            </section>

            <section class="token-modal-section">
                @if($token->isPortalSubmission() || $token->activities->isNotEmpty())
                    <h3 class="token-modal-section-title">Full token history</h3>
                    @include('tokens.partials.timeline', ['portal' => false])
                @else
                <h3 class="token-modal-section-title">Status history</h3>
                @include('tokens.partials.status-history', ['itemClass' => 'token-history-item', 'marker' => true])
            </section>

            <section class="token-modal-section">
                <h3 class="token-modal-section-title">File transfer history</h3>
                @forelse($token->transferHistories as $history)
                    <div class="token-history-item">
                        <span class="token-history-marker" aria-hidden="true"></span>
                        <div>
                            <strong>{{ $history->previousHolder?->name ?: 'Unassigned' }} to {{ $history->newHolder?->name ?: 'Unassigned' }}</strong>
                            <div class="small text-secondary">{{ $history->transferred_at->format('d M Y, H:i') }} &middot; Transferred by {{ $history->transferredBy->name }}</div>
                            @if($history->remarks)<div class="small mt-1">{{ $history->remarks }}</div>@endif
                        </div>
                    </div>
                @empty
                    <p class="text-secondary mb-0">No file transfer has been recorded.</p>
                @endforelse
                @endif
            </section>

            <section class="token-modal-section">
                <div class="d-flex align-items-center justify-content-between gap-2 mb-3">
                    <h3 class="token-modal-section-title mb-0">Documents</h3>
                    <span class="token-modal-count">{{ $token->documents->count() }}</span>
                </div>
                @forelse($token->documents as $document)
                    <div class="token-related-row">
                        <div>
                            <strong>{{ $document->original_name }}</strong>
                            <div class="small text-secondary">{{ ucwords(str_replace('-', ' ', $document->type)) }} · Version {{ $document->version }}</div>
                        </div>
                        <a class="btn btn-sm btn-light" href="{{ route('documents.download', $document) }}"><i class="bi bi-download me-1" aria-hidden="true"></i>Download</a>
                    </div>
                @empty
                    <p class="text-secondary mb-0">No token documents have been uploaded.</p>
                @endforelse
            </section>

            <section class="token-modal-section token-modal-audit">
                <h3 class="token-modal-section-title">Record information</h3>
                <dl class="token-detail-grid mb-0">
                    <div><dt>Created by</dt><dd>{{ $token->creator->name }}</dd></div>
                    <div><dt>Created at</dt><dd>{{ $token->created_at->format('d M Y, H:i') }}</dd></div>
                    <div><dt>Last updated by</dt><dd>{{ $token->updater?->name ?: 'System' }}</dd></div>
                    <div><dt>Last updated at</dt><dd>{{ $token->updated_at->format('d M Y, H:i') }}</dd></div>
                </dl>
            </section>
        </div>

        <aside class="col-lg-5 token-document-pane" aria-label="Official document previews">
            <div class="token-document-pane-header">
                <span class="detail-label">Official attachments</span>
                <strong>Confirmation and demand letters</strong>
                <p class="mb-0">Preview or download the letters attached to this token.</p>
            </div>

            @foreach(['confirmation-letter' => 'Confirmation Letter', 'demand-letter' => 'Demand Letter'] as $type => $label)
                @php($documents = $tokenDocuments->get($type, collect()))

                @forelse($documents as $document)
                    <section class="token-document-slot">
                        <div class="token-document-slot-header">
                            <div>
                                <span class="token-document-kicker">Version {{ $document->version }}</span>
                                <h3>{{ $label }}</h3>
                            </div>
                            <a class="btn btn-sm btn-light" href="{{ route('documents.download', $document) }}">
                                <i class="bi bi-download me-1" aria-hidden="true"></i>Download
                            </a>
                        </div>

                        <div class="token-document-preview">
                            @if(str_starts_with($document->mime_type, 'image/'))
                                <img src="{{ route('documents.preview', $document) }}" alt="Preview of {{ $label }} for {{ $token->token_number }}">
                            @else
                                <iframe src="{{ route('documents.preview', $document) }}" title="Preview of {{ $label }} for {{ $token->token_number }}"></iframe>
                            @endif
                        </div>
                        <p class="token-document-filename mb-0">{{ $document->original_name }} · {{ number_format($document->size / 1024, 1) }} KB</p>
                    </section>
                @empty
                    <section class="token-document-slot">
                        <div class="token-document-empty">
                            <i class="bi bi-file-earmark-arrow-up" aria-hidden="true"></i>
                            <p class="mb-0">No {{ strtolower($label) }} has been uploaded.</p>
                        </div>
                    </section>
                @endforelse

            @endforeach
        </aside>
    </div>
</div>

<div class="modal-footer">
    <button class="btn btn-light" type="button" data-bs-dismiss="modal">Close</button>
    <a class="btn btn-outline-primary" href="{{ route('tokens.pdf', $token) }}" target="_blank" rel="noopener">
        <i class="bi bi-file-pdf me-2" aria-hidden="true"></i>View PDF
    </a>
    @if(auth()->user()->hasAnyRole('super-admin', 'administrator'))
        <a class="btn btn-primary" href="{{ route('tokens.edit', $token) }}"><i class="bi bi-pencil-square me-2" aria-hidden="true"></i>Edit token</a>
    @endif
</div>
