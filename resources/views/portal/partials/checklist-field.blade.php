{{-- One required document on the portal form. $row is the token's checklist row for this requirement, if any. --}}
@php
    $item = $row['item'] ?? null;
    $open = ! $isCorrection || ($row['open'] ?? true);
    $currentFiles = $item?->documents ?? collect();
    $status = $item?->reviewStatus();
    $fieldId = 'requirement-'.$requirement->id;
    $errorKey = 'documents.'.$requirement->id;
    $messages = collect($errors->get($errorKey))
        ->merge(collect($errors->get($errorKey.'.*'))->flatten())
        ->merge($errors->get('attested_documents.'.$requirement->id))
        ->unique();
    $isProvided = $item?->isProvided() ?? false;
    $needsFile = $requirement->is_required && (! $isProvided || (($status?->needsCorrection() ?? false) && ! $requirement->allows_multiple_files));
    $removed = array_map('intval', (array) old('remove_documents', []));
    $fileInput = [
        'name' => 'documents['.$requirement->id.']'.($requirement->allows_multiple_files ? '[]' : ''),
        'maxBytes' => $requirement->max_file_size_mb * 1024 * 1024,
    ];
@endphp
<fieldset class="border rounded-3 p-3 mb-3{{ $messages->isNotEmpty() ? ' border-danger' : '' }}" id="{{ $fieldId }}" data-checklist-requirement="{{ $requirement->id }}"
    @if($requirement->required_above_workers !== null) data-required-above-workers="{{ $requirement->required_above_workers }}" @endif>
    <legend class="h6 mb-1 float-none w-auto">
        {{ $number }}. {{ $requirement->name }}
        @if($requirement->is_required)
            <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span>
        @else
            <span class="small text-secondary fw-normal">(optional)</span>
        @endif
    </legend>
    <p class="small text-secondary mb-2">
        {{ $requirement->description }}
        @if($requirement->checklist_reference) &middot; Checklist ref. {{ $requirement->checklist_reference }}@endif
    </p>
    <div class="d-flex flex-wrap gap-2 mb-2">
        @if($requirement->required_above_workers !== null)<span class="badge text-bg-light">Needed for more than {{ $requirement->required_above_workers }} workers</span>@endif
        @if($requirement->requires_original_verification)<span class="badge text-bg-light">Bring the originals to the High Commission</span>@endif
        @if($requirement->is_sensitive)<span class="badge text-bg-light"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Restricted file</span>@endif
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

    @if($item?->attestedDocument)
        <p class="small mb-2"><i class="bi bi-patch-check text-success me-1" aria-hidden="true"></i>Attested demand letter chosen:
            <a href="{{ route('portal.tokens.documents.preview', [$item->attestedDocument->token_id, $item->attestedDocument]) }}" target="_blank" rel="noopener">{{ $item->attestedDocument->token?->token_number }}</a>
            ({{ $item->attestedDocument->original_name }})</p>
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
                            <input class="form-check-input" type="checkbox" name="remove_documents[]" value="{{ $document->id }}" id="remove-document-{{ $document->id }}" @checked(in_array($document->id, $removed, true))>
                            <label class="form-check-label" for="remove-document-{{ $document->id }}">Remove</label>
                        </span>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif

    @if($open)
        @if($requirement->accepts_attested_demand_letter)
            @php
                $source = old('attested_source.'.$requirement->id)
                    ?? ($item?->attested_document_id ? 'portal' : ($currentFiles->isNotEmpty() || $attestedLetters->isEmpty() ? 'upload' : 'portal'));
                $selectedLetter = (string) old('attested_documents.'.$requirement->id, $item?->attested_document_id);
            @endphp
            <div data-attested-choice>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="attested_source[{{ $requirement->id }}]" id="{{ $fieldId }}-source-portal" value="portal" data-attested-source @checked($source === 'portal') @disabled($attestedLetters->isEmpty())>
                    <label class="form-check-label" for="{{ $fieldId }}-source-portal">Choose a demand letter the High Commission attested in the portal</label>
                </div>
                <div class="ms-4 mt-2 mb-3" data-attested-panel>
                    <label class="visually-hidden" for="{{ $fieldId }}-letter">Attested demand letter</label>
                    <select class="form-select" id="{{ $fieldId }}-letter" name="attested_documents[{{ $requirement->id }}]" data-attested-select data-attested-for="portal" data-required-when-active="{{ $needsFile ? 1 : 0 }}">
                        <option value="">Select an attested demand letter</option>
                        @foreach($attestedLetters as $letter)
                            <option value="{{ $letter->id }}" data-company-id="{{ $letter->token->company_id }}" @selected($selectedLetter === (string) $letter->id)>{{ $letter->token->token_number }} &middot; {{ $letter->token->company?->name }} &middot; {{ $letter->original_name }}</option>
                        @endforeach
                    </select>
                    @if($attestedLetters->isEmpty())
                        <div class="form-text">You have no demand letters attested in the portal yet. Upload a copy instead.</div>
                    @endif
                </div>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="attested_source[{{ $requirement->id }}]" id="{{ $fieldId }}-source-upload" value="upload" data-attested-source @checked($source === 'upload')>
                    <label class="form-check-label" for="{{ $fieldId }}-source-upload">Upload a copy (for older records that are not in the portal)</label>
                </div>
                <div class="ms-4 mt-2" data-attested-panel>
                    <label class="visually-hidden" for="{{ $fieldId }}-file">Copy of the attested demand letter</label>
                    <input class="form-control{{ $messages->isNotEmpty() ? ' is-invalid' : '' }}" id="{{ $fieldId }}-file" type="file" name="{{ $fileInput['name'] }}" accept=".pdf,application/pdf"
                        data-attested-for="upload" data-required-when-active="{{ $needsFile ? 1 : 0 }}" data-max-bytes="{{ $fileInput['maxBytes'] }}" data-max-label="{{ $requirement->max_file_size_mb }} MB">
                    <div class="form-text">{{ $requirement->fileRuleSummary() }}</div>
                </div>
            </div>
        @else
            <label class="form-label" for="{{ $fieldId }}-file">{{ $currentFiles->isEmpty() ? 'Upload' : ($requirement->allows_multiple_files ? 'Add more files' : 'Replace the file') }}</label>
            <input class="form-control{{ $messages->isNotEmpty() ? ' is-invalid' : '' }}" id="{{ $fieldId }}-file" type="file" name="{{ $fileInput['name'] }}" accept=".pdf,application/pdf"
                @if($requirement->allows_multiple_files) multiple @endif
                data-max-bytes="{{ $fileInput['maxBytes'] }}" data-max-label="{{ $requirement->max_file_size_mb }} MB" @required($needsFile)>
            <div class="form-text">{{ $requirement->fileRuleSummary() }}</div>
        @endif
    @elseif($isCorrection)
        <p class="small text-secondary mb-0"><i class="bi bi-lock me-1" aria-hidden="true"></i>{{ $status === \App\DocumentReviewStatus::Verified ? 'Verified by the High Commission. No change is needed.' : 'This document is not open for correction.' }}</p>
    @endif

    @foreach($messages as $message)
        <div class="text-danger small mt-2">{{ $message }}</div>
    @endforeach
</fieldset>
