@extends('layouts.app')

@section('title', $worker->exists ? 'Edit worker' : 'Add worker')

@section('content')
    @php
        $statusOptions = \App\Models\Worker::STATUS_OPTIONS;
        $field = fn (string $name, string $label, array $extra = []) => ['name' => $name, 'label' => $label] + $extra;
    @endphp
    <div class="mb-4">
        <a class="small text-decoration-none" href="{{ $worker->exists ? route('workers.show', $worker) : route('workers.index') }}">
            <i class="bi bi-arrow-left me-1"></i>Back
        </a>
        <div class="page-eyebrow mt-3">BHC application</div>
        <h1 class="page-title">{{ $worker->exists ? 'Update worker' : 'Add worker against token' }}</h1>
        <p class="page-lead">Sections follow the Applicant Entry record. Company and agency are inherited from the selected token. Worker limits are enforced when saving.</p>
    </div>

    <form method="post" action="{{ $worker->exists ? route('workers.update', $worker) : route('workers.store') }}">
        @csrf
        @if($worker->exists)
            @method('put')
        @endif

        <section class="card mb-4" id="applicant-info" aria-labelledby="applicant-info-title">
            <div class="card-header bg-white p-4">
                <h2 class="section-title mb-0" id="applicant-info-title">Applicant Info</h2>
            </div>
            <div class="card-body p-4">
                <div class="row g-3">
                    @php($selectedToken = $tokens->firstWhere('id', old('token_id', $worker->token_id)))
                    <div class="col-lg-6">
                        <label class="form-label" for="token-lookup">Token Number / BHC No. *</label>
                        <input
                            class="form-control"
                            id="token-lookup"
                            type="search"
                            list="token-lookup-options"
                            value="{{ $selectedToken?->token_number }}"
                            placeholder="Type a BHC or token number"
                            autocomplete="off"
                            required
                            data-token-lookup
                            @readonly($worker->exists && ! auth()->user()->isSuperAdmin())
                        >
                        <datalist id="token-lookup-options">
                            @foreach($tokens as $tokenOption)
                                <option
                                    value="{{ $tokenOption->token_number }}"
                                    data-token-id="{{ $tokenOption->id }}"
                                    data-bhc-number="{{ $tokenOption->bhc_number }}"
                                    data-token-url="{{ route('tokens.show', $tokenOption) }}"
                                >BHC {{ $tokenOption->bhc_number ?: 'pending' }} &middot; {{ $tokenOption->company->name }} / {{ $tokenOption->agency->name }} &middot; {{ $tokenOption->workers_count }}/{{ $tokenOption->approved_workers ?: ($tokenOption->demanded_workers ?? $tokenOption->required_visa_attestation ?? $tokenOption->required_worker_changes ?? 'unlimited') }}</option>
                            @endforeach
                        </datalist>
                        <input type="hidden" name="token_id" value="{{ old('token_id', $worker->token_id) }}" data-token-lookup-value>
                        <div class="form-text">Search by either reference, then select the matching token.</div>
                        @error('token_id') <div class="text-danger small mt-1" id="token-lookup-error">{{ $message }}</div> @enderror
                    </div>

                    <div class="col-lg-3">
                        <label class="form-label" for="linked-bhc-number">BHC No. from Token</label>
                        <input
                            class="form-control"
                            id="linked-bhc-number"
                            value="{{ $selectedToken?->bhc_number ?: 'Pending' }}"
                            readonly
                            data-token-bhc-number
                        >
                        <div class="form-text">Managed in the linked token record.</div>
                    </div>

                    <div class="col-lg-3 d-flex align-items-end">
                        <a
                            class="btn btn-outline-primary w-100{{ $selectedToken ? '' : ' disabled' }}"
                            href="{{ $selectedToken ? route('tokens.show', $selectedToken) : '#' }}"
                            target="_blank"
                            rel="noopener noreferrer"
                            data-linked-token-url
                            @if(! $selectedToken) aria-disabled="true" @endif
                        >
                            <i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i><span data-linked-token-number>{{ $selectedToken ? 'Token '.$selectedToken->token_number : 'No token selected' }}</span>
                        </a>
                    </div>

                    @if(($bhcTokens ?? collect())->count() > 1)
                        <div class="col-12 small" data-bhc-all-tokens>
                            <span class="text-secondary">All tokens with this BHC No. (linked one first):</span>
                            <x-token-link :token="$worker->token" :tokens="$bhcTokens" />
                        </div>
                    @endif

                    @include('workers.partials.field', $field('full_name', 'Applicant Name', ['col' => 'col-md-6', 'required' => true]))
                    @include('workers.partials.field', $field('passport_number', 'Passport No.', ['col' => 'col-md-6', 'required' => true]))
                    <div class="col-md-4">
                        <label class="form-label" for="worker-agency">Agency Name</label>
                        <input class="form-control" id="worker-agency" value="{{ $selectedToken?->agency?->name ?? $worker->source_agency_name ?: '—' }}" readonly>
                        <div class="form-text">From the linked token{{ $selectedToken ? '' : ' (Applicant Entry value until a token is linked)' }}.</div>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label" for="worker-company">Company Name</label>
                        <input class="form-control" id="worker-company" value="{{ $selectedToken?->company?->name ?? $worker->source_company_name ?: '—' }}" readonly>
                    </div>
                    @include('workers.partials.field', $field('flight_date', 'Flight Date', ['type' => 'date']))
                </div>
            </div>
        </section>

        <section class="card mb-4" id="update-details" aria-labelledby="update-details-title">
            <div class="card-header bg-white p-4"><h2 class="section-title mb-0" id="update-details-title">Update Details</h2></div>
            <div class="card-body p-4">
                <div class="row g-3">
                    @include('workers.partials.field', $field('phone', 'Phone Number', ['type' => 'tel']))
                    @include('workers.partials.field', $field('registration_number', 'Registration No.'))
                    @include('workers.partials.field', $field('registration_date', 'Registration Date', ['type' => 'date']))
                    @include('workers.partials.field', $field('email', 'Email', ['type' => 'email']))
                </div>
            </div>
        </section>

        <section class="card" id="tracking-status" aria-labelledby="tracking-status-title">
            <div class="card-header bg-white p-4"><h2 class="section-title mb-0" id="tracking-status-title">Update Tracking Status</h2></div>
            <div class="card-body p-4">
                <div class="row g-3">
                    @include('workers.partials.field', $field('ic_status', 'IC Card Received', ['type' => 'select', 'options' => $statusOptions['ic_status'], 'required' => true]))
                    @include('workers.partials.field', $field('ic_received_date', 'IC Received Date', ['type' => 'date', 'help' => 'Left blank, today is used when set to Received.']))
                    <div class="w-100 d-none d-md-block m-0"></div>
                    @include('workers.partials.field', $field('insurance_status', 'Insurance Received', ['type' => 'select', 'options' => $statusOptions['insurance_status'], 'required' => true]))
                    @include('workers.partials.field', $field('insurance_date', 'Insurance Received Date', ['type' => 'date', 'help' => 'Left blank, today is used when set to Received.']))
                    <div class="w-100 d-none d-md-block m-0"></div>
                    @include('workers.partials.field', $field('tracking_status', 'Tracking Status', ['type' => 'select', 'options' => $statusOptions['tracking_status'], 'required' => true]))
                    @include('workers.partials.field', $field('visa_status', 'Visa Status', ['type' => 'select', 'options' => $statusOptions['visa_status'], 'required' => true]))
                    @include('workers.partials.field', $field('flight_status', 'Flight Status', ['type' => 'select', 'options' => $statusOptions['flight_status'], 'required' => true]))
                    @include('workers.partials.field', $field('medical_status', 'Medical Status', ['type' => 'select', 'options' => $statusOptions['medical_status'], 'required' => true]))
                    @include('workers.partials.field', $field('boesl_status', 'BOESL Status', ['type' => 'select', 'options' => $statusOptions['boesl_status'], 'required' => true]))
                    @include('workers.partials.field', $field('remarks', 'Remarks', ['type' => 'textarea', 'col' => 'col-12']))
                    @if(auth()->user()->isSuperAdmin())
                        <div class="col-12">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="override_limit" value="1" id="override" @checked(old('override_limit'))>
                                <label class="form-check-label" for="override">Authorize worker-limit override</label>
                            </div>
                            <label class="visually-hidden" for="override-reason">Override reason</label>
                            <input class="form-control mt-2{{ $errors->has('override_reason') ? ' is-invalid' : '' }}" id="override-reason" name="override_reason" value="{{ old('override_reason') }}" placeholder="Override reason">
                            @error('override_reason')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    @endif
                </div>
            </div>
            <div class="card-footer bg-white text-end p-3">
                <a class="btn btn-light" href="{{ $worker->exists ? route('workers.show', $worker) : route('workers.index') }}">Cancel</a>
                <button class="btn btn-primary ms-2">{{ $worker->exists ? 'Update Info' : 'Save worker' }}</button>
            </div>
        </section>

    </form>
@endsection
