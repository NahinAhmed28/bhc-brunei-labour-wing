{{-- The token page's required documents: what was provided and the High Commission's check and remark for each. --}}
<div class="card mb-4" id="required-documents">
    <div class="card-header bg-white p-4">
        <h2 class="section-title mb-0">Required documents</h2>
        <p class="small text-secondary mb-0 mt-1">{{ $token->is_draft ? 'Documents saved on this draft so far.' : 'The High Commission checks each document and adds a remark when something needs fixing.' }}</p>
    </div>
    <div class="card-body p-4">
        @foreach($checklistRows as ['key' => $key, 'label' => $label, 'slot' => $slot, 'requirement' => $requirement, 'item' => $item, 'applies' => $applies, 'checkpoints' => $checkpoints])
            @php($status = $item?->reviewStatus() ?? \App\DocumentReviewStatus::Pending)
            <section class="{{ ! $loop->last ? 'border-bottom pb-3 mb-3' : '' }}" aria-label="{{ $label }}" data-checklist-row="{{ $key }}">
                <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
                    <div>
                        <strong>{{ $loop->iteration }}. {{ $label }}</strong>
                        <div class="small text-secondary">@if($slot > 0)<span class="fw-semibold">{{ $requirement->name }}:</span> @endif{{ $requirement->description }}@if($requirement->checklist_reference) &middot; Checklist ref. {{ $requirement->checklist_reference }}@endif</div>
                    </div>
                    @if(! $applies)
                        <span class="status status-info">No longer required</span>
                    @elseif(! $token->is_draft)
                        <span class="status {{ $status->badge() }}">{{ $status->label() }}</span>
                    @endif
                </div>
                @if($item?->attestedDocument)
                    <p class="small mt-2 mb-0"><i class="bi bi-patch-check text-success me-1" aria-hidden="true"></i>{{ $requirement->reusable_for_company ? 'Reused verified file' : 'Attested demand letter' }}:
                        <a href="{{ route('portal.tokens.documents.preview', [$token, $item->attestedDocument]) }}" target="_blank" rel="noopener">{{ $item->attestedDocument->token?->token_number }}</a>
                        ({{ $item->attestedDocument->original_name }})</p>
                @endif
                @if($item && $item->documents->isNotEmpty())
                    <ul class="list-unstyled small mt-2 mb-0">
                        @foreach($item->documents as $document)
                            <li class="d-flex flex-wrap justify-content-between gap-2 py-1">
                                <span class="text-break"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>{{ $document->original_name }} <span class="text-secondary">&middot; {{ $document->created_at?->format('d M Y, H:i') }}</span></span>
                                <span class="d-flex gap-3">
                                    <a href="{{ route('portal.tokens.documents.preview', [$token, $document]) }}" target="_blank" rel="noopener">View</a>
                                    <a href="{{ route('portal.tokens.documents.download', [$token, $document]) }}" aria-label="Download {{ $document->original_name }}">Download</a>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @elseif($item?->hasException())
                    <p class="small mt-2 mb-0 text-break"><strong>Not available, explained:</strong> {{ $item->exception_reason }}</p>
                @elseif(! $item?->isProvided())
                    <p class="small text-secondary mt-2 mb-0">Nothing uploaded yet.</p>
                @endif
                @if($checkpoints->isNotEmpty())
                    <ul class="list-unstyled small mt-2 mb-0" aria-label="What {{ $label }} contains">
                        @foreach($checkpoints as ['checkpoint' => $checkpoint, 'review' => $review, 'status' => $checkpointStatus])
                            <li class="d-flex flex-wrap align-items-start gap-2 py-1" data-checkpoint="{{ $checkpoint->id }}">
                                @if($checkpoint->checklist_reference)<span class="badge text-bg-light">{{ $checkpoint->checklist_reference }}</span>@endif
                                <span class="flex-grow-1 text-break">{{ $checkpoint->label }}</span>
                                @if(! $token->is_draft && $review)
                                    <span class="status {{ $checkpointStatus->badge() }}">{{ $checkpointStatus->label() }}</span>
                                    @if($review->remark)<span class="w-100 text-break"><strong>High Commission remark:</strong> {{ $review->remark }}</span>@endif
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if(! $token->is_draft && $item?->remark)
                    <p class="small mt-2 mb-0 text-break"><strong>High Commission remark:</strong> {{ $item->remark }}</p>
                @endif
                @if(! $token->is_draft && $requirement->requires_original_verification && $item?->original_status)
                    <div class="small mt-2">
                        Originals checked at the High Commission: <span class="status {{ $item->original_status->badge() }}">{{ $item->original_status->label() }}</span>
                        @if($item->original_remark)<span class="d-block mt-1 text-break">{{ $item->original_remark }}</span>@endif
                    </div>
                @endif
            </section>
        @endforeach
        @unless($token->is_draft)
            @php($paymentStatus = $token->payment_status ?? \App\DocumentReviewStatus::Pending)
            <div class="border-top pt-3 mt-3 small">
                Payment verification: <span class="status {{ $paymentStatus->badge() }}">{{ $paymentStatus->label() }}</span>
                @if($token->payment_remark)<span class="d-block mt-1 text-break">{{ $token->payment_remark }}</span>@endif
            </div>
        @endunless
    </div>
</div>
