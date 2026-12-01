@extends('layouts.app')

@section('title', $portalUser->name)

@section('content')
    @php($linked = $portalUser->agency)
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <a class="small text-decoration-none" href="{{ route('portal-users.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Agency Users</a>
            <div class="page-eyebrow mt-3">{{ $portalUser->isAgency() ? 'Agency portal login' : 'Retired company portal login' }}</div>
            <h1 class="page-title">{{ $portalUser->name }}</h1>
            <p class="page-lead mb-0">{{ $portalUser->email }}</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
            @if($portalUser->isAgency())
                <a class="btn btn-primary" href="{{ route('portal-users.edit', $portalUser) }}"><i class="bi bi-pencil-square me-2" aria-hidden="true"></i>Edit</a>
            @endif
            <form method="post" action="{{ route('portal-users.destroy', $portalUser) }}" data-confirm="Delete the portal login {{ $portalUser->email }}?{{ $portalUser->isAgency() ? ' The agency will no longer be able to sign in.' : '' }} Its tokens and history are kept.">
                @csrf
                @method('delete')
                <button class="btn btn-outline-danger" type="submit"><i class="bi bi-trash me-2" aria-hidden="true"></i>Delete login</button>
            </form>
        </div>
    </div>

    <div class="row g-4">
        <div class="col-xl-8">
            <div class="card">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Login details</h2></div>
                <div class="card-body p-4">
                    <dl class="row g-4 mb-0">
                        @foreach([
                            ['Linked agency', $linked?->name ?? 'Not linked'],
                            ['Login email', $portalUser->email],
                            ['Status', $portalUser->is_active ? 'Active' : 'Inactive'],
                            ['Last login', $portalUser->last_login_at?->format('d M Y, H:i') ?: 'Never'],
                            ['Created', $portalUser->created_at?->format('d M Y, H:i')],
                        ] as [$label, $value])
                            <div class="col-sm-6"><dt class="detail-label">{{ $label }}</dt><dd class="detail-value mb-0 text-break">{{ $value ?: 'Not available' }}</dd></div>
                        @endforeach
                    </dl>
                    @unless($portalUser->isAgency())
                        <div class="alert alert-info mt-4 mb-0">Company portal logins are no longer available, so this login cannot sign in. Delete it to free its email address for an agency login.</div>
                    @endunless
                    @if($linked && ! $linked->is_active)
                        <div class="alert alert-warning mt-4 mb-0">This agency is inactive, so the login is blocked even while it is active.</div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="card">
                <div class="card-header bg-white p-4"><h2 class="section-title mb-0">Portal activity</h2></div>
                <div class="card-body p-4">
                    <dl class="mb-0">
                        <dt class="detail-label">Tokens visible to this login</dt><dd class="detail-value">{{ number_format($counts['tokens']) }}</dd>
                        <dt class="detail-label">Drafts not submitted</dt><dd class="detail-value">{{ number_format($counts['drafts']) }}</dd>
                        <dt class="detail-label">Tokens created by this login</dt><dd class="detail-value mb-0">{{ number_format($counts['created']) }}</dd>
                    </dl>
                </div>
            </div>
        </div>
    </div>
@endsection
