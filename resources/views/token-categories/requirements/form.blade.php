@extends('layouts.app')

@section('title', $requirement->exists ? 'Edit required document' : 'Add required document')

@section('content')
    @php($hasWorkerQuantity = $tokenCategory->workerQuantityField() !== null)
    <div class="mb-4">
        <a class="small text-decoration-none" href="{{ route('token-categories.edit', $tokenCategory) }}#required-documents"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to {{ $tokenCategory->name }}</a>
        <div class="page-eyebrow mt-3">{{ $tokenCategory->name }} ({{ $tokenCategory->code }})</div>
        <h1 class="page-title">{{ $requirement->exists ? 'Edit required document' : 'Add required document' }}</h1>
        <p class="page-lead mb-0">Each required document gets its own upload field on the agency and company application form. Uploads are PDF only.</p>
    </div>

    <form method="post" action="{{ $requirement->exists ? route('token-categories.document-requirements.update', [$tokenCategory, $requirement]) : route('token-categories.document-requirements.store', $tokenCategory) }}">
        @csrf
        @if($requirement->exists) @method('put') @endif
        <div class="card">
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label" for="requirement-name">Upload section name *</label>
                        <input class="form-control @error('name') is-invalid @enderror" id="requirement-name" name="name" value="{{ old('name', $requirement->name) }}" maxlength="255" required>
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="requirement-reference">Checklist reference</label>
                        <input class="form-control @error('checklist_reference') is-invalid @enderror" id="requirement-reference" name="checklist_reference" value="{{ old('checklist_reference', $requirement->checklist_reference) }}" maxlength="50" placeholder="For example 3, 8">
                        @error('checklist_reference')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="requirement-description">Documents to upload</label>
                        <textarea class="form-control @error('description') is-invalid @enderror" id="requirement-description" name="description" rows="2" maxlength="2000">{{ old('description', $requirement->description) }}</textarea>
                        @error('description')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="requirement-instructions">Instructions shown with the upload field</label>
                        <textarea class="form-control @error('instructions') is-invalid @enderror" id="requirement-instructions" name="instructions" rows="4" maxlength="2000">{{ old('instructions', $requirement->instructions) }}</textarea>
                        @error('instructions')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">Optional, for example the bank details for a payment receipt. Line breaks are kept.</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="requirement-size">Maximum file size (MB) *</label>
                        <input class="form-control @error('max_file_size_mb') is-invalid @enderror" id="requirement-size" type="number" min="1" max="{{ \App\Models\DocumentRequirement::MAX_FILE_SIZE_LIMIT_MB }}" name="max_file_size_mb" value="{{ old('max_file_size_mb', $requirement->max_file_size_mb) }}" required>
                        @error('max_file_size_mb')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="requirement-workers">Only needed above this many workers</label>
                        <input class="form-control @error('required_above_workers') is-invalid @enderror" id="requirement-workers" type="number" min="0" max="10000" name="required_above_workers" value="{{ old('required_above_workers', $requirement->required_above_workers) }}" @disabled(! $hasWorkerQuantity)>
                        @error('required_above_workers')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">{{ $hasWorkerQuantity ? 'Leave blank when every application needs it. The field is hidden until the number of workers is above this.' : 'This category has no number of workers.' }}</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="requirement-order">Display order</label>
                        <input class="form-control @error('display_order') is-invalid @enderror" id="requirement-order" type="number" min="0" name="display_order" value="{{ old('display_order', $requirement->display_order ?? 0) }}">
                        @error('display_order')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    @foreach([
                        ['is_required', 'Required before the application can be submitted'],
                        ['allows_multiple_files', 'Accept several files (for example one per worker)'],
                        ['accepts_attested_demand_letter', 'Can be met by choosing a demand letter attested in the portal'],
                        ['requires_original_verification', 'Originals are checked at the High Commission'],
                        ['is_sensitive', 'Restricted file: only administrators and the owning agency or company can open it'],
                        ['is_active', 'Active on this category\'s checklist'],
                    ] as [$flag, $label])
                        <div class="col-md-6">
                            <div class="form-check form-switch">
                                <input type="hidden" name="{{ $flag }}" value="0">
                                <input class="form-check-input" id="requirement-{{ $flag }}" type="checkbox" name="{{ $flag }}" value="1" @checked(old($flag, $requirement->$flag))>
                                <label class="form-check-label" for="requirement-{{ $flag }}">{{ $label }}</label>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="card-footer bg-white p-3 text-end">
                <a class="btn btn-light" href="{{ route('token-categories.edit', $tokenCategory) }}#required-documents">Cancel</a>
                <button class="btn btn-primary ms-2" type="submit">Save document</button>
            </div>
        </div>
    </form>
@endsection
