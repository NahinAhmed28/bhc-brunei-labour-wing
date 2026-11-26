@extends('layouts.app')

@section('title', 'BHC Workers List')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <div class="page-eyebrow">Applications</div>
            <h1 class="page-title">BHC Workers List</h1>
            <p class="page-lead mb-0">Worker registration, travel and document status in one linked register.</p>
        </div>
        @if(auth()->user()->hasAnyRole('super-admin', 'administrator', 'data-entry'))
            <a class="btn btn-primary" href="{{ route('workers.create') }}"><i class="bi bi-person-plus me-2" aria-hidden="true"></i>Add worker</a>
        @endif
    </div>

    <div class="card">
        <div class="card-body border-bottom">
            @if($tokenFilter)
                <div class="worker-token-scope" role="status">
                    <i class="bi bi-funnel-fill" aria-hidden="true"></i>
                    <div>
                        Showing only the workers under token
                        <strong>{{ $tokenFilter->token_number }}</strong>
                        @if($tokenFilter->company)
                            &middot; {{ $tokenFilter->company->name }}
                        @endif
                        <span class="text-secondary">({{ number_format($tokenFilter->workers_count) }} linked)</span>
                    </div>
                    <a class="btn btn-sm btn-light ms-auto" href="{{ route('workers.index') }}"><i class="bi bi-x-lg me-1" aria-hidden="true"></i>Show all workers</a>
                </div>
            @endif
            <form class="filter-grid" id="worker-filter-form" method="get" action="{{ route('workers.index') }}">
                @if($tokenFilter)
                    <input type="hidden" name="token" value="{{ $tokenFilter->id }}" data-filter-keep>
                @endif
                <div class="filter-search">
                    <label class="form-label" for="worker-search">Search</label>
                    <input class="form-control" id="worker-search" name="q" type="search" value="{{ request('q') }}" placeholder="Name, passport, phone, registration, token or BHC no." autocomplete="off">
                </div>
                <div>
                    <label class="form-label" for="bhc-no-filter">BHC No.</label>
                    <input class="form-control" id="bhc-no-filter" name="bhc_no" type="search" value="{{ request('bhc_no') }}" placeholder="Type BHC number" maxlength="100" autocomplete="off">
                </div>
                <div>
                    <label class="form-label" for="linked-filter">Token link</label>
                    <select class="form-select" id="linked-filter" name="linked">
                        <option value="">All</option>
                        <option value="yes" @selected(request('linked') === 'yes')>Linked</option>
                        <option value="no" @selected(request('linked') === 'no')>Not linked</option>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="flight-on-filter">Flight Date</label>
                    <input class="form-control" id="flight-on-filter" name="flight_on" type="date" value="{{ request('flight_on') }}" title="Flights on this date">
                </div>
                <div>
                    <label class="form-label" for="flight-from-filter">Flight Date From</label>
                    <input class="form-control" id="flight-from-filter" name="flight_from" type="date" value="{{ request('flight_from') }}" title="Flights on or after this date">
                </div>
                <div>
                    <label class="form-label" for="flight-to-filter">Flight Date To</label>
                    <input class="form-control" id="flight-to-filter" name="flight_to" type="date" value="{{ request('flight_to') }}" title="Flights on or before this date">
                </div>
                <div>
                    <label class="form-label" for="flight-status-filter">Flight Status</label>
                    <select class="form-select" id="flight-status-filter" name="flight_status">
                        <option value="">All</option>
                        @foreach(\App\Models\Worker::STATUS_OPTIONS['flight_status'] as $status)
                            <option value="{{ $status }}" @selected(request('flight_status') === $status)>{{ \App\Models\Worker::optionLabel($status) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" for="registered-filter">Registered</label>
                    <select class="form-select" id="registered-filter" name="registered">
                        <option value="">All</option>
                        <option value="yes" @selected(request('registered') === 'yes')>Yes</option>
                        <option value="pending" @selected(request('registered') === 'pending')>Pending</option>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="ic-filter">IC Card Received</label>
                    <select class="form-select" id="ic-filter" name="ic">
                        <option value="">All</option>
                        <option value="yes" @selected(request('ic') === 'yes')>Yes</option>
                        <option value="pending" @selected(request('ic') === 'pending')>Pending</option>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="insurance-filter">Insurance Received</label>
                    <select class="form-select" id="insurance-filter" name="insurance">
                        <option value="">All</option>
                        <option value="yes" @selected(request('insurance') === 'yes')>Yes</option>
                        <option value="pending" @selected(request('insurance') === 'pending')>Pending</option>
                    </select>
                </div>
                <div class="filter-actions">
                    {{-- Filters apply automatically (worker-filters.js); this button only keeps Enter working. --}}
                    <button class="visually-hidden" type="submit" tabindex="-1">Apply filters</button>
                    <a class="btn btn-light" id="worker-filter-clear" href="{{ route('workers.index', $tokenFilter ? ['token' => $tokenFilter->id] : []) }}"><i class="bi bi-x-lg me-2" aria-hidden="true"></i>Clear</a>
                </div>
            </form>
            <p class="filter-auto-note mt-3 mb-0"><i class="bi bi-lightning-charge" aria-hidden="true"></i>The table updates as soon as you type or change a filter.</p>
            <p class="text-secondary mt-3 mb-0" id="worker-filter-status" role="status" hidden>Updating workers...</p>
            <p class="alert alert-danger mt-3 mb-0" id="worker-filter-error" role="alert" @if(! $errors->any()) hidden @endif>{{ $errors->any() ? implode(' ', $errors->all()) : '' }}</p>
        </div>

        <div id="worker-results" aria-label="Worker results" aria-busy="false">
            @include('workers.results')
        </div>
    </div>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/worker-filters.js') }}"></script>
@endpush
