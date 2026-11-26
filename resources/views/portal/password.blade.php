@extends('layouts.app')

@section('title', 'Change password')

@section('content')
    <div class="mb-4">
        <h1 class="page-title">Change password</h1>
        <p class="page-lead mb-0">Enter your current password and choose a new password with at least 8 characters.</p>
    </div>
    <div class="row">
        <div class="col-lg-7 col-xl-6">
            <form method="post" action="{{ route('portal.password.update') }}">
                @csrf
                @method('put')
                <div class="card">
                    <div class="card-body p-4">
                        <div class="mb-3">
                            <label class="form-label" for="current-password">Current password</label>
                            <input class="form-control @error('current_password') is-invalid @enderror" id="current-password" type="password" name="current_password" autocomplete="current-password" required>
                            @error('current_password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="new-password">New password</label>
                            <input class="form-control @error('password') is-invalid @enderror" id="new-password" type="password" name="password" autocomplete="new-password" minlength="8" required>
                            @error('password')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                        <div class="mb-4">
                            <label class="form-label" for="confirm-password">Confirm new password</label>
                            <input class="form-control" id="confirm-password" type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required>
                        </div>
                        <button class="btn btn-primary" type="submit"><i class="bi bi-key me-2" aria-hidden="true"></i>Change password</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection
