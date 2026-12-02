{{-- Shown below a filter form that has data-live-filter; loads the script that updates its results. --}}
<p class="text-secondary mt-3 mb-0" data-live-filter-status role="status" hidden>Updating list...</p>
<p class="alert alert-danger mt-3 mb-0" data-live-filter-error role="alert" hidden></p>

@once
    @push('scripts')
    <script src="{{ asset('assets/js/table-filters.js') }}"></script>
    @endpush
@endonce
