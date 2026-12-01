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
    @endphp

    <form method="post" action="{{ $token->exists ? route('portal.tokens.update', $token) : route('portal.tokens.store') }}" enctype="multipart/form-data" data-portal-demand-form data-max-file-uploads="{{ $uploadLimits['files'] }}" data-max-post-bytes="{{ $uploadLimits['bytes'] }}">
        @csrf
        @if($token->exists) @method('put') @endif
        <div class="card mb-4">
            <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Submission details</h2></div>
            <div class="card-body p-4">
                <div class="row g-4">
                    <div class="col-md-6">
                        @if($token->exists || auth()->user()->isAgency())
                            <div class="form-label">Agency</div>
                            <p class="form-control-plaintext mb-0">{{ $token->exists ? $token->agency?->name : $agencies->first()?->name }}</p>
                        @else
                            <label class="form-label" for="portal-agency">Agency *</label>
                            <select class="form-select @error('agency_id') is-invalid @enderror" id="portal-agency" name="agency_id" required>
                                <option value="">Select an agency</option>
                                @foreach($agencies as $agency)
                                    <option value="{{ $agency->id }}" @selected(old('agency_id') == $agency->id)>{{ $agency->name }}</option>
                                @endforeach
                            </select>
                            @error('agency_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        @endif
                    </div>
                    <div class="col-md-6">
                        @if($token->exists || auth()->user()->isCompany())
                            <div class="form-label">Company</div>
                            <p class="form-control-plaintext mb-0" data-fixed-company-id="{{ $token->exists ? $token->company_id : $companies->first()?->id }}">{{ $token->exists ? $token->company?->name : $companies->first()?->name }}</p>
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
                                <option value="{{ $category->id }}" data-category-code="{{ strtoupper($category->code) }}" @selected(old('token_category_id', $token->token_category_id) == $category->id)>{{ $category->name }} ({{ $category->code }})</option>
                            @endforeach
                        </select>
                        @error('token_category_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">{{ $isCorrection ? 'The service category cannot change after submission.' : 'The documents you need to upload depend on the category.' }}</div>
                    </div>
                    @foreach($quantityFields as [$code, $field, $label, $hint])
                        <div class="col-md-6" data-portal-fields="{{ $code }}" @if($selectedCode !== $code) hidden @endif>
                            <label class="form-label" for="portal-{{ $field }}">{{ $label }} *</label>
                            <input class="form-control @error($field) is-invalid @enderror" id="portal-{{ $field }}" type="number" name="{{ $field }}" min="1" max="10000" step="1" value="{{ old($field, $token->$field) }}" @required($selectedCode === $code) @disabled($selectedCode !== $code)>
                            @error($field)<div class="invalid-feedback">{{ $message }}</div>@enderror
                            @if($hint)<div class="form-text">{{ $hint }}</div>@endif
                        </div>
                    @endforeach
                    <div class="col-md-6" data-portal-fields="DLS" @if($selectedCode !== 'DLS') hidden @endif>
                        <div class="form-check mb-2">
                            <input type="hidden" name="pre_selected" value="0" @disabled($selectedCode !== 'DLS')>
                            <input class="form-check-input" id="portal-pre-selected" type="checkbox" name="pre_selected" value="1" @checked(old('pre_selected', $token->pre_selected)) @disabled($selectedCode !== 'DLS')>
                            <label class="form-check-label" for="portal-pre-selected">Workers are pre-selected</label>
                        </div>
                    </div>
                    @if(! $token->exists || ($isDraft && ! $hasDemandLetter))
                        <div class="col-12">
                            <label class="form-label" for="portal-demand-letter">Demand letter PDF (optional)</label>
                            <input class="form-control @error('demand_letter') is-invalid @enderror" id="portal-demand-letter" type="file" name="demand_letter" accept=".pdf,application/pdf" data-max-bytes="{{ 10 * 1024 * 1024 }}" data-max-label="10 MB">
                            @error('demand_letter')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">PDF only, up to 10 MB. After you submit, you can add or replace documents only if the High Commission sends the token back to you.</div>
                        </div>
                    @endif
                    <div class="col-12">
                        <label class="form-label" for="portal-notes">Note / Description (optional)</label>
                        <textarea class="form-control @error('portal_notes') is-invalid @enderror" id="portal-notes" name="portal_notes" rows="4" maxlength="5000">{{ old('portal_notes', $token->portal_notes) }}</textarea>
                        @error('portal_notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">{{ $isCorrection ? 'Tell the High Commission what you changed.' : 'Add anything that will help the High Commission review this application.' }}</div>
                    </div>
                </div>
            </div>
        </div>

        @if($categories->contains(fn ($category) => $category->documentRequirements->isNotEmpty()))
            <div class="card mb-4" data-checklist-card @if($selectedCategory === null || $selectedCategory->documentRequirements->isEmpty()) hidden @endif>
                <div class="card-header bg-white p-4">
                    <h2 class="section-title mb-0">Required documents</h2>
                    <p class="small text-secondary mb-0 mt-1">
                        @if($isCorrection)
                            Replace the documents marked missing or invalid. Each new upload replaces the file the High Commission rejected.
                        @else
                            Upload each document in its own field. PDF files only. You can save a draft and add the rest later.
                        @endif
                    </p>
                </div>
                <div class="card-body p-4">
                    @foreach($categories as $category)
                        @continue($category->documentRequirements->isEmpty())
                        <fieldset class="checklist-category" data-checklist-category="{{ $category->id }}" data-worker-field="{{ $category->workerQuantityField() }}" @if($selectedCategory?->id !== $category->id) hidden disabled @endif>
                            <legend class="visually-hidden">{{ $category->name }} documents</legend>
                            @foreach($category->documentRequirements as $requirement)
                                @include('portal.partials.checklist-field', [
                                    'requirement' => $requirement,
                                    'number' => $loop->iteration,
                                    'row' => $token->token_category_id === $category->id ? $checklistRows->get($requirement->id) : null,
                                    'isCorrection' => $isCorrection,
                                ])
                            @endforeach
                        </fieldset>
                    @endforeach
                </div>
            </div>
        @endif

        <div class="alert alert-danger" role="alert" data-upload-limit-alert hidden></div>

        <div class="d-flex flex-wrap gap-3 align-items-center">
            @if($isCorrection)
                <button class="btn btn-primary" type="submit" name="action" value="resubmit"><i class="bi bi-send me-2" aria-hidden="true"></i>Save and resubmit</button>
                <button class="btn btn-outline-primary" type="submit" name="action" value="save" formnovalidate>Save changes</button>
            @else
                <button class="btn btn-primary" type="submit" name="action" value="submit"><i class="bi bi-send me-2" aria-hidden="true"></i>Submit application</button>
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
        var code = category.selectedOptions[0]?.dataset.categoryCode || '';
        form.querySelectorAll('[data-portal-fields]').forEach(function (group) {
            var visible = group.dataset.portalFields === code;
            group.hidden = !visible;
            group.querySelectorAll('input').forEach(function (input) {
                input.disabled = !visible;
                if (input.type === 'number') {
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
    var company = form.querySelector('[data-portal-company]');
    var fixedCompany = form.querySelector('[data-fixed-company-id]');
    var limitAlert = form.querySelector('[data-upload-limit-alert]');

    var workerCount = function (group) {
        var input = group.dataset.workerField ? form.querySelector('[name="' + group.dataset.workerField + '"]') : null;
        var value = input && !input.disabled ? parseInt(input.value, 10) : NaN;

        return isNaN(value) ? null : value;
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

    var updateChecklist = function () {
        var selectedId = category.value;
        var anyVisible = false;
        form.querySelectorAll('[data-checklist-category]').forEach(function (group) {
            var visible = group.dataset.checklistCategory === selectedId;
            group.hidden = !visible;
            group.disabled = !visible;
            if (!visible) {
                return;
            }
            anyVisible = true;
            var workers = workerCount(group);
            group.querySelectorAll('[data-required-above-workers]').forEach(function (item) {
                var applies = workers !== null && workers > parseInt(item.dataset.requiredAboveWorkers, 10);
                item.hidden = !applies;
                item.disabled = !applies;
            });
        });
        if (card) {
            card.hidden = !anyVisible;
        }
    };

    var uploadProblem = function () {
        var files = 0;
        var bytes = 0;
        var problem = '';
        form.querySelectorAll('input[type="file"]').forEach(function (input) {
            if (input.disabled || !input.files) {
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
    form.addEventListener('input', function (event) {
        if (event.target.type === 'number') {
            updateChecklist();
        }
    });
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
@endpush
