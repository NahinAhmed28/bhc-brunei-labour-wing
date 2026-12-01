@extends('layouts.app')

@section('title', $portalUser->exists ? 'Edit portal login' : 'Add portal login')

@section('content')
    @php($accountType = old('account_type', $portalUser->exists ? ($portalUser->isAgency() ? 'agency' : 'company') : 'agency'))
    <div class="mb-4">
        <a class="small text-decoration-none" href="{{ $portalUser->exists ? route('portal-users.show', $portalUser) : route('portal-users.index') }}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>{{ $portalUser->exists ? 'Back to login' : 'Agency & Company Users' }}</a>
        <div class="page-eyebrow mt-3">Access control</div>
        <h1 class="page-title">{{ $portalUser->exists ? 'Edit portal login' : 'Add portal login' }}</h1>
        <p class="page-lead mb-0">{{ $portalUser->exists ? 'The linked agency or company cannot change. To link a different one, delete this login and create a new one.' : 'Each agency or company can have one portal login.' }}</p>
    </div>

    <form method="post" action="{{ $portalUser->exists ? route('portal-users.update', $portalUser) : route('portal-users.store') }}" data-portal-user-form>
        @csrf
        @if($portalUser->exists) @method('put') @endif
        <div class="card">
            <div class="card-body p-4">
                <div class="row g-3">
                    @if($portalUser->exists)
                        <div class="col-md-6">
                            <div class="form-label">Account type</div>
                            <p class="form-control-plaintext mb-0">{{ $portalUser->isAgency() ? 'Agency' : 'Company' }}</p>
                        </div>
                        <div class="col-md-6">
                            <div class="form-label">Linked {{ $portalUser->isAgency() ? 'agency' : 'company' }}</div>
                            <p class="form-control-plaintext mb-0">{{ ($portalUser->agency ?? $portalUser->company)?->name ?? 'Not linked' }}</p>
                        </div>
                    @else
                        <div class="col-md-4">
                            <label class="form-label" for="portal-user-account-type">Account type *</label>
                            <select class="form-select @error('account_type') is-invalid @enderror" id="portal-user-account-type" name="account_type" required data-account-type>
                                <option value="agency" @selected($accountType === 'agency')>Agency</option>
                                <option value="company" @selected($accountType === 'company')>Company</option>
                            </select>
                            @error('account_type')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        @foreach(['agency' => $agencies, 'company' => $companies] as $type => $records)
                            <div class="col-md-8" data-account-record="{{ $type }}" @if($accountType !== $type) hidden @endif>
                                <label class="form-label" for="portal-user-{{ $type }}">{{ ucfirst($type) }} *</label>
                                <select class="form-select @error($type.'_id') is-invalid @enderror" id="portal-user-{{ $type }}" name="{{ $type }}_id" required @disabled($accountType !== $type) data-record-select>
                                    <option value="">Select {{ $type === 'agency' ? 'an agency' : 'a company' }} without a login</option>
                                    @foreach($records as $record)
                                        <option value="{{ $record->id }}" data-email="{{ $record->email }}" data-name="{{ $record->name }}" @selected((string) old($type.'_id') === (string) $record->id)>{{ $record->name }}{{ $record->is_active ? '' : ' (inactive)' }}</option>
                                    @endforeach
                                </select>
                                @error($type.'_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                                @if($records->isEmpty())<div class="form-text">Every {{ $type }} already has a portal login.</div>@endif
                            </div>
                        @endforeach
                    @endif
                    <div class="col-md-6">
                        <label class="form-label" for="portal-user-name">Name *</label>
                        <input class="form-control @error('name') is-invalid @enderror" id="portal-user-name" name="name" value="{{ old('name', $portalUser->name) }}" maxlength="255" required>
                        @error('name')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="portal-user-email">Login email *</label>
                        <input class="form-control @error('email') is-invalid @enderror" id="portal-user-email" type="email" name="email" value="{{ old('email', $portalUser->email) }}" maxlength="255" autocomplete="off" required>
                        @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        @unless($portalUser->exists)<div class="form-text">Filled from the agency's or company's saved email when you choose it. You can change it.</div>@endunless
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="portal-user-password">{{ $portalUser->exists ? 'New password' : 'Password *' }}</label>
                        <input class="form-control @error('password') is-invalid @enderror" id="portal-user-password" type="password" name="password" minlength="8" autocomplete="new-password" @required(! $portalUser->exists)>
                        @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        <div class="form-text">At least 8 characters.{{ $portalUser->exists ? ' Leave blank to keep the current password.' : '' }}</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label" for="portal-user-password-confirmation">Confirm password</label>
                        <input class="form-control" id="portal-user-password-confirmation" type="password" name="password_confirmation" minlength="8" autocomplete="new-password" @required(! $portalUser->exists)>
                    </div>
                    <div class="col-12">
                        <div class="form-check form-switch">
                            <input type="hidden" name="is_active" value="0">
                            <input class="form-check-input" id="portal-user-active" type="checkbox" name="is_active" value="1" @checked(old('is_active', $portalUser->is_active ?? true))>
                            <label class="form-check-label" for="portal-user-active">Active login</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white p-3 text-end">
                <a class="btn btn-light" href="{{ $portalUser->exists ? route('portal-users.show', $portalUser) : route('portal-users.index') }}">Cancel</a>
                <button class="btn btn-primary ms-2" type="submit">{{ $portalUser->exists ? 'Save login' : 'Create login' }}</button>
            </div>
        </div>
    </form>
@endsection

@push('scripts')
<script>
document.querySelectorAll('[data-portal-user-form]').forEach(function (form) {
    var accountType = form.querySelector('[data-account-type]');
    var email = form.querySelector('[name="email"]');
    var name = form.querySelector('[name="name"]');
    if (!accountType) {
        return;
    }
    var showRecords = function () {
        form.querySelectorAll('[data-account-record]').forEach(function (group) {
            var visible = group.dataset.accountRecord === accountType.value;
            group.hidden = !visible;
            group.querySelector('select').disabled = !visible;
        });
    };
    form.querySelectorAll('[data-record-select]').forEach(function (select) {
        select.addEventListener('change', function () {
            var option = select.selectedOptions[0];
            if (option && option.dataset.email && !email.value) {
                email.value = option.dataset.email;
            }
            if (option && option.dataset.name && !name.value) {
                name.value = option.dataset.name;
            }
        });
    });
    accountType.addEventListener('change', showRecords);
    showRecords();
});
</script>
@endpush
