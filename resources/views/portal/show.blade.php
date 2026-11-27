@extends('layouts.app')

@section('title', $token->token_number)

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <a class="small text-decoration-none" href="{{ route('portal.tokens.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>My tokens</a>
            <h1 class="page-title mt-3">{{ $token->token_number }}</h1>
            <p class="page-lead mb-0">{{ $token->company?->name }} &middot; {{ $token->agency?->name }}</p>
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <span class="status {{ \App\Models\Token::statusBadge($token->file_status) }}">{{ $token->file_status === 'approved' ? 'Accepted by BHC' : \App\Models\Token::statusLabel($token->file_status) }}</span>
            <a class="btn btn-outline-primary" href="{{ route('portal.tokens.pdf', $token) }}" target="_blank" rel="noopener"><i class="bi bi-file-pdf me-2" aria-hidden="true"></i>View PDF</a>
            <a class="btn btn-outline-primary" href="{{ route('portal.tokens.pdf', [$token, 'download' => 1]) }}"><i class="bi bi-download me-2" aria-hidden="true"></i>Download PDF</a>
            @can('update', $token)
                <a class="btn btn-primary" href="{{ route('portal.tokens.edit', $token) }}">Edit demand information</a>
            @endcan
        </div>
    </div>

    @can('update', $token)
        <div class="alert alert-warning"><i class="bi bi-arrow-return-left me-2" aria-hidden="true"></i>The High Commission has sent this token back to you. Review the feedback, update the demand information or upload a new demand letter, then resubmit.</div>
    @elseif($token->isPortalLocked())
        <div class="alert alert-info"><i class="bi bi-lock me-2" aria-hidden="true"></i>This token is locked for updates. You can still view its details and download documents.</div>
    @else
        <div class="alert alert-info"><i class="bi bi-hourglass-split me-2" aria-hidden="true"></i>Your application is under review by the High Commission. You cannot change it unless the High Commission sends it back to you. You can still view it and download its PDF.</div>
    @endcan

    <div class="row g-4">
        <div class="col-xl-8">
            <div class="card mb-4">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Demand information</h2></div>
                <div class="card-body p-4">
                    <dl class="row g-4 mb-0">
                        @foreach([
                            ['Category', $token->category?->name],
                            ['Company', $token->company?->name],
                            ['Agency', $token->agency?->name],
                            ['Submitted', $token->created_at?->format('d M Y, H:i')],
                            ['Send to BOESL', \App\Models\Token::boeslLabel($token->boesl_status)],
                        ] as [$label, $value])
                            <div class="col-sm-6"><dt class="detail-label">{{ $label }}</dt><dd class="detail-value mb-0">{{ $value ?: 'Not available' }}</dd></div>
                        @endforeach
                        @if($token->isDemandLetterSubmission() || $token->isVA() || $token->isChangePreWorker())
                            <div class="col-sm-6"><dt class="detail-label">{{ $token->isVA() ? 'Required visa attestations' : ($token->isChangePreWorker() ? 'Workers requiring change' : 'Demanded workers') }}</dt><dd class="detail-value mb-0">{{ number_format($token->required_visa_attestation ?? $token->required_worker_changes ?? $token->demanded_workers ?? 0) }}</dd></div>
                        @endif
                        @if($token->isDemandLetterSubmission())
                            <div class="col-sm-6"><dt class="detail-label">Workers pre-selected</dt><dd class="detail-value mb-0">{{ $token->pre_selected ? 'Yes' : 'No' }}</dd></div>
                        @endif
                    </dl>
                    @if($token->portal_notes)
                        <div class="border-top pt-3 mt-4">
                            <h3 class="h6">Note / Description</h3>
                            <p class="text-break mb-0" style="white-space: pre-line">{{ $token->portal_notes }}</p>
                        </div>
                    @endif
                </div>
            </div>

            <div class="card mb-4" id="feedback">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Feedback</h2><p class="small text-secondary mb-0 mt-1">Address each requested change, then resubmit for review.</p></div>
                <div class="card-body p-4">
                    @forelse($token->feedback as $feedback)
                        <div class="{{ !$loop->last ? 'border-bottom pb-3 mb-3' : '' }}">
                            <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
                                <strong>Feedback round {{ $feedback->round }}</strong>
                                <span class="status {{ $feedback->resolved_at ? 'status-success' : ($feedback->resubmitted_at ? 'status-info' : 'status-warning') }}">{{ $feedback->resolved_at ? 'Resolved' : ($feedback->resubmitted_at ? 'Resubmitted for review' : 'Action needed') }}</span>
                            </div>
                            <p class="mb-2 text-break">{{ $feedback->message }}</p>
                            <div class="small text-secondary">{{ $feedback->creator?->name ?? 'High Commission' }} &middot; {{ $feedback->created_at?->format('d M Y, H:i') }}</div>
                            @if($feedback->resolved_at)<div class="small text-secondary mt-1">Resolved by {{ $feedback->resolver?->name ?? 'High Commission' }} on {{ $feedback->resolved_at->format('d M Y, H:i') }}</div>@endif
                        </div>
                    @empty
                        <p class="text-secondary mb-0">No feedback has been added to this token.</p>
                    @endforelse
                    @can('resubmit', $token)
                        @if($token->feedback->contains(fn ($feedback) => $feedback->resolved_at === null && $feedback->resubmitted_at === null))
                            <form class="border-top pt-4 mt-4" method="post" action="{{ route('portal.tokens.resubmit', $token) }}">
                                @csrf
                                <label class="form-label" for="resubmission-note">Note for the High Commission (optional)</label>
                                <textarea class="form-control mb-3 @error('note') is-invalid @enderror" id="resubmission-note" name="note" rows="3" maxlength="2000">{{ old('note') }}</textarea>
                                @error('note')<div class="text-danger small mb-3">{{ $message }}</div>@enderror
                                <button class="btn btn-primary" type="submit"><i class="bi bi-send me-2" aria-hidden="true"></i>Resubmit</button>
                            </form>
                        @endif
                    @endcan
                </div>
            </div>

            <div class="card" id="documents">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Documents</h2><p class="small text-secondary mb-0 mt-1">Demand letters must be PDF. Confirmation letters may be PDF, JPG or PNG. Up to 10 MB per file. Each new upload replaces the current file, and earlier versions stay in the version history.</p></div>
                <div class="card-body p-4">
                    @include('portal.partials.documents', ['token' => $token, 'tokenDocuments' => $tokenDocuments])
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="card" id="token-history">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Token history</h2></div>
                <div class="card-body p-4">@include('tokens.partials.timeline', ['timeline' => $timeline, 'portal' => true])</div>
            </div>
        </div>
    </div>

    {{-- Flashed once by PortalTokenController::store(), so a reload does not show it again. --}}
    @if((string) session('portal_submission_created') === (string) $token->id)
        <div class="modal fade" id="portalSubmissionCreatedModal" tabindex="-1" aria-labelledby="portalSubmissionCreatedLabel" aria-describedby="portalSubmissionCreatedDescription" aria-hidden="true" data-portal-submission-created>
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h2 class="modal-title h5" id="portalSubmissionCreatedLabel">Application created</h2>
                        <button class="btn-close" type="button" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p id="portalSubmissionCreatedDescription">Your application has been created successfully. Please download the PDF and visit the Bangladesh High Commission if required.</p>
                        <p class="mb-0">Token number: <strong>{{ $token->token_number }}</strong></p>
                    </div>
                    <div class="modal-footer">
                        <button class="btn btn-light" type="button" data-bs-dismiss="modal">Close</button>
                        <a class="btn btn-primary" href="{{ route('portal.tokens.pdf', [$token, 'download' => 1]) }}"><i class="bi bi-download me-2" aria-hidden="true"></i>Download PDF</a>
                    </div>
                </div>
            </div>
        </div>

        @push('scripts')
        <script>
        (function () {
            var confirmation = document.getElementById('portalSubmissionCreatedModal');
            if (confirmation && typeof bootstrap !== 'undefined') {
                bootstrap.Modal.getOrCreateInstance(confirmation).show();
            }
        })();
        </script>
        @endpush
    @endif
@endsection
