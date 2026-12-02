{{-- Administrators' review of an application: each required document (checkpoint by checkpoint where the section has checkpoints), the originals, the payment, and the decision. --}}
@php
    $reviewStatuses = \App\DocumentReviewStatus::cases();
    $submissionStatus = $token->submissionStatus();
    $paymentStatus = old('payment_status', ($token->payment_status ?? \App\DocumentReviewStatus::Pending)->value);
@endphp
<div class="card mb-4" id="review">
    <div class="card-header bg-white p-4 d-flex flex-wrap justify-content-between align-items-start gap-2">
        <div>
            <h2 class="section-title mb-0">Application review</h2>
            <small class="text-secondary">Check each required document, the originals and the payment, then record the decision.</small>
        </div>
        <span class="status {{ $submissionStatus->badge() }}" title="Application status">{{ $submissionStatus->label() }}</span>
    </div>
    <form method="post" action="{{ route('tokens.review.update', $token) }}" data-review-form>
        @csrf
        @method('put')
        <div class="card-body p-4">
            @error('decision')<div class="alert alert-danger">{{ $message }}</div>@enderror

            @if($checklistRows->isEmpty())
                <p class="text-secondary">The {{ $token->category?->name }} category has no required-document checklist. You can still check the payment and record a decision.</p>
            @else
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h3 class="h6 mb-0">Required documents</h3>
                    <button class="btn btn-sm btn-outline-success" type="button" data-review-verify-all><i class="bi bi-check2-all me-1" aria-hidden="true"></i>Mark every document verified</button>
                </div>
                @foreach($checklistRows as ['key' => $key, 'requirement' => $requirement, 'slot' => $slot, 'label' => $label, 'item' => $item, 'applies' => $applies, 'checkpoints' => $checkpoints])
                    @php
                        $field = 'items.'.$key;
                        $sectionStatus = $item?->reviewStatus() ?? \App\DocumentReviewStatus::Pending;
                        $status = old($field.'.status', $sectionStatus->value);
                        $originalStatus = old($field.'.original_status', ($item?->original_status ?? \App\DocumentReviewStatus::Pending)->value);
                        $linkedDocument = $item?->attestedDocument;
                    @endphp
                    <div class="border rounded-3 p-3 mb-3" data-review-item="{{ $key }}">
                        <div class="row g-3">
                            <div class="col-lg-5">
                                <strong>{{ $loop->iteration }}. {{ $label }}</strong>
                                @if($requirement->checklist_reference)<span class="badge text-bg-light ms-1">Ref. {{ $requirement->checklist_reference }}</span>@endif
                                @unless(\App\Services\TokenChecklistService::isRequired($requirement))<span class="badge text-bg-light ms-1">Optional</span>@endunless
                                @unless($applies)<span class="badge text-bg-warning ms-1">No longer required</span>@endunless
                                @if($requirement->is_sensitive)<span class="badge text-bg-light ms-1"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Restricted</span>@endif
                                @if($slot > 0)<div class="small text-secondary">{{ $requirement->name }}</div>@endif
                                <div class="small text-secondary">{{ $requirement->description }}</div>
                                @if($linkedDocument)
                                    <div class="small mt-2" data-review-linked>
                                        @if($requirement->reusable_for_company)
                                            <i class="bi bi-arrow-repeat text-success me-1" aria-hidden="true"></i>Reused verified document from
                                        @else
                                            <i class="bi bi-patch-check text-success me-1" aria-hidden="true"></i>Attested demand letter from
                                        @endif
                                        <a href="{{ route('tokens.show', $linkedDocument->token_id) }}">{{ $linkedDocument->token?->token_number ?? 'token #'.$linkedDocument->token_id }}</a>:
                                        <a href="{{ route('documents.preview', $linkedDocument) }}" target="_blank" rel="noopener">{{ $linkedDocument->original_name }}</a>
                                        <a href="{{ route('documents.download', $linkedDocument) }}" aria-label="Download {{ $linkedDocument->original_name }}"><i class="bi bi-download" aria-hidden="true"></i></a>
                                        @if($requirement->reusable_for_company)<div class="text-secondary">Verified on the earlier token. Check that it is still valid for this application.</div>@endif
                                    </div>
                                @endif
                                @forelse($item?->documents ?? [] as $document)
                                    <div class="small mt-2 d-flex flex-wrap gap-2 align-items-baseline">
                                        <i class="bi bi-file-earmark-pdf" aria-hidden="true"></i>
                                        <a class="text-break" href="{{ route('documents.preview', $document) }}" target="_blank" rel="noopener">{{ $document->original_name }}</a>
                                        <a href="{{ route('documents.download', $document) }}" aria-label="Download {{ $document->original_name }}"><i class="bi bi-download" aria-hidden="true"></i></a>
                                        <span class="text-secondary">{{ $document->created_at?->format('d M Y, H:i') }}</span>
                                    </div>
                                @empty
                                    @if($item?->hasException())
                                        <div class="small mt-2 p-2 rounded-2 bg-light" data-review-exception>
                                            <div class="fw-semibold"><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>The agency explained why the document is not available</div>
                                            <div class="text-break" style="white-space: pre-line">{{ $item->exception_reason }}</div>
                                            <div class="text-secondary mt-1">Mark the {{ $checkpoints->isEmpty() ? 'check' : 'checks' }} Not applicable to accept the explanation, or Missing to ask for the document.</div>
                                        </div>
                                    @elseif(! $linkedDocument)
                                        <div class="small text-danger mt-2">Nothing uploaded.</div>
                                    @endif
                                @endforelse
                                @if($item && $item->supersededDocuments->isNotEmpty())
                                    <details class="small mt-2">
                                        <summary>Earlier files ({{ $item->supersededDocuments->count() }})</summary>
                                        <ul class="list-unstyled mt-1 mb-0">
                                            @foreach($item->supersededDocuments as $earlier)
                                                <li><a href="{{ route('documents.download', $earlier) }}">{{ $earlier->original_name }}</a> <span class="text-secondary">&middot; replaced {{ $earlier->superseded_at?->format('d M Y, H:i') }}</span></li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                            </div>
                            <div class="col-lg-7">
                                @if($checkpoints->isNotEmpty())
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                        <span class="small">Section status <span class="status {{ $sectionStatus->badge() }} ms-1" data-review-section-status>{{ $sectionStatus->label() }}</span></span>
                                        <span class="small text-secondary">Follows from the checks below once saved.</span>
                                    </div>
                                    <ul class="list-unstyled mb-3">
                                        @foreach($checkpoints as ['checkpoint' => $checkpoint, 'review' => $checkReview, 'status' => $checkStatus])
                                            @php
                                                $checkField = $field.'.checks.'.$checkpoint->id;
                                                $checkId = 'review-'.$key.'-check-'.$checkpoint->id;
                                                $checkValue = old($checkField.'.status', $checkStatus->value);
                                            @endphp
                                            <li class="border-top pt-2 mt-2" data-review-checkpoint="{{ $checkpoint->id }}">
                                                <div class="small mb-1">
                                                    @if($checkpoint->checklist_reference)<span class="badge text-bg-light me-1">{{ $checkpoint->checklist_reference }}</span>@endif
                                                    {{ $checkpoint->label }}
                                                </div>
                                                <div class="row g-2">
                                                    <div class="col-sm-5">
                                                        <label class="visually-hidden" for="{{ $checkId }}-status">Check of {{ $checkpoint->label }}</label>
                                                        <select class="form-select form-select-sm{{ $errors->has($checkField.'.status') ? ' is-invalid' : '' }}" id="{{ $checkId }}-status" name="items[{{ $key }}][checks][{{ $checkpoint->id }}][status]" data-review-status>
                                                            @foreach($reviewStatuses as $option)
                                                                <option value="{{ $option->value }}" @selected($checkValue === $option->value)>{{ $option->label() }}</option>
                                                            @endforeach
                                                        </select>
                                                    </div>
                                                    <div class="col-sm-7">
                                                        <label class="visually-hidden" for="{{ $checkId }}-remark">Remark on {{ $checkpoint->label }} for the agency</label>
                                                        <input class="form-control form-control-sm{{ $errors->has($checkField.'.remark') ? ' is-invalid' : '' }}" id="{{ $checkId }}-remark" name="items[{{ $key }}][checks][{{ $checkpoint->id }}][remark]" value="{{ old($checkField.'.remark', $checkReview?->remark) }}" maxlength="2000" placeholder="Remark for the agency">
                                                    </div>
                                                </div>
                                                @if($checkReview?->reviewed_at)
                                                    <div class="small text-secondary mt-1">Checked by {{ $checkReview->reviewer?->name ?? 'a former user' }} &middot; {{ $checkReview->reviewed_at->format('d M Y, H:i') }}</div>
                                                @endif
                                            </li>
                                        @endforeach
                                    </ul>
                                @endif
                                <div class="row g-2">
                                    @if($checkpoints->isEmpty())
                                        <div class="col-sm-5">
                                            <label class="form-label small mb-1" for="review-{{ $key }}-status">Online check</label>
                                            <select class="form-select form-select-sm{{ $errors->has($field.'.status') ? ' is-invalid' : '' }}" id="review-{{ $key }}-status" name="items[{{ $key }}][status]" data-review-status>
                                                @foreach($reviewStatuses as $option)
                                                    <option value="{{ $option->value }}" @selected($status === $option->value)>{{ $option->label() }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    @endif
                                    <div class="{{ $checkpoints->isEmpty() ? 'col-sm-7' : 'col-12' }}">
                                        <label class="form-label small mb-1" for="review-{{ $key }}-remark">{{ $checkpoints->isEmpty() ? 'Remark for the agency' : 'Section remark for the agency (optional)' }}</label>
                                        <input class="form-control form-control-sm{{ $errors->has($field.'.remark') ? ' is-invalid' : '' }}" id="review-{{ $key }}-remark" name="items[{{ $key }}][remark]" value="{{ old($field.'.remark', $item?->remark) }}" maxlength="2000">
                                    </div>
                                    @if($requirement->requires_original_verification)
                                        <div class="col-sm-5">
                                            <label class="form-label small mb-1" for="review-{{ $key }}-original">Originals seen at BHC</label>
                                            <select class="form-select form-select-sm" id="review-{{ $key }}-original" name="items[{{ $key }}][original_status]">
                                                @foreach($reviewStatuses as $option)
                                                    <option value="{{ $option->value }}" @selected($originalStatus === $option->value)>{{ $option->label() }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-sm-7">
                                            <label class="form-label small mb-1" for="review-{{ $key }}-original-remark">Originals remark</label>
                                            <input class="form-control form-control-sm" id="review-{{ $key }}-original-remark" name="items[{{ $key }}][original_remark]" value="{{ old($field.'.original_remark', $item?->original_remark) }}" maxlength="2000">
                                        </div>
                                    @endif
                                </div>
                                @if($item?->reviewed_at)
                                    <div class="small text-secondary mt-2">{{ $checkpoints->isEmpty() ? 'Checked' : 'Section updated' }} by {{ $item->reviewer?->name ?? 'a former user' }} &middot; {{ $item->reviewed_at->format('d M Y, H:i') }}</div>
                                @endif
                                @if($item?->original_verified_at)
                                    <div class="small text-secondary">Originals checked by {{ $item->originalVerifier?->name ?? 'a former user' }} &middot; {{ $item->original_verified_at->format('d M Y, H:i') }}</div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            @endif

            <div class="border rounded-3 p-3 mb-4">
                <h3 class="h6">Payment verification</h3>
                <div class="row g-2">
                    <div class="col-sm-4">
                        <label class="form-label small mb-1" for="review-payment-status">Payment check</label>
                        <select class="form-select form-select-sm" id="review-payment-status" name="payment_status">
                            @foreach($reviewStatuses as $option)
                                <option value="{{ $option->value }}" @selected($paymentStatus === $option->value)>{{ $option->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label small mb-1" for="review-amount">Amount received</label>
                        <input class="form-control form-control-sm{{ $errors->has('amount') ? ' is-invalid' : '' }}" id="review-amount" type="number" min="0" step="0.01" name="amount" value="{{ old('amount', $token->amount) }}">
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label small mb-1" for="review-receipt">Receipt / transfer reference</label>
                        <input class="form-control form-control-sm" id="review-receipt" name="receipt_number" value="{{ old('receipt_number', $token->receipt_number) }}" maxlength="255">
                    </div>
                    <div class="col-12">
                        <label class="form-label small mb-1" for="review-payment-remark">Payment remark</label>
                        <input class="form-control form-control-sm" id="review-payment-remark" name="payment_remark" value="{{ old('payment_remark', $token->payment_remark) }}" maxlength="2000">
                    </div>
                </div>
                @if($token->payment_verified_at)
                    <div class="small text-secondary mt-2">Checked by {{ $token->paymentVerifier?->name ?? 'a former user' }} &middot; {{ $token->payment_verified_at->format('d M Y, H:i') }}</div>
                @endif
            </div>

            <label class="form-label" for="review-decision-note">Decision note</label>
            <textarea class="form-control mb-1{{ $errors->has('decision_note') ? ' is-invalid' : '' }}" id="review-decision-note" name="decision_note" rows="3" maxlength="5000">{{ old('decision_note') }}</textarea>
            @error('decision_note')<div class="invalid-feedback">{{ $message }}</div>@enderror
            <div class="form-text mb-3">Required to return or reject the application. The agency sees this note, and the remarks above.</div>

            <div class="d-flex flex-wrap gap-2">
                <button class="btn btn-outline-primary" type="submit" name="decision" value="save">Save review</button>
                @unless($token->isPortalLocked())
                    <button class="btn btn-success" type="submit" name="decision" value="approve"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Approve</button>
                    <button class="btn btn-warning" type="submit" name="decision" value="return"><i class="bi bi-arrow-return-left me-1" aria-hidden="true"></i>Return for correction</button>
                    <button class="btn btn-outline-danger" type="submit" name="decision" value="reject" data-review-confirm="Reject this application? The agency will not be able to change it."><i class="bi bi-x-octagon me-1" aria-hidden="true"></i>Reject</button>
                @endunless
            </div>
            @if($token->isPortalLocked())
                <div class="form-text mt-2">This token already has a final decision. You can still record the originals and payment checks.</div>
            @endif
        </div>
    </form>
</div>

@push('scripts')
<script>
document.querySelectorAll('[data-review-form]').forEach(function (form) {
    var verifyAll = form.querySelector('[data-review-verify-all]');
    if (verifyAll) {
        verifyAll.addEventListener('click', function () {
            form.querySelectorAll('[data-review-status]').forEach(function (select) {
                select.value = 'verified';
            });
        });
    }
    form.querySelectorAll('[data-review-confirm]').forEach(function (button) {
        button.addEventListener('click', function (event) {
            if (!window.confirm(button.dataset.reviewConfirm)) {
                event.preventDefault();
            }
        });
    });
});
</script>
@endpush
