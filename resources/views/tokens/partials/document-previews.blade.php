{{--
    Preview pane of the token pop-up: the documents of the token's own category, then any official letters.
    Each document loads when its section is opened. Restricted files never open by themselves, because every
    preview of one is recorded in the audit trail.
--}}
@php
    $categoryName = $token->category?->name ?? 'Token';
    $canOpenRestricted = auth()->user()->isAdmin();
    $sections = $checklistRows->map(fn (array $row): array => [
        'kicker' => $row['requirement']->checklist_reference ? 'Ref. '.$row['requirement']->checklist_reference : 'Required documents',
        'title' => $row['label'],
        'documents' => collect([$row['item']?->attestedDocument])->filter()->merge($row['item']?->documents ?? [])->values(),
        'explanation' => $row['item']?->hasException() ? $row['item']->exception_reason : null,
    ]);
    foreach (['confirmation-letter' => 'Confirmation Letter', 'demand-letter' => 'Demand Letter'] as $type => $label) {
        foreach ($tokenDocuments->get($type, collect()) as $letter) {
            $sections->push(['kicker' => 'Version '.$letter->version, 'title' => $label, 'documents' => collect([$letter]), 'explanation' => null]);
        }
    }
    $openSection = $sections->search(fn (array $section): bool => $section['documents']->contains(fn ($document): bool => ! $document->isRestricted()));
@endphp
<aside class="col-lg-5 token-document-pane" aria-label="{{ $categoryName }} document previews">
    <div class="token-document-pane-header">
        <span class="detail-label">Document previews</span>
        <strong>{{ $categoryName }}</strong>
        <p class="mb-0">Open a document to preview or download it.</p>
    </div>

    @forelse($sections as $index => $section)
        <details class="token-document-slot" data-document-preview @if($index === $openSection) open @endif>
            <summary class="token-document-slot-header">
                <span>
                    <span class="token-document-kicker">{{ $section['kicker'] }}</span>
                    <strong class="d-block">{{ $section['title'] }}</strong>
                </span>
                <span class="small text-secondary text-nowrap">{{ $section['documents']->isNotEmpty() ? $section['documents']->count().' '.\Illuminate\Support\Str::plural('file', $section['documents']->count()) : ($section['explanation'] ? 'Explained' : 'Not uploaded') }}</span>
            </summary>
            @forelse($section['documents'] as $document)
                @if($document->isRestricted() && ! $canOpenRestricted)
                    <p class="token-document-filename mb-0">{{ $document->original_name }}<br><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Restricted — administrators only</p>
                @else
                    <div class="token-document-preview">
                        @if(str_starts_with((string) $document->mime_type, 'image/'))
                            <img src="{{ route('documents.preview', $document) }}" alt="Preview of {{ $section['title'] }} for {{ $token->token_number }}" loading="lazy">
                        @else
                            <iframe src="{{ route('documents.preview', $document) }}" title="Preview of {{ $section['title'] }} for {{ $token->token_number }}" loading="lazy"></iframe>
                        @endif
                    </div>
                    <p class="token-document-filename mb-0 d-flex flex-wrap justify-content-between align-items-center gap-2">
                        <span>{{ $document->original_name }} · {{ number_format($document->size / 1024, 1) }} KB</span>
                        <a class="btn btn-sm btn-light" href="{{ route('documents.download', $document) }}"><i class="bi bi-download me-1" aria-hidden="true"></i>Download</a>
                    </p>
                @endif
            @empty
                <div class="token-document-empty">
                    <i class="bi bi-file-earmark-arrow-up" aria-hidden="true"></i>
                    <p class="mb-0 text-break">{{ $section['explanation'] ?? 'Nothing uploaded.' }}</p>
                </div>
            @endforelse
        </details>
    @empty
        <section class="token-document-slot">
            <div class="token-document-empty mt-3">
                <i class="bi bi-file-earmark-arrow-up" aria-hidden="true"></i>
                <p class="mb-0">No {{ $categoryName }} document has been uploaded.</p>
            </div>
        </section>
    @endforelse
</aside>
