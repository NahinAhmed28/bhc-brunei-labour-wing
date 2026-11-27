@forelse($tokenDocuments as $type => $documents)
    <section class="{{ !$loop->last ? 'border-bottom pb-4 mb-4' : 'mb-4' }}" aria-label="{{ ucwords(str_replace('-', ' ', $type)) }}">
        <h3 class="h5 mb-3">{{ ucwords(str_replace('-', ' ', $type)) }}</h3>
        @foreach($documents as $document)
            <div class="{{ !$loop->last ? 'mb-4' : '' }}">
                <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-3">
                    <div class="text-break">
                        <strong>{{ $document->original_name }}</strong>
                        <div class="small text-secondary">Version {{ $document->version }} &middot; {{ $document->created_at?->format('d M Y, H:i') }}</div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('portal.tokens.documents.preview', [$token, $document]) }}" target="_blank" rel="noopener">Preview</a>
                        <a class="btn btn-sm btn-outline-primary" href="{{ route('portal.tokens.documents.download', [$token, $document]) }}"><i class="bi bi-download me-1" aria-hidden="true"></i>Download</a>
                    </div>
                </div>
                @if($document->mime_type === 'application/pdf')
                    <div class="ratio ratio-4x3 mb-3 border rounded"><iframe src="{{ route('portal.tokens.documents.preview', [$token, $document]) }}" title="{{ $document->original_name }} preview" loading="lazy"></iframe></div>
                @elseif(in_array($document->mime_type, ['image/jpeg', 'image/png'], true))
                    <a href="{{ route('portal.tokens.documents.preview', [$token, $document]) }}" target="_blank" rel="noopener"><img class="img-fluid rounded border mb-3" src="{{ route('portal.tokens.documents.preview', [$token, $document]) }}" alt="{{ $document->original_name }}" loading="lazy"></a>
                @endif

                @can('uploadDocuments', $token)
                    @php
                        $formKey = 'replace-document-'.$document->id;
                        $isSubmittedForm = old('form_key') === $formKey;
                        $isPdfOnly = $type === 'demand-letter';
                    @endphp
                    <form method="post" action="{{ route('portal.tokens.documents.update', [$token, $document]) }}" enctype="multipart/form-data" class="mb-3">
                        @csrf
                        @method('put')
                        <input type="hidden" name="type" value="{{ $type }}">
                        <input type="hidden" name="form_key" value="{{ $formKey }}">
                        <label class="form-label" for="{{ $formKey }}-file">Upload an updated version</label>
                        <input class="form-control{{ $isSubmittedForm && $errors->has('file') ? ' is-invalid' : '' }}" id="{{ $formKey }}-file" type="file" name="file" accept="{{ $isPdfOnly ? '.pdf,application/pdf' : '.pdf,.jpg,.jpeg,.png' }}" required>
                        @if($isSubmittedForm && $errors->has('file'))<div class="invalid-feedback">{{ $errors->first('file') }}</div>@endif
                        <div class="form-text mb-3">{{ $isPdfOnly ? 'PDF only' : 'PDF, JPG or PNG' }}, up to 10 MB. The new file replaces this one as the current version.</div>
                        <label class="form-label" for="{{ $formKey }}-notes">Note / Description (optional)</label>
                        <textarea class="form-control{{ $isSubmittedForm && $errors->has('portal_notes') ? ' is-invalid' : '' }}" id="{{ $formKey }}-notes" name="portal_notes" rows="3" maxlength="5000">{{ $isSubmittedForm ? old('portal_notes') : $token->portal_notes }}</textarea>
                        @if($isSubmittedForm && $errors->has('portal_notes'))<div class="invalid-feedback">{{ $errors->first('portal_notes') }}</div>@endif
                        <div class="form-text mb-3">Describe what you changed. The note is saved with the new version.</div>
                        <button class="btn btn-outline-primary" type="submit">Upload new version</button>
                    </form>
                @endcan

                @php
                    $versions = $token->documents->filter(fn ($version) => $version->type === $type && $version->collection_key === $document->collection_key)->sortByDesc('version');
                @endphp
                <details class="small">
                    <summary>Version history ({{ $versions->count() }})</summary>
                    <ul class="list-unstyled mt-2 mb-0">
                        @foreach($versions as $version)
                            <li class="d-flex flex-wrap justify-content-between gap-2 py-2 border-bottom">
                                <span class="text-break">Version {{ $version->version }} &middot; {{ $version->original_name }}<br><span class="text-secondary">{{ $version->created_at?->format('d M Y, H:i') }}</span></span>
                                <a href="{{ route('portal.tokens.documents.download', [$token, $version]) }}" aria-label="Download {{ $version->original_name }} version {{ $version->version }}">Download version {{ $version->version }}</a>
                            </li>
                        @endforeach
                    </ul>
                </details>
            </div>
        @endforeach
    </section>
@empty
    <p class="text-secondary">No documents have been uploaded yet.</p>
@endforelse

@can('uploadDocuments', $token)
    @php($isNewDocumentForm = old('form_key') === 'new-document')
    <form method="post" action="{{ route('portal.tokens.documents.store', $token) }}" enctype="multipart/form-data" class="border-top pt-4">
        @csrf
        <input type="hidden" name="form_key" value="new-document">
        <h3 class="h5 mb-3">Add a document</h3>
        <div class="mb-3">
            <label class="form-label" for="new-document-type">Document type</label>
            <select class="form-select" id="new-document-type" name="type" required>
                @unless($tokenDocuments->has('demand-letter'))<option value="demand-letter" @selected($isNewDocumentForm && old('type') === 'demand-letter')>Demand Letter</option>@endunless
                <option value="confirmation-letter" @selected($isNewDocumentForm && old('type') === 'confirmation-letter')>Confirmation Letter</option>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="new-document-file">File</label>
            <input class="form-control{{ $isNewDocumentForm && $errors->has('file') ? ' is-invalid' : '' }}" id="new-document-file" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png" required>
            @if($isNewDocumentForm && $errors->has('file'))<div class="invalid-feedback">{{ $errors->first('file') }}</div>@endif
            <div class="form-text">Demand letters must be PDF. Confirmation letters may be PDF, JPG or PNG. Up to 10 MB.</div>
        </div>
        <div class="mb-3">
            <label class="form-label" for="new-document-notes">Note / Description (optional)</label>
            <textarea class="form-control{{ $isNewDocumentForm && $errors->has('portal_notes') ? ' is-invalid' : '' }}" id="new-document-notes" name="portal_notes" rows="3" maxlength="5000">{{ $isNewDocumentForm ? old('portal_notes') : $token->portal_notes }}</textarea>
            @if($isNewDocumentForm && $errors->has('portal_notes'))<div class="invalid-feedback">{{ $errors->first('portal_notes') }}</div>@endif
        </div>
        <button class="btn btn-primary" type="submit"><i class="bi bi-upload me-2" aria-hidden="true"></i>Upload document</button>
    </form>
@endcan
