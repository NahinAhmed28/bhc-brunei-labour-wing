@extends('layouts.app')

@section('title', 'Audit trail')

@section('content')
    @php
        $label = fn (?string $value) => ucfirst(str_replace(['-', '_'], ' ', (string) $value));
        $show = function (string $module, string $key, mixed $value): string {
            if (is_array($value)) {
                $value = json_encode($value);
            }
            $value = $value === null ? null : (string) $value;

            return $module === 'workers' ? \App\Services\WorkerHistoryService::displayValue($key, $value) : ($value === null || $value === '' ? '—' : $value);
        };
    @endphp

    <div class="mb-4">
        <div class="page-eyebrow">Immutable activity record</div>
        <h1 class="page-title">Audit trail</h1>
        <p class="page-lead">Who did what and when: every change, download and export with the changed fields, actor and source address. Worker personal details are never shown here — see the worker's edit history.</p>
    </div>

    <div class="card">
        <div class="card-body border-bottom">
            <form class="filter-grid" method="get" action="{{ route('audit.index') }}" data-live-filter="audit-results">
                <div class="filter-search">
                    <label class="form-label" for="audit-search">Search</label>
                    <input class="form-control" id="audit-search" name="q" value="{{ request('q') }}" placeholder="Search module, action or reason">
                </div>
                <div>
                    <label class="form-label" for="audit-user">User</label>
                    <select class="form-select" id="audit-user" name="user_id">
                        <option value="">All users</option>
                        @foreach($users as $user)
                            <option value="{{ $user->id }}" @selected((string) request('user_id') === (string) $user->id)>{{ $user->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" for="audit-module">Module</label>
                    <select class="form-select" id="audit-module" name="module">
                        <option value="">All modules</option>
                        @foreach($modules as $module)
                            <option value="{{ $module }}" @selected(request('module') === $module)>{{ $label($module) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" for="audit-action">Action</label>
                    <select class="form-select" id="audit-action" name="action">
                        <option value="">All actions</option>
                        @foreach($actions as $action)
                            <option value="{{ $action }}" @selected(request('action') === $action)>{{ $label($action) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" for="audit-record">Record ID</label>
                    <input class="form-control" id="audit-record" name="record_id" value="{{ request('record_id') }}" inputmode="numeric">
                </div>
                <div>
                    <label class="form-label" for="audit-from">From</label>
                    <input class="form-control" id="audit-from" type="date" name="from_date" value="{{ request('from_date') }}">
                </div>
                <div>
                    <label class="form-label" for="audit-to">To</label>
                    <input class="form-control" id="audit-to" type="date" name="to_date" value="{{ request('to_date') }}">
                </div>
                <div class="filter-actions">
                    <button class="btn btn-outline-primary" type="submit"><i class="bi bi-funnel me-2" aria-hidden="true"></i>Apply filters</button>
                    <a class="btn btn-light" href="{{ route('audit.index') }}" data-filter-clear><i class="bi bi-x-lg me-2" aria-hidden="true"></i>Clear</a>
                </div>
            </form>
            <x-live-filter-status />
        </div>

        <div id="audit-results" aria-label="Audit entries" aria-busy="false">
        <div class="table-responsive">
            <table class="table mb-0">
                <thead>
                <tr>
                    <th class="ps-4">Time</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>Module</th>
                    <th>Record</th>
                    <th>Changes</th>
                    <th class="pe-4">IP address</th>
                </tr>
                </thead>
                <tbody>
                @forelse($logs as $log)
                    @php
                        $changes = $log->changedValues();
                        $workerId = $log->workerId();
                    @endphp
                    <tr>
                        <td class="ps-4 text-nowrap">{{ $log->created_at->format('d M Y, H:i:s') }}</td>
                        <td>{{ $log->user?->name ?: 'System' }}</td>
                        <td><strong>{{ $label($log->action) }}</strong></td>
                        <td>{{ str_replace('-', ' ', $log->module) }}</td>
                        <td class="text-nowrap">
                            @if($workerId)
                                <a href="{{ route('workers.show', $workerId) }}#history">Worker #{{ $workerId }}</a>
                                @if($log->module === 'documents')<span class="d-block small text-secondary">Document #{{ $log->record_id }}</span>@endif
                            @else
                                {{ $log->record_id ?: '—' }}
                            @endif
                        </td>
                        <td class="small" style="min-width: 16rem">
                            @if($changes === [] && ! $log->reason)
                                <span class="text-secondary">—</span>
                            @else
                                @php($isCreate = ($log->old_values ?? []) === [] )
                                @if($changes !== [])
                                    <details>
                                        <summary>{{ count($changes) }} {{ \Illuminate\Support\Str::plural('field', count($changes)) }}: {{ \Illuminate\Support\Str::limit(collect(array_keys($changes))->map(fn ($key) => $log->module === 'workers' ? \App\Services\WorkerHistoryService::fieldLabel($key) : $label($key))->implode(', '), 90) }}</summary>
                                        <ul class="list-unstyled mt-1 mb-0">
                                            @foreach($changes as $key => [$before, $after])
                                                <li class="mt-1">
                                                    <span class="fw-semibold">{{ $log->module === 'workers' ? \App\Services\WorkerHistoryService::fieldLabel($key) : $label($key) }}:</span>
                                                    @unless($isCreate)<span class="text-secondary">{{ \Illuminate\Support\Str::limit($show($log->module, $key, $before), 80) }}</span> →@endunless
                                                    {{ \Illuminate\Support\Str::limit($show($log->module, $key, $after), 80) }}
                                                </li>
                                            @endforeach
                                        </ul>
                                    </details>
                                @endif
                                @if($log->reason)<div class="text-secondary mt-1">Reason: {{ \Illuminate\Support\Str::limit($log->reason, 120) }}</div>@endif
                            @endif
                        </td>
                        <td class="pe-4">{{ $log->ip_address ?: '—' }}</td>
                    </tr>
                @empty
                    <tr><td class="ps-4 text-secondary" colspan="7">No audit entries match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-list-pagination :paginator="$logs" />
        </div>
    </div>
@endsection
