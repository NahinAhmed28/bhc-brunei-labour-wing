{{--
    Step 4 of the portal form: what was entered and, per document, what will be sent. The server fills in
    the saved state; the form script keeps it in step with the choices made on the page (files chosen,
    reused or explained documents, category and recommended workers).
--}}
@php
    $selectedCompany = $token->exists ? $token->company : $companies->firstWhere('id', (int) old('company_id'));
    $fields = [
        ['Agency', null, $token->exists ? $token->agency?->name : auth()->user()->agency?->name, true],
        ['Company', $token->exists ? null : 'company_id', $selectedCompany?->name, true],
        ['Service category', $isCorrection ? null : 'token_category_id', $selectedCategory?->name, true],
    ];
    foreach ($quantityFields as [$code, $field, $fieldLabel]) {
        $fields[] = [$fieldLabel, $field, old($field, $token->$field), $selectedCode === $code];
    }
    $fields[] = ['Recommended workers', $isCorrection ? null : 'recommended_workers', is_numeric($recommendedWorkers) ? $recommendedLabel((int) $recommendedWorkers) : null, $supportsRecommendedWorkers];
    $fields[] = ['Note / Description', 'portal_notes', old('portal_notes', $token->portal_notes), true];
@endphp
<dl class="row g-3 mb-4">
    @foreach($fields as [$fieldLabel, $source, $value, $visible])
        <div class="col-sm-6" data-review-field @if($source) data-review-source="{{ $source }}" @endif @unless($visible) hidden @endunless>
            <dt class="detail-label">{{ $fieldLabel }}</dt>
            <dd class="detail-value mb-0 text-break" data-review-value>{{ filled($value) ? $value : 'Not entered' }}</dd>
        </div>
    @endforeach
</dl>

<h3 class="h6">Documents</h3>
@if($selectedCategory === null || $selectedCategory->documentRequirements->isEmpty())
    <p class="small text-secondary">Only the documents of the selected service category are sent.</p>
@endif
{{-- Only the selected category's documents, and only the recommended workers chosen. --}}
<ul class="list-unstyled small mb-0" data-review-list>
    @foreach($formRows->get($selectedCategory?->id, []) as $formRow)
        @continue(! $formRow['shown'])
        @php
            $reviewItem = $formRow['row']['item'] ?? null;
            $reviewRequirement = $formRow['requirement'];
            $isDemandLetter = (bool) $reviewRequirement->provides_demand_letter;
            $state = match (true) {
                $reviewItem !== null && $reviewItem->documents->isNotEmpty() => 'Already uploaded: '.$reviewItem->documents->pluck('original_name')->join(', '),
                $reviewItem?->attestedDocument !== null => ($reviewRequirement->reusable_for_company ? 'Reused verified file' : 'Attested demand letter chosen').' from '.$reviewItem->attestedDocument->token?->token_number,
                ! $isDemandLetter && ($reviewItem?->hasException() ?? false) => 'Explained why it is not available',
                default => null,
            };
            $isMissing = $state === null && ($reviewRequirement->is_required || $isDemandLetter);
        @endphp
        {{-- The flex layout sits on the inner div: Bootstrap's d-flex is !important and would override the hidden attribute. --}}
        <li class="py-2 border-bottom" data-review-row="{{ $formRow['key'] }}">
            <div class="d-flex flex-wrap justify-content-between gap-2">
                <span class="fw-semibold" data-review-label>{{ $formRow['number'] }}. {{ $formRow['label'] }}</span>
                <span class="{{ $isMissing ? 'text-danger fw-semibold' : 'text-secondary' }}" data-review-state>{{ $state ?? ($isMissing ? 'Missing' : 'Not provided (optional)') }}</span>
            </div>
        </li>
    @endforeach
</ul>
{{-- The form script adds a line from this when another category or more recommended workers are chosen. --}}
<template data-review-row-template>
    <li class="py-2 border-bottom" data-review-row>
        <div class="d-flex flex-wrap justify-content-between gap-2">
            <span class="fw-semibold" data-review-label></span>
            <span data-review-state></span>
        </div>
    </li>
</template>
