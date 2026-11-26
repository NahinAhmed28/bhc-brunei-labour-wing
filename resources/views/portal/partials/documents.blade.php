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
                    <form method="post" action="{{ route('portal.tokens.documents.update', [$token, $document]) }}" enctype="multipart/form-data" class="mb-3">
                        @csrf
                        @method('put')
                        <input type="hidden" name="type" value="{{ $type }}">
                        <label class="form-label" for="replace-document-{{ $document->id }}">Upload an updated version</label>
                        <input class="form-control mb-2" id="replace-document-{{ $document->id }}" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png" required>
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
    <form method="post" action="{{ route('portal.tokens.documents.store', $token) }}" enctype="multipart/form-data" class="border-top pt-4">
        @csrf
        <h3 class="h5 mb-3">Add a document</h3>
        <div class="mb-3">
            <label class="form-label" for="new-document-type">Document type</label>
            <select class="form-select" id="new-document-type" name="type" required>
                @unless($tokenDocuments->has('demand-letter'))<option value="demand-letter">Demand Letter</option>@endunless
                <option value="confirmation-letter">Confirmation Letter</option>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label" for="new-document-file">File</label>
            <input class="form-control" id="new-document-file" type="file" name="file" accept=".pdf,.jpg,.jpeg,.png" required>
        </div>
        <button class="btn btn-primary" type="submit"><i class="bi bi-upload me-2" aria-hidden="true"></i>Upload document</button>
    </form>
@endcan
