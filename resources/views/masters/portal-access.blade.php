@if($item->exists && auth()->user()->isAdmin())
    <section class="card mt-4" aria-labelledby="portal-access-title">
        <div class="card-header bg-white p-3">
            <h2 class="h5 mb-0" id="portal-access-title"><i class="bi bi-shield-lock me-2"></i>Portal access</h2>
        </div>
        <div class="card-body p-4">
            @if($item->portalUser)
                <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                    <strong>{{ $item->portalUser->email }}</strong>
                    <span class="badge text-bg-{{ $item->portalUser->is_active ? 'success' : 'secondary' }}">{{ $item->portalUser->is_active ? 'Active login' : 'Inactive login' }}</span>
                </div>
                <p class="small text-muted">The login email is locked. Changing the master record's email does not change this login.</p>
                @if($item->email !== $item->portalUser->email)
                    <div class="alert alert-info">This login still uses {{ $item->portalUser->email }}. The master record now uses {{ $item->email ?: 'no email address' }}.</div>
                @endif
                @unless($item->is_active)
                    <div class="alert alert-warning">This {{ $type === 'agencies' ? 'agency' : 'company' }} is inactive, so its portal login is blocked even when the login is active.</div>
                @endunless
                <form method="post" action="{{ route($type.'.portal.password', $item) }}">
                    @csrf
                    @method('put')
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="portal-password">New password</label>
                            <input class="form-control" id="portal-password" type="password" name="password" minlength="8" autocomplete="new-password" required>
                            <div class="form-text">At least 8 characters.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="portal-password-confirmation">Confirm password</label>
                            <input class="form-control" id="portal-password-confirmation" type="password" name="password_confirmation" minlength="8" autocomplete="new-password" required>
                        </div>
                        <div class="col-12"><button class="btn btn-primary">Reset password</button></div>
                    </div>
                </form>
                <hr>
                <form method="post" action="{{ route($type.'.portal.status', $item) }}">
                    @csrf
                    @method('patch')
                    <input type="hidden" name="is_active" value="{{ $item->portalUser->is_active ? 0 : 1 }}">
                    <button class="btn btn-outline-{{ $item->portalUser->is_active ? 'danger' : 'success' }}">{{ $item->portalUser->is_active ? 'Deactivate login' : 'Activate login' }}</button>
                </form>
            @elseif(blank($item->email))
                <div class="alert alert-info mb-0">Save an email address on this record before creating a portal login.</div>
            @else
                <p>Create a login using the saved email <strong>{{ $item->email }}</strong>. This email will be locked once the login is created.</p>
                <form method="post" action="{{ route($type.'.portal.store', $item) }}">
                    @csrf
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label" for="portal-password">Initial password</label>
                            <input class="form-control" id="portal-password" type="password" name="password" minlength="8" autocomplete="new-password" required>
                            <div class="form-text">At least 8 characters.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="portal-password-confirmation">Confirm password</label>
                            <input class="form-control" id="portal-password-confirmation" type="password" name="password_confirmation" minlength="8" autocomplete="new-password" required>
                        </div>
                        <div class="col-12"><button class="btn btn-primary">Create login</button></div>
                    </div>
                </form>
            @endif
        </div>
    </section>
@endif
