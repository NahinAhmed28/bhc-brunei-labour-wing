{{--
    One upload row on the portal form: a section, or one recommended worker's copy of a per-worker section.
    $key is the row key every input and error uses, $row the token's checklist row for it (if any), and
    $shown whether it belongs to the form as first shown (selected category, recommended workers). Recommended
    worker rows stay visible without JavaScript; the script hides those beyond the chosen number. A draft row
    that no longer applies but still holds files stays visible so its files can be removed.
--}}
@php
    $item = $row['item'] ?? null;
    $open = ! $isCorrection || ($row['open'] ?? true);
    $currentFiles = $item?->documents ?? collect();
    $status = $item?->reviewStatus();
    $fieldId = 'requirement-'.$key;
    $errorKey = 'documents.'.$key;
    $messages = collect($errors->get($errorKey))
        ->merge(collect($errors->get($errorKey.'.*'))->flatten())
        ->merge($errors->get('attested_documents.'.$key))
        ->merge($errors->get('reused_documents.'.$key))
        ->merge($errors->get('reuse_confirmed.'.$key))
        ->merge($errors->get('exception_reasons.'.$key))
        ->unique();
    $isProvided = $item?->isProvided() ?? false;
    // The section holding the demand letter is always required and can never be explained instead.
    $isDemandLetter = (bool) $requirement->provides_demand_letter;
    $isRequired = $requirement->is_required || $isDemandLetter;
    $allowsException = $requirement->allows_exception && ! $isDemandLetter;
    $isExplained = ! $isDemandLetter && ($item?->hasException() ?? false);
    $hasRemovableFiles = ! $isCorrection && $currentFiles->isNotEmpty();
    $noLongerRequired = $hasRemovableFiles && ($slot > 0 ? ! $shown : ($row !== null && ! $row['applies']));
    $needsFile = $isRequired && ! $allowsException
        && (! $isProvided || (($status?->needsCorrection() ?? false) && ! $requirement->allows_multiple_files));
    $removed = array_map('intval', (array) old('remove_documents', []));
    $fileInput = [
        'name' => 'documents['.$key.']'.($requirement->allows_multiple_files ? '[]' : ''),
        'maxBytes' => $requirement->max_file_size_mb * 1024 * 1024,
    ];
    $checkpoints = $row['checkpoints'] ?? $requirement->checkpoints->map(fn ($checkpoint) => ['checkpoint' => $checkpoint, 'review' => null, 'status' => \App\DocumentReviewStatus::Pending]);
    // A section may take a document from another token instead of an upload: an attested demand letter, or a file already verified for the company.
    $link = match (true) {
        $requirement->accepts_attested_demand_letter => [
            'input' => 'attested_documents', 'choices' => $attestedLetters, 'label' => 'Attested demand letter',
            'choose' => 'Choose a demand letter the High Commission attested in the portal', 'upload' => 'Upload a copy (for older records that are not in the portal)',
            'placeholder' => 'Select an attested demand letter', 'empty' => 'You have no demand letters attested in the portal yet. Upload a copy instead.',
            'chosen' => 'Attested demand letter chosen', 'uploadLabel' => 'Copy of the attested demand letter',
        ],
        $requirement->reusable_for_company => [
            'input' => 'reused_documents', 'choices' => $reusableDocuments->get($requirement->id, collect()), 'label' => 'Reused verified file',
            'choose' => 'Use a file already verified for this company', 'upload' => 'Upload a new file',
            'placeholder' => 'Select a verified file', 'empty' => 'No file of this section has been verified for your earlier applications for this company yet. Upload a new file instead.',
            'chosen' => 'Reused verified file', 'uploadLabel' => 'New '.$label.' file',
        ],
        default => null,
    };
    $serverProvided = match (true) {
        $currentFiles->isNotEmpty() => 'files',
        $item?->attested_document_id !== null && $item?->attestedDocument !== null => 'linked',
        $isExplained => 'explained',
        default => 'none',
    };
    $serverState = match ($serverProvided) {
        'files' => 'Already uploaded: '.$currentFiles->pluck('original_name')->join(', '),
        'linked' => ($link['chosen'] ?? 'Linked document').' from '.$item->attestedDocument->token?->token_number,
        'explained' => 'Explained why it is not available',
        default => '',
    };
@endphp
<fieldset class="border rounded-3 p-3 mb-3{{ $messages->isNotEmpty() ? ' border-danger' : '' }}" id="{{ $fieldId }}" data-checklist-requirement="{{ $key }}"
    data-row-label="{{ $number }}. {{ $label }}" data-required="{{ $isRequired ? 1 : 0 }}" data-server-provided="{{ $serverProvided }}" data-server-state="{{ $serverState }}"
    @if($requirement->required_above_workers !== null) data-required-above-workers="{{ $requirement->required_above_workers }}" @endif
    @if($slot > 0) data-recommended-slot="{{ $slot }}" @endif
    @if($hasRemovableFiles) data-removable-files @endif
    @if($isCorrection && $slot > 0 && ! $shown) hidden disabled @endif>
    <legend class="h6 mb-1 float-none w-auto">
        {{ $number }}. {{ $label }}
        @if($isRequired)
            <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span>
        @else
            <span class="small text-secondary fw-normal">(optional)</span>
        @endif
    </legend>
    <p class="small text-secondary mb-2">
        @if($slot > 0)<span class="fw-semibold">{{ $requirement->name }}:</span>@endif
        {{ $requirement->description }}
        @if($requirement->checklist_reference) &middot; Checklist ref. {{ $requirement->checklist_reference }}@endif
    </p>
    <div class="d-flex flex-wrap gap-2 mb-2">
        @if($isDemandLetter)<span class="badge text-bg-danger" data-required-badge>Required</span>@endif
        @if($slot > 0)<span class="badge text-bg-light">Only for applications with at least {{ $slot }} recommended {{ \Illuminate\Support\Str::plural('worker', $slot) }}</span>@endif
        @if($requirement->required_above_workers !== null)<span class="badge text-bg-light">Needed for more than {{ $requirement->required_above_workers }} workers</span>@endif
        @if($requirement->requires_original_verification)<span class="badge text-bg-light">Bring the originals to the High Commission</span>@endif
        @if($requirement->is_sensitive)<span class="badge text-bg-light"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Restricted file</span>@endif
        @if($allowsException)<span class="badge text-bg-light">If not available, explain why</span>@endif
    </div>
    @if($requirement->instructions)
        <div class="alert alert-info small mb-3" style="white-space: pre-line">{{ $requirement->instructions }}</div>
    @endif

    @if($isCorrection && $status)
        <div class="mb-3">
            <span class="status {{ $status->badge() }}">{{ $status->label() }}</span>
            @if($item->remark)
                <p class="small mb-0 mt-2 text-break"><strong>High Commission remark:</strong> {{ $item->remark }}</p>
            @endif
        </div>
    @endif

    @if($checkpoints->isNotEmpty())
        <div class="small mb-3" data-checkpoints>
            <div class="fw-semibold mb-1">{{ $checkpoints->count() > 1 ? 'Combine these into '.($requirement->allows_multiple_files ? 'your PDF files' : 'one PDF').', in this order:' : 'This PDF must contain:' }}</div>
            <ul class="list-unstyled mb-0">
                @foreach($checkpoints as ['checkpoint' => $checkpoint, 'review' => $review, 'status' => $checkpointStatus])
                    <li class="d-flex flex-wrap align-items-start gap-2 py-1 border-bottom" data-checkpoint="{{ $checkpoint->id }}">
                        @if($checkpoint->checklist_reference)<span class="badge text-bg-light">{{ $checkpoint->checklist_reference }}</span>@endif
                        <span class="flex-grow-1 text-break">{{ $checkpoint->label }}</span>
                        @if($isCorrection && $review)
                            <span class="status {{ $checkpointStatus->badge() }}">{{ $checkpointStatus->label() }}</span>
                            @if($review->remark)
                                <span class="w-100 text-break"><strong>High Commission remark:</strong> {{ $review->remark }}</span>
                            @endif
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endif

    @if($item?->attestedDocument)
        <p class="small mb-2"><i class="bi bi-patch-check text-success me-1" aria-hidden="true"></i>{{ $link['chosen'] ?? 'Linked document' }}:
            <a href="{{ route('portal.tokens.documents.preview', [$token, $item->attestedDocument]) }}" target="_blank" rel="noopener">{{ $item->attestedDocument->token?->token_number }}</a>
            ({{ $item->attestedDocument->original_name }})</p>
    @endif

    @if($hasRemovableFiles)
        <p class="small fw-semibold mb-2" id="{{ $fieldId }}-unused" data-no-longer-required @unless($noLongerRequired) hidden @endunless>
            <i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>No longer required — remove these files
        </p>
    @endif
    @if($currentFiles->isNotEmpty())
        <ul class="list-unstyled small mb-3">
            @foreach($currentFiles as $document)
                <li class="d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 border-bottom">
                    <span class="text-break">
                        <i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i><a href="{{ route('portal.tokens.documents.preview', [$token, $document]) }}" target="_blank" rel="noopener">{{ $document->original_name }}</a>
                        <span class="text-secondary">&middot; {{ $document->created_at?->format('d M Y, H:i') }}</span>
                    </span>
                    @if($open)
                        <span class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" name="remove_documents[]" value="{{ $document->id }}" id="remove-document-{{ $document->id }}" data-remove-document @checked(in_array($document->id, $removed, true))>
                            <label class="form-check-label" for="remove-document-{{ $document->id }}">Remove</label>
                        </span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if($open)
        {{-- Disabled while the row no longer applies, so only the Remove checkboxes above are sent. --}}
        <fieldset data-upload-controls @if($noLongerRequired) hidden disabled @endif>
        @if($link !== null)
            @php
                $source = old('attested_source.'.$key)
                    ?? ($item?->attested_document_id ? 'portal' : ($requirement->reusable_for_company || $currentFiles->isNotEmpty() || $link['choices']->isEmpty() ? 'upload' : 'portal'));
                $selectedLink = (string) old($link['input'].'.'.$key, $item?->attested_document_id);
            @endphp
            <div data-attested-choice>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="attested_source[{{ $key }}]" id="{{ $fieldId }}-source-portal" value="portal" data-attested-source @checked($source === 'portal') @disabled($link['choices']->isEmpty())>
                    <label class="form-check-label" for="{{ $fieldId }}-source-portal">{{ $link['choose'] }}</label>
                </div>
                <div class="ms-4 mt-2 mb-3" data-attested-panel>
                    <label class="visually-hidden" for="{{ $fieldId }}-link">{{ $link['label'] }}</label>
                    <select class="form-select" id="{{ $fieldId }}-link" name="{{ $link['input'] }}[{{ $key }}]" data-attested-select data-link-label="{{ $link['label'] }}" data-attested-for="portal" data-required-when-active="{{ $needsFile ? 1 : 0 }}">
                        <option value="">{{ $link['placeholder'] }}</option>
                        @foreach($link['choices'] as $choice)
                            <option value="{{ $choice->id }}" data-company-id="{{ $choice->token->company_id }}" @selected($selectedLink === (string) $choice->id)>{{ $choice->token->token_number }} &middot; {{ $choice->token->company?->name }} &middot; {{ $choice->original_name }}</option>
                        @endforeach
                    </select>
                    @if($link['choices']->isEmpty())
                        <div class="form-text">{{ $link['empty'] }}</div>
                    @elseif($requirement->reusable_for_company)
                        <div class="form-text">Only files the High Commission verified on your earlier applications for the same company are listed. The High Commission checks the file again for this application.</div>
                        <div class="form-check mt-2">
                            <input class="form-check-input" type="checkbox" id="{{ $fieldId }}-reuse-confirmed" name="reuse_confirmed[{{ $key }}]" value="1" data-attested-for="portal" data-required-when-active="1" @checked(old('reuse_confirmed.'.$key))>
                            <label class="form-check-label" for="{{ $fieldId }}-reuse-confirmed">I confirm these company documents are still valid, unchanged, and authorized for use in this application.</label>
                        </div>
                    @endif
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="attested_source[{{ $key }}]" id="{{ $fieldId }}-source-upload" value="upload" data-attested-source @checked($source === 'upload')>
                    <label class="form-check-label" for="{{ $fieldId }}-source-upload">{{ $link['upload'] }}</label>
                </div>
                <div class="ms-4 mt-2" data-attested-panel>
                    <label class="visually-hidden" for="{{ $fieldId }}-file">{{ $link['uploadLabel'] }}</label>
                    <input class="form-control{{ $messages->isNotEmpty() ? ' is-invalid' : '' }}" id="{{ $fieldId }}-file" type="file" name="{{ $fileInput['name'] }}" accept=".pdf,application/pdf"
                        @if($requirement->allows_multiple_files) multiple @endif
                        data-attested-for="upload" data-required-when-active="{{ $needsFile ? 1 : 0 }}" data-max-bytes="{{ $fileInput['maxBytes'] }}" data-max-label="{{ $requirement->max_file_size_mb }} MB">
                    <div class="form-text">{{ $requirement->fileRuleSummary() }}</div>
                </div>
            </div>
        @else
            <label class="form-label" for="{{ $fieldId }}-file">{{ $currentFiles->isEmpty() ? 'Upload' : ($requirement->allows_multiple_files ? 'Add more files' : 'Replace the file') }}</label>
            <input class="form-control{{ $messages->isNotEmpty() ? ' is-invalid' : '' }}" id="{{ $fieldId }}-file" type="file" name="{{ $fileInput['name'] }}" accept=".pdf,application/pdf"
                @if($requirement->allows_multiple_files) multiple @endif
                data-max-bytes="{{ $fileInput['maxBytes'] }}" data-max-label="{{ $requirement->max_file_size_mb }} MB" @if($needsFile) data-required-file @endif @required($needsFile && $slot === 0)>
            <div class="form-text">{{ $requirement->fileRuleSummary() }}</div>
        @endif

        @if($allowsException)
            <div class="mt-3" data-exception-panel @if($isProvided) hidden @endif>
                <label class="form-label small" for="{{ $fieldId }}-exception">If you cannot provide this document, explain why</label>
                <textarea class="form-control form-control-sm{{ $errors->has('exception_reasons.'.$key) ? ' is-invalid' : '' }}" id="{{ $fieldId }}-exception" name="exception_reasons[{{ $key }}]" rows="2" maxlength="2000" @disabled($isProvided)>{{ old('exception_reasons.'.$key, $item?->exception_reason) }}</textarea>
                <div class="form-text">The High Commission decides whether the explanation is accepted. Uploading a file replaces the explanation.</div>
            </div>
        @endif
        </fieldset>
    @elseif($isCorrection)
        @if($isExplained)
            <p class="small mb-2 text-break"><strong>Your explanation:</strong> {{ $item->exception_reason }}</p>
        @endif
        <p class="small text-secondary mb-0"><i class="bi bi-lock me-1" aria-hidden="true"></i>{{ $status === \App\DocumentReviewStatus::Verified ? 'Verified by the High Commission. No change is needed.' : ($status === \App\DocumentReviewStatus::NotApplicable ? 'Accepted by the High Commission. No change is needed.' : 'This document is not open for correction.') }}</p>
    @endif

    @foreach($messages as $message)
        <div class="text-danger small mt-2">{{ $message }}</div>
    @endforeach
</fieldset>
