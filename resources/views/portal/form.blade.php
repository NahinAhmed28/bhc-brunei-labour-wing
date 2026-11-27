@extends('layouts.app')

@section('title', $token->exists ? 'Update demand information' : 'New token')

@section('content')
    <div class="mb-4">
        <a class="small text-decoration-none" href="{{ $token->exists ? route('portal.tokens.show', $token) : route('portal.tokens.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to {{ $token->exists ? 'token' : 'my tokens' }}</a>
        <h1 class="page-title mt-3">{{ $token->exists ? 'Update demand information' : 'New token' }}</h1>
        <p class="page-lead mb-0">{{ $token->exists ? $token->token_number : 'Choose the service category and enter your demand information. Your token number will be generated when you submit.' }}</p>
    </div>

    @php
        $selectedCategory = $categories->firstWhere('id', (int) old('token_category_id', $token->token_category_id));
        $selectedCode = strtoupper($selectedCategory?->code ?? '');
    @endphp

    <form method="post" action="{{ $token->exists ? route('portal.tokens.update', $token) : route('portal.tokens.store') }}" enctype="multipart/form-data" data-portal-demand-form>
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
                            <p class="form-control-plaintext mb-0">{{ $token->exists ? $token->company?->name : $companies->first()?->name }}</p>
                        @else
                            <label class="form-label" for="portal-company">Company *</label>
                            <select class="form-select @error('company_id') is-invalid @enderror" id="portal-company" name="company_id" required>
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
                        <select class="form-select @error('token_category_id') is-invalid @enderror" id="portal-category" name="token_category_id" required data-portal-category>
                            <option value="">Select a service category</option>
                            @foreach($categories as $category)
                                <option value="{{ $category->id }}" data-category-code="{{ strtoupper($category->code) }}" @selected(old('token_category_id', $token->token_category_id) == $category->id)>{{ $category->name }} ({{ $category->code }})</option>
                            @endforeach
                        </select>
                        @error('token_category_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @foreach([
                        ['DLS', 'demanded_workers', 'Demanded workers'],
                        ['VA', 'required_visa_attestation', 'Required visa attestations'],
                        ['CPA', 'required_worker_changes', 'Workers requiring change'],
                    ] as [$code, $field, $label])
                        <div class="col-md-6" data-portal-fields="{{ $code }}" @if($selectedCode !== $code) hidden @endif>
                            <label class="form-label" for="portal-{{ $field }}">{{ $label }} *</label>
                            <input class="form-control @error($field) is-invalid @enderror" id="portal-{{ $field }}" type="number" name="{{ $field }}" min="1" max="10000" step="1" value="{{ old($field, $token->$field) }}" @required($selectedCode === $code) @disabled($selectedCode !== $code)>
                            @error($field)<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    @endforeach
                    <div class="col-md-6" data-portal-fields="DLS" @if($selectedCode !== 'DLS') hidden @endif>
                        <div class="form-check mb-2">
                            <input type="hidden" name="pre_selected" value="0" @disabled($selectedCode !== 'DLS')>
                            <input class="form-check-input" id="portal-pre-selected" type="checkbox" name="pre_selected" value="1" @checked(old('pre_selected', $token->pre_selected)) @disabled($selectedCode !== 'DLS')>
                            <label class="form-check-label" for="portal-pre-selected">Workers are pre-selected</label>
                        </div>
                    </div>
                    @unless($token->exists)
                        <div class="col-12">
                            <label class="form-label" for="portal-demand-letter">Demand letter PDF (optional)</label>
                            <input class="form-control @error('demand_letter') is-invalid @enderror" id="portal-demand-letter" type="file" name="demand_letter" accept=".pdf,application/pdf">
                            @error('demand_letter')<div class="invalid-feedback">{{ $message }}</div>@enderror
                            <div class="form-text">PDF only, up to 10 MB. After you submit, you can add or replace documents only if the High Commission sends the token back to you.</div>
                        </div>
                    @endunless
                    <div class="col-12">
                        <label class="form-label" for="portal-notes">Note / Description (optional)</label>
                        <textarea class="form-control @error('portal_notes') is-invalid @enderror" id="portal-notes" name="portal_notes" rows="4" maxlength="5000">{{ old('portal_notes', $token->portal_notes) }}</textarea>
                        @error('portal_notes')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">{{ $token->exists ? 'Tell the High Commission what you changed.' : 'Add anything that will help the High Commission review this application.' }}</div>
                    </div>
                </div>
            </div>
        </div>
        <div class="d-flex flex-wrap gap-3 align-items-center">
            <button class="btn btn-primary" type="submit">{{ $token->exists ? 'Save demand information' : 'Submit token' }}</button>
            <a class="btn btn-light" href="{{ $token->exists ? route('portal.tokens.show', $token) : route('portal.tokens.index') }}">Cancel</a>
            <span class="small text-secondary">{{ $token->exists ? 'After addressing feedback, resubmit from the token page.' : 'After you submit, the token is locked while the High Commission reviews it.' }}</span>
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
@endpush
