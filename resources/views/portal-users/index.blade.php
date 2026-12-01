@extends('layouts.app')

@section('title', 'Agency & Company Users')

@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <div class="page-eyebrow">Access control</div>
            <h1 class="page-title">Agency &amp; Company Users</h1>
            <p class="page-lead mb-0">Portal logins for agencies and companies. Each login sees only its own agency's or company's tokens and documents.</p>
        </div>
        <a class="btn btn-primary" href="{{ route('portal-users.create') }}"><i class="bi bi-person-plus me-2" aria-hidden="true"></i>Add login</a>
    </div>

    <div class="card">
        <div class="card-body border-bottom">
            <form class="filter-grid filter-grid-compact" method="get" role="search">
                <div class="filter-search">
                    <label class="form-label" for="portal-user-search">Search</label>
                    <input class="form-control" id="portal-user-search" name="q" value="{{ request('q') }}" placeholder="Name, email, agency or company" maxlength="255">
                </div>
                <div>
                    <label class="form-label" for="portal-user-type">Account type</label>
                    <select class="form-select" id="portal-user-type" name="type">
                        <option value="">Agencies and companies</option>
                        <option value="agency" @selected(request('type') === 'agency')>Agencies</option>
                        <option value="company" @selected(request('type') === 'company')>Companies</option>
                    </select>
                </div>
                <div class="filter-actions">
                    <button class="btn btn-outline-primary" type="submit"><i class="bi bi-search me-2" aria-hidden="true"></i>Search</button>
                    <a class="btn btn-light" href="{{ route('portal-users.index') }}"><i class="bi bi-x-lg me-2" aria-hidden="true"></i>Clear</a>
                </div>
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover mb-0">
                <thead>
                <tr>
                    <th class="ps-4" scope="col">User</th>
                    <th scope="col">Type</th>
                    <th scope="col">Agency / company</th>
                    <th scope="col">Status</th>
                    <th scope="col">Last login</th>
                    <th class="text-end pe-4" scope="col">Actions</th>
                </tr>
                </thead>
                <tbody>
                @forelse($users as $listedUser)
                    <tr>
                        <td class="ps-4"><strong>{{ $listedUser->name }}</strong><small class="d-block text-secondary">{{ $listedUser->email }}</small></td>
                        <td>{{ $listedUser->isAgency() ? 'Agency' : 'Company' }}</td>
                        <td>{{ ($listedUser->agency ?? $listedUser->company)?->name ?? 'Not linked' }}</td>
                        <td><span class="status {{ $listedUser->is_active ? 'status-success' : 'status-danger' }}">{{ $listedUser->is_active ? 'Active' : 'Inactive' }}</span></td>
                        <td class="text-nowrap">{{ $listedUser->last_login_at?->format('d M Y, H:i') ?: 'Never' }}</td>
                        <td class="text-end pe-4 text-nowrap">
                            <a class="btn btn-sm btn-light" href="{{ route('portal-users.show', $listedUser) }}">View</a>
                            <a class="btn btn-sm btn-light" href="{{ route('portal-users.edit', $listedUser) }}"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit</a>
                            <form class="d-inline" method="post" action="{{ route('portal-users.destroy', $listedUser) }}" data-confirm="Delete the portal login {{ $listedUser->email }}? The {{ $listedUser->isAgency() ? 'agency' : 'company' }} will no longer be able to sign in. Its tokens and history are kept.">
                                @csrf
                                @method('delete')
                                <button class="btn btn-sm btn-link text-danger" type="submit"><i class="bi bi-trash me-1" aria-hidden="true"></i>Delete</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center text-secondary py-5">No agency or company logins found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>

        <x-list-pagination :paginator="$users" />
    </div>
@endsection
