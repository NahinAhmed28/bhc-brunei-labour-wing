@extends('layouts.app')

@section('title', $tokenCategory->exists ? 'Edit Token Category' : 'Create Token Category')

@section('content')
    <div class="mb-4">
        <a class="small text-decoration-none" href="{{ route('token-categories.index') }}"><i class="bi bi-arrow-left me-1"></i>Back to categories</a>
        <div class="page-eyebrow mt-3">Master data</div>
        <h1 class="page-title">{{ $tokenCategory->exists ? 'Edit Token Category' : 'Create Token Category' }}</h1>
        <p class="page-lead">Use code DLS for Demand Letter Submission and VA for Visa Attestation.</p>
    </div>

    <form method="post" action="{{ $tokenCategory->exists ? route('token-categories.update', $tokenCategory) : route('token-categories.store') }}">
        @csrf
        @if($tokenCategory->exists) @method('put') @endif
        <div class="card">
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-8">
                        <label class="form-label" for="category-name">Name *</label>
                        <input class="form-control" id="category-name" name="name" value="{{ old('name', $tokenCategory->name) }}" required>
                        @error('name') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="category-code">Code *</label>
                        <input class="form-control text-uppercase" id="category-code" name="code" value="{{ old('code', $tokenCategory->code) }}" required>
                        @error('code') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-12">
                        <label class="form-label" for="category-description">Description</label>
                        <textarea class="form-control" id="category-description" name="description" rows="3">{{ old('description', $tokenCategory->description) }}</textarea>
                        @error('description') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="category-fee">Default fee</label>
                        <input class="form-control" id="category-fee" type="number" min="0" step="0.01" name="default_fee" value="{{ old('default_fee', $tokenCategory->default_fee) }}">
                        @error('default_fee') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="category-order">Display order</label>
                        <input class="form-control" id="category-order" type="number" min="0" name="display_order" value="{{ old('display_order', $tokenCategory->display_order ?? 0) }}">
                        @error('display_order') <div class="text-danger small mt-1">{{ $message }}</div> @enderror
                    </div>
                    <div class="col-12">
                        <div class="form-check form-switch">
                            <input type="hidden" name="is_active" value="0">
                            <input class="form-check-input" id="category-active" type="checkbox" name="is_active" value="1" @checked(old('is_active', $tokenCategory->exists ? $tokenCategory->is_active : true))>
                            <label class="form-check-label" for="category-active">Active and available for token creation</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white p-3 text-end">
                <a class="btn btn-light" href="{{ route('token-categories.index') }}">Cancel</a>
                <button class="btn btn-primary ms-2">Save category</button>
            </div>
        </div>
    </form>

    @if($tokenCategory->exists)
        <section class="card mt-4" id="required-documents" aria-labelledby="required-documents-title">
            <div class="card-header bg-white p-4 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <h2 class="section-title mb-0" id="required-documents-title">Required documents</h2>
                    <small class="text-secondary">The agency uploads each of these, as a PDF, when it applies in this category.</small>
                </div>
                <a class="btn btn-outline-primary" href="{{ route('token-categories.document-requirements.create', $tokenCategory) }}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add document</a>
            </div>
            <div class="table-responsive">
                <table class="table mb-0">
                    <thead><tr><th class="ps-4" scope="col">Document</th><th scope="col">Rules</th><th scope="col">Status</th><th class="text-end pe-4" scope="col">Actions</th></tr></thead>
                    <tbody>
                        @php($tokenCategory->documentRequirements->loadCount('checkpoints'))
                        @forelse($tokenCategory->documentRequirements as $requirement)
                            <tr>
                                <td class="ps-4">
                                    <strong>{{ $requirement->name }}</strong>
                                    @if($requirement->checklist_reference)<span class="badge text-bg-light ms-1">Ref. {{ $requirement->checklist_reference }}</span>@endif
                                    <div class="small text-secondary">{{ $requirement->description ?: 'No description' }}</div>
                                </td>
                                <td class="small">
                                    {{ $requirement->is_required ? 'Required' : 'Optional' }} &middot; up to {{ $requirement->max_file_size_mb }} MB{{ $requirement->allows_multiple_files ? ' per file, several files' : '' }}
                                    @if($requirement->required_above_workers !== null)<div>Only above {{ $requirement->required_above_workers }} workers</div>@endif
                                    @if($requirement->accepts_attested_demand_letter)<div>Attested demand letter from the portal, or a copy</div>@endif
                                    @if($requirement->requires_original_verification)<div>Originals checked at the High Commission</div>@endif
                                    @if($requirement->is_sensitive)<div>Restricted file</div>@endif
                                    @if($requirement->per_recommended_worker)<div>One copy per recommended worker</div>@endif
                                    @if($requirement->allows_exception)<div>Agency may explain instead of uploading</div>@endif
                                    @if($requirement->reusable_for_company)<div>Verified company document can be reused</div>@endif
                                    @if($requirement->provides_demand_letter)<div>Holds the demand letter</div>@endif
                                    @if($requirement->checkpoints_count > 0)<div>{{ $requirement->checkpoints_count }} {{ \Illuminate\Support\Str::plural('checkpoint', $requirement->checkpoints_count) }} checked separately</div>@endif
                                </td>
                                <td><span class="status {{ $requirement->is_active ? 'status-success' : 'status-danger' }}">{{ $requirement->is_active ? 'Active' : 'Inactive' }}</span></td>
                                <td class="text-end pe-4 text-nowrap">
                                    <a class="btn btn-sm btn-light" href="{{ route('token-categories.document-requirements.edit', [$tokenCategory, $requirement]) }}"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit</a>
                                    @if($requirement->is_active && auth()->user()->isSuperAdmin())
                                        <form class="d-inline" method="post" action="{{ route('token-categories.document-requirements.destroy', [$tokenCategory, $requirement]) }}" data-confirm="Remove {{ $requirement->name }} from this category's checklist? If tokens already use it, it is deactivated instead.">
                                            @csrf
                                            @method('delete')
                                            <button class="btn btn-sm btn-link text-danger" type="submit"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>Remove</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="text-center text-secondary py-4">This category has no required documents. Applications in it need no uploads.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endif
@endsection
