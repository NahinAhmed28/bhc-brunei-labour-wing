<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortalAccountPasswordRequest;
use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PortalAccountController extends Controller
{
    public function storeAgency(PortalAccountPasswordRequest $request, Agency $agency): RedirectResponse
    {
        return $this->store($request, $agency);
    }

    public function storeCompany(PortalAccountPasswordRequest $request, Company $company): RedirectResponse
    {
        return $this->store($request, $company);
    }

    public function resetAgency(PortalAccountPasswordRequest $request, Agency $agency): RedirectResponse
    {
        return $this->resetPassword($request, $agency);
    }

    public function resetCompany(PortalAccountPasswordRequest $request, Company $company): RedirectResponse
    {
        return $this->resetPassword($request, $company);
    }

    public function statusAgency(Request $request, Agency $agency): RedirectResponse
    {
        return $this->updateStatus($request, $agency);
    }

    public function statusCompany(Request $request, Company $company): RedirectResponse
    {
        return $this->updateStatus($request, $company);
    }

    private function store(PortalAccountPasswordRequest $request, Agency|Company $record): RedirectResponse
    {
        try {
            DB::transaction(function () use ($request, $record): void {
                $record = $record->newQuery()->lockForUpdate()->findOrFail($record->id);

                if ($record->portalUser()->exists()) {
                    throw ValidationException::withMessages(['portal_access' => 'This record already has a portal login.']);
                }

                if (blank($record->email)) {
                    throw ValidationException::withMessages(['portal_access' => 'Save an email address on this record before creating a portal login.']);
                }

                if (User::whereRaw('LOWER(email) = ?', [mb_strtolower($record->email)])->exists()) {
                    throw ValidationException::withMessages(['portal_access' => 'This email address is already used by another user.']);
                }

                $roleName = $record instanceof Agency ? 'agency' : 'company';
                $user = User::create([
                    'name' => $record->name,
                    'email' => $record->email,
                    'password' => $request->validated('password'),
                    'role_id' => Role::where('name', $roleName)->firstOrFail()->id,
                    $roleName.'_id' => $record->id,
                    'is_active' => true,
                ]);
                AuditService::record('create', 'portal-access', $user, [], $user->only('name', 'email', 'role_id', 'agency_id', 'company_id', 'is_active'));
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['portal_access' => 'A portal login already exists for this record or email address.']);
        }

        return back()->with('success', 'Portal login created.');
    }

    private function resetPassword(PortalAccountPasswordRequest $request, Agency|Company $record): RedirectResponse
    {
        DB::transaction(function () use ($request, $record): void {
            $user = $record->portalUser()->lockForUpdate()->firstOrFail();
            $user->forceFill([
                'password' => $request->validated('password'),
                'remember_token' => Str::random(60),
            ])->save();
            AuditService::record('reset-password', 'portal-access', $user);
        });

        return back()->with('success', 'Portal password reset.');
    }

    private function updateStatus(Request $request, Agency|Company $record): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate([
            'is_active' => ['required', 'boolean'],
            'email' => ['prohibited'],
            'name' => ['prohibited'],
            'role_id' => ['prohibited'],
        ]);

        DB::transaction(function () use ($data, $record): void {
            $user = $record->portalUser()->lockForUpdate()->firstOrFail();
            $old = $user->only('is_active');
            $user->update(['is_active' => $data['is_active']]);
            AuditService::record($user->is_active ? 'activate' : 'deactivate', 'portal-access', $user, $old, $user->only('is_active'));
        });

        return back()->with('success', $data['is_active'] ? 'Portal login activated.' : 'Portal login deactivated.');
    }
}
