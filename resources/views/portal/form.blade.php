@extends('layouts.app')

@php
    $isCorrection = $token->exists && ! $token->is_draft;
    $isDraft = $token->exists && $token->is_draft;
    $pageTitle = $isCorrection ? 'Update demand information' : ($isDraft ? 'Continue draft application' : 'New token');
    $backUrl = $token->exists ? route('portal.tokens.show', $token) : route('portal.tokens.index');
@endphp

@section('title', $pageTitle)

@section('content')
    <div class="mb-4">
        <a class="small text-decoration-none" href="{{ $backUrl }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to {{ $token->exists ? 'token' : 'my tokens' }}</a>
        <h1 class="page-title mt-3">{{ $pageTitle }}</h1>
        <p class="page-lead mb-0">
            @if($isCorrection)
                {{ $token->token_number }} &middot; Fix the documents the High Commission marked, then resubmit.
            @elseif($isDraft)
                This draft has not been sent to the High Commission. Finish it and submit it when every required document is ready.
            @else
                Choose the service category and enter your demand information. Your token number will be generated when you submit.
            @endif
        </p>
    </div>

    @if(session('warning'))
        <div class="alert alert-warning" role="alert"><i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i>{{ session('warning') }}</div>
    @endif

    @php
        $selectedCategory = $categories->firstWhere('id', (int) old('token_category_id', $token->token_category_id));
        $selectedCode = strtoupper($selectedCategory?->code ?? '');
        $quantityFields = [
            ['DLS', 'demanded_workers', 'Demanded workers', null],
            ['VA', 'required_visa_attestation', 'Number of workers', 'How many workers this visa attestation application covers. Above 5 workers, the company-wide LD and wage records are also required.'],
            ['CPA', 'required_worker_changes', 'Workers requiring change', null],
        ];
        $recommendedWorkers = $isCorrection ? $token->recommendedWorkerCount() : old('recommended_workers', $token->recommended_workers);
        $supportsRecommendedWorkers = $selectedCategory?->supportsRecommendedWorkers() ?? false;
        $recommendedCount = $supportsRecommendedWorkers && is_numeric($recommendedWorkers) ? (int) $recommendedWorkers : 0;
        $recommendedLabel = fn (int $count): string => $count === 0 ? 'None' : $count.' '.\Illuminate\Support\Str::plural('worker', $count);
        $holdsDemandLetter = \App\Services\TokenChecklistService::checklistHoldsDemandLetter($selectedCategory);
        $acceptsDemandLetter = ! $token->exists || ($isDraft && ! $hasDemandLetter);

        // Every upload row the form can show: one per section, and one per possible recommended worker for a per-worker section.
        $formRows = $categories->mapWithKeys(fn ($category) => [$category->id => $category->documentRequirements->values()->flatMap(
            fn ($requirement, $index) => collect(\App\Services\TokenChecklistService::slotsFor($requirement))->map(function (int $slot) use ($category, $requirement, $index, $token, $checklistRows, $selectedCategory, $recommendedCount): array {
                $key = \App\Services\TokenChecklistService::rowKey($requirement, $slot);

                return [
                    'key' => $key,
                    'slot' => $slot,
                    'number' => $index + ($slot > 0 ? $slot : 1),
                    'label' => \App\Services\TokenChecklistService::rowLabel($requirement, $slot),
                    'requirement' => $requirement,
                    'row' => $token->token_category_id === $category->id ? $checklistRows->get($key) : null,
                    'shown' => $selectedCategory?->id === $category->id && ($slot === 0 || $slot <= $recommendedCount),
                ];
            }))]);

        // The step that holds the first error, so the form opens where something needs fixing.
        $stepOfError = fn (string $key): int => match (true) {
            in_array($key, ['company_id', 'token_category_id'], true) => 1,
            \Illuminate\Support\Str::startsWith($key, ['documents', 'attested_', 'reused_', 'reuse_confirmed', 'exception_', 'remove_documents', 'demand_letter']) => 3,
            $key === 'action' => 4,
            default => 2,
        };
        $initialStep = $errors->any() ? $stepOfError((string) $errors->keys()[0]) : ($isCorrection ? 3 : 1);
        $steps = [1 => 'Company and agency details', 2 => 'Recruitment details', 3 => 'Document uploads', 4 => 'Review and submit'];
    @endphp

    <form method="post" action="{{ $token->exists ? route('portal.tokens.update', $token) : route('portal.tokens.store') }}" enctype="multipart/form-data" data-portal-demand-form data-initial-step="{{ $initialStep }}" data-max-file-uploads="{{ $uploadLimits['files'] }}" data-max-post-bytes="{{ $uploadLimits['bytes'] }}">
        @csrf
        @if($token->exists) @method('put') @endif

        {{-- Shown by the step script; without JavaScript every step is shown one below the other. --}}
        <nav class="mb-4" aria-label="Application steps" data-step-nav hidden>
            <ol class="list-unstyled d-flex flex-wrap gap-2 mb-0">
                @foreach($steps as $number => $title)
                    <li><button class="btn btn-sm btn-outline-primary" type="button" data-step-target="{{ $number }}" aria-controls="portal-step-{{ $number }}"><span class="fw-semibold">{{ $number }}.</span> {{ $title }}</button></li>
                @endforeach
            </ol>
        </nav>

        <section id="portal-step-1" data-form-step="1" aria-labelledby="portal-step-1-title">
            <div class="card mb-4">
                <div class="card-header bg-white p-4">
                    <h2 class="section-title mb-0" id="portal-step-1-title" tabindex="-1"><span class="small text-secondary d-block fw-normal">Step 1 of 4</span>{{ $steps[1] }}</h2>
                </div>
                <div class="card-body p-4">
                    <div class="row g-4">
                        <div class="col-md-6">
                            <div class="form-label">Agency</div>
                            <p class="form-control-plaintext mb-0">{{ $token->exists ? $token->agency?->name : auth()->user()->agency?->name }}</p>
                        </div>
                        <div class="col-md-6">
                            @if($token->exists)
                                <div class="form-label">Company</div>
                                <p class="form-control-plaintext mb-0" data-fixed-company-id="{{ $token->company_id }}">{{ $token->company?->name }}</p>
                            @else
                                <label class="form-label" for="portal-company">Company *</label>
                                <select class="form-select @error('company_id') is-invalid @enderror" id="portal-company" name="company_id" required data-portal-company>
                                    <option value="">Select a company</option>
                                    @foreach($companies as $company)
                                        <option value="{{ $company->id }}" @selected(old('company_id') == $company->id)>{{ $company->name }}</option>
                                    @endforeach
                                </select>
                                @error('company_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            @endif
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="portal-category">Service category *</label>
                            <select class="form-select @error('token_category_id') is-invalid @enderror" id="portal-category" name="token_category_id" required data-portal-category @disabled($isCorrection)>
                                <option value="">Select a service category</option>
                                @foreach($categories as $category)
                                    <option value="{{ $category->id }}" data-category-code="{{ strtoupper($category->code) }}" data-supports-recommended-workers="{{ $category->supportsRecommendedWorkers() ? 1 : 0 }}" data-holds-demand-letter="{{ \App\Services\TokenChecklistService::checklistHoldsDemandLetter($category) ? 1 : 0 }}" @selected(old('token_category_id', $token->token_category_id) == $category->id)>{{ $category->name }} ({{ $category->code }})</option>
                                @endforeach
                            </select>
                            @error('token_category_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">{{ $isCorrection ? 'The service category cannot change after submission.' : 'The documents you need to upload depend on the category.' }}</div>
                        </div>
                    </div>
                </div>
            </div>
            @include('portal.partials.form-step-controls', ['step' => 1])
        </section>

        <section id="portal-step-2" data-form-step="2" aria-labelledby="portal-step-2-title">
            <div class="card mb-4">
                <div class="card-header bg-white p-4">
                    <h2 class="section-title mb-0" id="portal-step-2-title" tabindex="-1"><span class="small text-secondary d-block fw-normal">Step 2 of 4</span>{{ $steps[2] }}</h2>
                </div>
                <div class="card-body p-4">
                    <div class="row g-4">
                        @foreach($quantityFields as [$code, $field, $label, $hint])
                            <div class="col-md-6" data-portal-fields="{{ $code }}" @if($selectedCode !== $code) hidden @endif>
                                <label class="form-label" for="portal-{{ $field }}">{{ $label }} *</label>
                                <input class="form-control @error($field) is-invalid @enderror" id="portal-{{ $field }}" type="number" name="{{ $field }}" min="1" max="10000" step="1" value="{{ old($field, $token->$field) }}" @required($selectedCode === $code) @disabled($selectedCode !== $code)>
                                @error($field)<div class="invalid-feedback">{{ $message }}</div>@enderror
                                @if($hint)<div class="form-text">{{ $hint }}</div>@endif
                            </div>
                        @endforeach
                        <div class="col-md-6" data-portal-fields="recommended-workers" @unless($supportsRecommendedWorkers) hidden @endunless>
                            @if($isCorrection)
                                <div class="form-label">Recommended workers</div>
                                <p class="form-control-plaintext mb-0" data-fixed-recommended-workers="{{ $token->recommendedWorkerCount() }}">{{ $recommendedLabel($token->recommendedWorkerCount()) }}</p>
                                <div class="form-text">The number of recommended workers cannot change after submission.</div>
                            @else
                                <label class="form-label" for="portal-recommended-workers">Recommended workers *</label>
                                <select class="form-select @error('recommended_workers') is-invalid @enderror" id="portal-recommended-workers" name="recommended_workers" data-recommended-workers @required($supportsRecommendedWorkers) @disabled(! $supportsRecommendedWorkers)>
                                    <option value="" @selected(! is_numeric($recommendedWorkers))>Select</option>
                                    @foreach(range(0, \App\Models\Token::MAX_RECOMMENDED_WORKERS) as $count)
                                        <option value="{{ $count }}" @selected(is_numeric($recommendedWorkers) && (int) $recommendedWorkers === $count)>{{ $recommendedLabel($count) }}</option>
                                    @endforeach
                                </select>
                                @error('recommended_workers')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                <div class="form-text">Pre-selected workers the agency and company recommend by name, up to {{ \App\Models\Token::MAX_RECOMMENDED_WORKERS }}. Each one needs their own recommendation letters, declaration and passport copy.</div>
                            @endif
                        </div>
                        <div class="col-12">
                            <label class="form-label" for="portal-notes">Note / Description (optional)</label>
                            <textarea class="form-control @error('portal_notes') is-invalid @enderror" id="portal-notes" name="portal_notes" rows="4" maxlength="5000">{{ old('portal_notes', $token->portal_notes) }}</textarea>
                            @error('portal_notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">{{ $isCorrection ? 'Tell the High Commission what you changed.' : 'Add anything that will help the High Commission review this application.' }}</div>
                        </div>
                    </div>
                </div>
            </div>
            @include('portal.partials.form-step-controls', ['step' => 2])
        </section>

        <section id="portal-step-3" data-form-step="3" aria-labelledby="portal-step-3-title">
            <h2 class="section-title mb-3" id="portal-step-3-title" tabindex="-1"><span class="small text-secondary d-block fw-normal">Step 3 of 4</span>{{ $steps[3] }}</h2>
            @if($acceptsDemandLetter)
                <div class="card mb-4" data-demand-letter-field @if($holdsDemandLetter) hidden @endif>
                    <div class="card-body p-4">
                        <label class="form-label" for="portal-demand-letter">Demand letter PDF (optional)</label>
                        <input class="form-control @error('demand_letter') is-invalid @enderror" id="portal-demand-letter" type="file" name="demand_letter" accept=".pdf,application/pdf" data-max-bytes="{{ 10 * 1024 * 1024 }}" data-max-label="10 MB" @disabled($holdsDemandLetter)>
                        @error('demand_letter')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">PDF only, up to 10 MB. After you submit, you can add or replace documents only if the High Commission sends the token back to you.</div>
                    </div>
                </div>
            @endif

            <div class="card mb-4" data-no-checklist @if($selectedCategory !== null && $selectedCategory->documentRequirements->isNotEmpty()) hidden @endif>
                <div class="card-body p-4 small text-secondary">
                    No document list applies yet. Choose the service category in step 1 to see the documents it needs. If it has none, continue to review and submit.
                </div>
            </div>

            @if($categories->contains(fn ($category) => $category->documentRequirements->isNotEmpty()))
                <div class="card mb-4" data-checklist-card @if($selectedCategory === null || $selectedCategory->documentRequirements->isEmpty()) hidden @endif>
                    <div class="card-header bg-white p-4">
                        <h3 class="section-title mb-0">Required documents</h3>
                        <p class="small text-secondary mb-0 mt-1">
                            @if($isCorrection)
                                Replace the documents marked missing or invalid. Each new upload replaces the file the High Commission rejected.
                            @else
                                Upload each document in its own field. PDF files only. Where a section lists several documents, combine them into one PDF in the order shown. You can save a draft and add the rest later.
                            @endif
                        </p>
                    </div>
                    <div class="card-body p-4">
                        @foreach($categories as $category)
                            @continue($category->documentRequirements->isEmpty())
                            <fieldset class="checklist-category" data-checklist-category="{{ $category->id }}" data-worker-field="{{ $category->workerQuantityField() }}" @if($selectedCategory?->id !== $category->id) hidden disabled @endif>
                                <legend class="visually-hidden">{{ $category->name }} documents</legend>
                                @foreach($formRows[$category->id] as $formRow)
                                    @include('portal.partials.checklist-field', $formRow + ['isCorrection' => $isCorrection])
                                @endforeach
                            </fieldset>
                        @endforeach
                    </div>
                </div>
            @endif
            @include('portal.partials.form-step-controls', ['step' => 3])
        </section>

        <section id="portal-step-4" data-form-step="4" aria-labelledby="portal-step-4-title">
            <div class="card mb-4">
                <div class="card-header bg-white p-4">
                    <h2 class="section-title mb-0" id="portal-step-4-title" tabindex="-1"><span class="small text-secondary d-block fw-normal">Step 4 of 4</span>{{ $steps[4] }}</h2>
                    <p class="small text-secondary mb-0 mt-1">Check what you entered before you {{ $isCorrection ? 'resubmit' : 'submit' }}. Go back to any step to change it.</p>
                </div>
                <div class="card-body p-4">
                    @include('portal.partials.form-review', ['formRows' => $formRows])
                </div>
            </div>
            @include('portal.partials.form-step-controls', ['step' => 4])
        </section>

        <div class="alert alert-danger" role="alert" data-upload-limit-alert hidden></div>

        <div class="d-flex flex-wrap gap-3 align-items-center">
            @if($isCorrection)
                <button class="btn btn-primary" type="submit" name="action" value="resubmit" data-final-action><i class="bi bi-send me-2" aria-hidden="true"></i>Save and resubmit</button>
                <button class="btn btn-outline-primary" type="submit" name="action" value="save" formnovalidate>Save changes</button>
            @else
                <button class="btn btn-primary" type="submit" name="action" value="submit" data-final-action><i class="bi bi-send me-2" aria-hidden="true"></i>Submit application</button>
                <button class="btn btn-outline-primary" type="submit" name="action" value="draft" formnovalidate><i class="bi bi-save me-2" aria-hidden="true"></i>Save draft</button>
            @endif
            <a class="btn btn-light" href="{{ $backUrl }}">Cancel</a>
            <span class="small text-secondary">{{ $isCorrection ? 'Resubmitting locks the token again while the High Commission reviews it.' : 'After you submit, the token is locked while the High Commission reviews it.' }}</span>
        </div>
    </form>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-portal-demand-form]').forEach(function (form) {
    var category = form.querySelector('[data-portal-category]');
    var updateFields = function () {
        var selected = category.selectedOptions[0];
        var code = selected?.dataset.categoryCode || '';
        form.querySelectorAll('[data-portal-fields]').forEach(function (group) {
            var visible = group.dataset.portalFields === 'recommended-workers'
                ? selected?.dataset.supportsRecommendedWorkers === '1'
                : group.dataset.portalFields === code;
            group.hidden = !visible;
            group.querySelectorAll('input, select').forEach(function (input) {
                input.disabled = !visible;
                if (input.type === 'number' || input.type === 'select-one') {
                    input.required = visible;
                }
            });
        });
    };
    category.addEventListener('change', updateFields);
    updateFields();
});
</script>
<script>
document.querySelectorAll('[data-portal-demand-form]').forEach(function (form) {
    var category = form.querySelector('[data-portal-category]');
    var card = form.querySelector('[data-checklist-card]');
    var noChecklist = form.querySelector('[data-no-checklist]');
    var company = form.querySelector('[data-portal-company]');
    var fixedCompany = form.querySelector('[data-fixed-company-id]');
    var recommendedInput = form.querySelector('[data-recommended-workers]');
    var fixedRecommended = form.querySelector('[data-fixed-recommended-workers]');
    var demandLetter = form.querySelector('[data-demand-letter-field]');
    var limitAlert = form.querySelector('[data-upload-limit-alert]');
    var reviewList = form.querySelector('[data-review-list]');
    var reviewTemplate = form.querySelector('[data-review-row-template]');
    var addedReviewRows = {};

    var isOff = function (element) {
        return element.disabled || (typeof element.matches === 'function' && element.matches(':disabled'));
    };

    var workerCount = function (group) {
        var input = group.dataset.workerField ? form.querySelector('[name="' + group.dataset.workerField + '"]') : null;
        var value = input && !input.disabled ? parseInt(input.value, 10) : NaN;

        return isNaN(value) ? null : value;
    };

    var recommendedCount = function () {
        if (fixedRecommended) {
            return parseInt(fixedRecommended.dataset.fixedRecommendedWorkers, 10) || 0;
        }
        var value = recommendedInput && !recommendedInput.disabled ? parseInt(recommendedInput.value, 10) : NaN;

        return isNaN(value) ? 0 : value;
    };

    var updateAttestedChoice = function (choice) {
        var source = choice.querySelector('[data-attested-source]:checked');
        var selected = source ? source.value : 'upload';
        choice.querySelectorAll('[data-attested-for]').forEach(function (input) {
            var active = input.dataset.attestedFor === selected;
            input.disabled = !active;
            input.closest('[data-attested-panel]').hidden = !active;
            input.required = active && input.dataset.requiredWhenActive === '1';
        });
    };

    var filterAttestedLetters = function () {
        var companyId = company ? company.value : (fixedCompany ? fixedCompany.dataset.fixedCompanyId : '');
        form.querySelectorAll('[data-attested-select]').forEach(function (select) {
            Array.prototype.forEach.call(select.options, function (option) {
                if (!option.value) {
                    return;
                }
                option.hidden = companyId !== '' && option.dataset.companyId !== companyId;
                if (option.hidden && option.selected) {
                    select.value = '';
                }
            });
        });
    };

    /**
     * What the section will hold after saving: a new file, a linked document, the files kept, a saved
     * explanation the form no longer offers to change (a closed section of a returned token), or nothing.
     */
    var sectionProvided = function (item) {
        var names = [];
        item.querySelectorAll('input[type="file"]').forEach(function (input) {
            if (!isOff(input) && input.files) {
                Array.prototype.forEach.call(input.files, function (file) { names.push(file.name); });
            }
        });
        if (names.length) {
            return {state: 'file', text: 'New file chosen: ' + names.join(', ')};
        }
        var linked = item.querySelector('[data-attested-select]');
        if (linked && !isOff(linked) && linked.value) {
            var option = linked.selectedOptions ? linked.selectedOptions[0] : null;

            return {state: 'linked', text: linked.dataset.linkLabel + ': ' + (option ? option.text : '')};
        }
        var server = item.dataset.serverProvided || 'none';
        if (server === 'explained' && !item.querySelector('[data-exception-panel]')) {
            return {state: 'kept', text: item.dataset.serverState};
        }
        var source = item.querySelector('[data-attested-source]:checked');
        if (server === 'linked' && !(source && source.value === 'upload')) {
            return {state: 'kept', text: item.dataset.serverState};
        }
        if (server === 'files') {
            var boxes = item.querySelectorAll('[data-remove-document]');
            var kept = boxes.length === 0 || Array.prototype.some.call(boxes, function (box) { return !box.checked; });
            if (kept && !(linked && !isOff(linked))) {
                return {state: 'kept', text: item.dataset.serverState};
            }
        }

        return {state: 'none', text: ''};
    };

    /** A draft row that no longer applies but holds files: only its files and their Remove checkboxes stay. */
    var markNoLongerRequired = function (item, unused) {
        var notice = item.querySelector('[data-no-longer-required]');
        if (notice) {
            notice.hidden = !unused;
        }
        var controls = item.querySelector('[data-upload-controls]');
        if (controls) {
            controls.hidden = unused;
            controls.disabled = unused;
        }
    };

    /**
     * The review line of an upload row. The page lists only the rows that applied when it was loaded; a row
     * that starts to apply later (another category, more recommended workers) gets a line from the template.
     */
    var reviewRowFor = function (item, applies) {
        var key = item.dataset.checklistRequirement;
        var review = addedReviewRows[key] || form.querySelector('[data-review-row="' + key + '"]');
        if (review || !applies || !reviewList || !reviewTemplate) {
            return review;
        }
        review = reviewTemplate.content.firstElementChild.cloneNode(true);
        review.dataset.reviewRow = key;
        review.querySelector('[data-review-label]').textContent = item.dataset.rowLabel;
        addedReviewRows[key] = review;

        return review;
    };

    var updateSection = function (item, unused) {
        var provided = sectionProvided(item);
        var panel = item.querySelector('[data-exception-panel]');
        var reason = panel ? panel.querySelector('textarea') : null;
        if (panel) {
            panel.hidden = provided.state !== 'none';
            reason.disabled = panel.hidden;
        }
        var applies = !(item.hidden || isOff(item) || unused);
        var review = reviewRowFor(item, applies);
        if (!review) {
            return;
        }
        review.hidden = !applies;
        if (applies && reviewList) {
            // Appended in checklist order, so the lines keep the numbering of the upload rows.
            reviewList.appendChild(review);
        }
        var text = provided.text;
        var missing = false;
        if (provided.state === 'none') {
            if (reason && !reason.disabled && reason.value.trim() !== '') {
                text = 'Explained why it is not available';
            } else {
                missing = item.dataset.required === '1';
                text = missing ? 'Missing' : 'Not provided (optional)';
            }
        }
        var state = review.querySelector('[data-review-state]');
        state.textContent = text;
        state.className = missing ? 'text-danger fw-semibold' : 'text-secondary';
    };

    var updateReviewFields = function () {
        form.querySelectorAll('[data-review-field]').forEach(function (field) {
            var control = field.dataset.reviewSource ? form.querySelector('[name="' + field.dataset.reviewSource + '"]') : null;
            if (!control) {
                return;
            }
            field.hidden = isOff(control);
            var value = control.value;
            if (control.selectedOptions && control.selectedOptions[0]) {
                value = control.value === '' ? '' : control.selectedOptions[0].text;
            }
            field.querySelector('[data-review-value]').textContent = (value || '').trim() || 'Not entered';
        });
    };

    var updateChecklist = function () {
        var selectedId = category.value;
        var anyVisible = false;
        var recommended = recommendedCount();
        form.querySelectorAll('[data-checklist-category]').forEach(function (group) {
            var visible = group.dataset.checklistCategory === selectedId;
            group.hidden = !visible;
            group.disabled = !visible;
            var workers = workerCount(group);
            group.querySelectorAll('[data-checklist-requirement]').forEach(function (item) {
                var applies = visible;
                if (item.dataset.requiredAboveWorkers !== undefined) {
                    applies = applies && workers !== null && workers > parseInt(item.dataset.requiredAboveWorkers, 10);
                }
                if (item.dataset.recommendedSlot !== undefined) {
                    applies = applies && parseInt(item.dataset.recommendedSlot, 10) <= recommended;
                }
                var unused = visible && !applies && item.dataset.removableFiles !== undefined;
                item.hidden = !applies && !unused;
                item.disabled = !applies && !unused;
                markNoLongerRequired(item, unused);
                item.querySelectorAll('[data-required-file]').forEach(function (input) { input.required = applies; });
                updateSection(item, unused);
            });
            anyVisible = anyVisible || visible;
        });
        if (card) {
            card.hidden = !anyVisible;
        }
        if (noChecklist) {
            noChecklist.hidden = anyVisible;
        }
        var option = category.selectedOptions ? category.selectedOptions[0] : null;
        if (demandLetter) {
            var holds = !!option && option.dataset.holdsDemandLetter === '1';
            demandLetter.hidden = holds;
            demandLetter.querySelectorAll('input').forEach(function (input) { input.disabled = holds; });
        }
        updateReviewFields();
    };

    var uploadProblem = function () {
        var files = 0;
        var bytes = 0;
        var problem = '';
        form.querySelectorAll('input[type="file"]').forEach(function (input) {
            if (isOff(input) || !input.files) {
                return;
            }
            Array.prototype.forEach.call(input.files, function (file) {
                files++;
                bytes += file.size;
                if (!problem && !/\.pdf$/i.test(file.name)) {
                    problem = file.name + ' is not a PDF. Upload PDF files only.';
                }
                if (!problem && input.dataset.maxBytes && file.size > parseInt(input.dataset.maxBytes, 10)) {
                    problem = file.name + ' is larger than ' + input.dataset.maxLabel + '.';
                }
            });
        });
        var maxFiles = parseInt(form.dataset.maxFileUploads, 10);
        var maxBytes = parseInt(form.dataset.maxPostBytes, 10);
        if (!problem && maxFiles > 0 && files > maxFiles) {
            problem = 'You selected ' + files + ' files, but at most ' + maxFiles + ' can be sent at once. Save a draft with some of them, then add the rest.';
        }
        if (!problem && maxBytes > 0 && bytes > maxBytes) {
            problem = 'The selected files are too large to send at once. Save a draft with some of them, then add the rest.';
        }

        return problem;
    };

    form.querySelectorAll('[data-attested-choice]').forEach(function (choice) {
        choice.addEventListener('change', function () { updateAttestedChoice(choice); });
        updateAttestedChoice(choice);
    });
    category.addEventListener('change', updateChecklist);
    if (recommendedInput) {
        recommendedInput.addEventListener('change', updateChecklist);
    }
    form.addEventListener('input', function (event) {
        if (event.target.type === 'number') {
            updateChecklist();
        } else {
            updateReviewFields();
        }
    });
    form.addEventListener('change', updateChecklist);
    if (company) {
        company.addEventListener('change', filterAttestedLetters);
    }
    form.addEventListener('submit', function (event) {
        var problem = uploadProblem();
        limitAlert.hidden = problem === '';
        limitAlert.textContent = problem;
        if (problem) {
            event.preventDefault();
            limitAlert.scrollIntoView({block: 'center'});
        }
    });
    filterAttestedLetters();
    updateChecklist();
});
</script>
<script>
document.querySelectorAll('[data-portal-demand-form]').forEach(function (form) {
    var steps = Array.prototype.slice.call(form.querySelectorAll('[data-form-step]'));
    if (steps.length === 0) {
        return;
    }
    var last = steps.length;
    var current = 1;

    var show = function (number, moveFocus) {
        current = Math.min(Math.max(number, 1), last);
        steps.forEach(function (step) {
            step.hidden = parseInt(step.dataset.formStep, 10) !== current;
        });
        form.querySelectorAll('[data-step-target]').forEach(function (button) {
            var active = parseInt(button.dataset.stepTarget, 10) === current;
            button.classList.toggle('btn-primary', active);
            button.classList.toggle('btn-outline-primary', !active);
            if (active) {
                button.setAttribute('aria-current', 'step');
            } else {
                button.removeAttribute('aria-current');
            }
        });
        form.querySelectorAll('[data-step-go="next"]').forEach(function (button) { button.hidden = current === last; });
        form.querySelectorAll('[data-step-go="back"]').forEach(function (button) { button.hidden = current === 1; });
        form.querySelectorAll('[data-final-action]').forEach(function (button) { button.hidden = current !== last; });
        if (moveFocus) {
            var heading = form.querySelector('#portal-step-' + current + '-title');
            if (heading) {
                heading.focus();
            }
        }
    };

    form.querySelectorAll('[data-step-nav], [data-step-controls]').forEach(function (element) { element.hidden = false; });
    form.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-step-target], [data-step-go]') : null;
        if (!button) {
            return;
        }
        event.preventDefault();
        if (button.dataset.stepTarget) {
            show(parseInt(button.dataset.stepTarget, 10), true);
        } else {
            show(current + (button.dataset.stepGo === 'next' ? 1 : -1), true);
        }
    });
    // A required field left empty in another step: open the step of the first one so the browser can point to it.
    var reportingInvalid = false;
    form.addEventListener('invalid', function (event) {
        if (reportingInvalid) {
            return;
        }
        reportingInvalid = true;
        setTimeout(function () { reportingInvalid = false; }, 0);
        var step = event.target.closest ? event.target.closest('[data-form-step]') : null;
        if (step && step.hidden) {
            show(parseInt(step.dataset.formStep, 10), false);
        }
    }, true);
    show(parseInt(form.dataset.initialStep, 10) || 1, false);
});
</script>
@endpush
