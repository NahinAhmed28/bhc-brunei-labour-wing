{{--
    Read-only list of the token category's required documents for staff: what the agency uploaded, linked
    or explained per section, and the High Commission's check of each section and checklist line.
    Passport and wage-record files are named for everyone but open only for administrators.
    Renders nothing for a category without a checklist. $variant is "modal" (token pop-up) or "page" (token page).
--}}
@if($checklistRows->isNotEmpty())
    @php
        $isModal = ($variant ?? 'page') === 'modal';
        $canOpenRestricted = auth()->user()->isAdmin();
        $requiredRows = $checklistRows->filter(fn (array $row): bool => $row['applies'] && \App\Services\TokenChecklistService::isRequired($row['requirement']));
        $providedCount = $requiredRows->filter(fn (array $row): bool => (bool) $row['item']?->isProvided())->count();
        $explainedCount = $requiredRows->filter(fn (array $row): bool => (bool) $row['item']?->hasException())->count();
        $summary = $providedCount.' of '.$requiredRows->count().' required documents provided'.($explainedCount ? ', '.$explainedCount.' explained' : '');
    @endphp
    @if($isModal)
        <section class="token-modal-section" id="required-documents" data-required-documents>
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                <h3 class="token-modal-section-title mb-0">Required documents</h3>
                <span class="small text-secondary" data-required-documents-summary>{{ $summary }}</span>
            </div>
    @else
        <div class="card mb-4" id="required-documents" data-required-documents>
            <div class="card-header bg-white p-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                    <h2 class="section-title mb-0">Required documents</h2>
                    <small class="text-secondary">{{ $token->category?->name }} checklist</small>
                </div>
                <span class="small text-secondary" data-required-documents-summary>{{ $summary }}</span>
            </div>
            <div class="card-body p-4">
    @endif

    @foreach($checklistRows as ['key' => $key, 'requirement' => $requirement, 'slot' => $slot, 'label' => $label, 'item' => $item, 'applies' => $applies, 'checkpoints' => $checkpoints])
        @php
            $sectionStatus = $item?->reviewStatus() ?? \App\DocumentReviewStatus::Pending;
            $linkedDocument = $item?->attestedDocument;
            $documents = $item?->documents ?? collect();
        @endphp
        <div class="border rounded-3 p-3 mb-2" data-required-document="{{ $key }}">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div>
                    <strong>{{ $loop->iteration }}. {{ $label }}</strong>
                    @if($slot > 0)<div class="small text-secondary">{{ $requirement->name }}</div>@endif
                    <div class="d-flex flex-wrap gap-1 mt-1">
                        @if($requirement->checklist_reference)<span class="badge text-bg-light">Ref. {{ $requirement->checklist_reference }}</span>@endif
                        <span class="badge text-bg-light">{{ \App\Services\TokenChecklistService::isRequired($requirement) ? 'Required' : 'Optional' }}</span>
                        @unless($applies)<span class="badge text-bg-warning">No longer required</span>@endunless
                        @if($requirement->is_sensitive)<span class="badge text-bg-light"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Restricted</span>@endif
                    </div>
                </div>
                <span class="status {{ $sectionStatus->badge() }}" title="Section status">{{ $sectionStatus->label() }}</span>
            </div>

            @if($linkedDocument)
                <div class="small mt-2 text-break" data-required-document-linked>
                    @if($requirement->reusable_for_company)
                        <i class="bi bi-arrow-repeat text-success me-1" aria-hidden="true"></i>Reused verified document from
                    @else
                        <i class="bi bi-patch-check text-success me-1" aria-hidden="true"></i>Attested demand letter from
                    @endif
                    {{ $linkedDocument->token?->token_number ?? 'token #'.$linkedDocument->token_id }}:
                    @if($linkedDocument->isRestricted() && ! $canOpenRestricted)
                        <span class="text-break">{{ $linkedDocument->original_name }}</span>
                        <span class="text-secondary" data-required-document-restricted><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Restricted — administrators only</span>
                    @else
                        <a class="text-break" href="{{ route('documents.preview', $linkedDocument) }}" target="_blank" rel="noopener">{{ $linkedDocument->original_name }}</a>
                        <a href="{{ route('documents.download', $linkedDocument) }}" aria-label="Download {{ $linkedDocument->original_name }}"><i class="bi bi-download" aria-hidden="true"></i></a>
                    @endif
                </div>
            @endif

            @foreach($documents as $document)
                <div class="small mt-2 d-flex flex-wrap gap-2 align-items-baseline" data-required-document-file="{{ $document->id }}">
                    <i class="bi bi-file-earmark-text" aria-hidden="true"></i>
                    @if($requirement->is_sensitive && ! $canOpenRestricted)
                        <span class="text-break">{{ $document->original_name }}</span>
                        <span class="text-secondary" data-required-document-restricted><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Restricted — administrators only</span>
                    @else
                        <a class="text-break" href="{{ route('documents.preview', $document) }}" target="_blank" rel="noopener">{{ $document->original_name }}</a>
                        <a href="{{ route('documents.download', $document) }}" aria-label="Download {{ $document->original_name }}"><i class="bi bi-download" aria-hidden="true"></i></a>
                    @endif
                    <span class="text-secondary">Uploaded {{ $document->created_at?->format('d M Y, H:i') }}</span>
                </div>
            @endforeach

            @if($documents->isEmpty() && ! $linkedDocument)
                @if($item?->hasException())
                    <div class="small mt-2 p-2 rounded-2 bg-light" data-required-document-exception>
                        <div class="fw-semibold"><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>The agency explained why the document is not available</div>
                        <div class="text-break" style="white-space: pre-line">{{ $item->exception_reason }}</div>
                    </div>
                @else
                    <div class="small text-secondary mt-2">Nothing uploaded.</div>
                @endif
            @endif

            @if($checkpoints->isNotEmpty())
                <ul class="list-unstyled small mt-2 mb-0">
                    @foreach($checkpoints as ['checkpoint' => $checkpoint, 'review' => $checkReview, 'status' => $checkStatus])
                        <li class="border-top pt-2 mt-2" data-required-document-checkpoint="{{ $checkpoint->id }}">
                            <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2">
                                <span>
                                    @if($checkpoint->checklist_reference)<span class="badge text-bg-light me-1">{{ $checkpoint->checklist_reference }}</span>@endif
                                    {{ $checkpoint->label }}
                                </span>
                                <span class="status {{ $checkStatus->badge() }}">{{ $checkStatus->label() }}</span>
                            </div>
                            @if($checkReview?->remark)<div class="text-secondary text-break mt-1">{{ $checkReview->remark }}</div>@endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endforeach

    @if($isModal)
        </section>
    @else
            </div>
        </div>
    @endif
@endif
