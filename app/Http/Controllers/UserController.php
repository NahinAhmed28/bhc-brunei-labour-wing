<?php

namespace App\Http\Controllers;

use App\Models\Role;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index()
    {
        return view('users.index', ['users' => User::with('role')->orderBy('name')->paginate(20)]);
    }

    public function create()
    {
        return view('users.form', ['user' => new User, 'roles' => Role::whereNotIn('name', ['agency', 'company'])->orderBy('label')->get()]);
    }

    public function store(Request $r)
    {
        $data = $this->validateUser($r);
        $user = User::create($data + ['is_active' => $r->boolean('is_active')]);
        AuditService::record('create', 'users', $user, [], $user->only('name', 'email', 'role_id', 'is_active'));

        return redirect()->route('users.index')->with('success', 'User account created.');
    }

    public function edit(User $user)
    {
        if ($user->isPortalUser()) {
            return $user->isAgency() && $user->agency_id !== null
                ? redirect()->route('agencies.edit', $user->agency_id)
                : redirect()->route('portal-users.show', $user);
        }

        return view('users.form', ['user' => $user, 'roles' => Role::whereNotIn('name', ['agency', 'company'])->orderBy('label')->get()]);
    }

    public function update(Request $r, User $user)
    {
        abort_if($user->isPortalUser(), 403);
        $data = $this->validateUser($r, $user);
        if (blank($data['password'] ?? null)) {
            unset($data['password']);
        }$old = $user->only('name', 'email', 'role_id', 'is_active');
        $user->update($data + ['is_active' => $r->boolean('is_active')]);
        AuditService::record('update', 'users', $user, $old, $user->fresh()->only('name', 'email', 'role_id', 'is_active'));

        return redirect()->route('users.index')->with('success', 'User account updated.');
    }

    public function updateStatus(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate(['is_active' => ['required', 'boolean']]);
        $old = $user->only('is_active');

        $user->update(['is_active' => $data['is_active']]);
        AuditService::record(
            $user->is_active ? 'activate' : 'deactivate',
            'users',
            $user,
            $old,
            $user->only('is_active'),
        );

        return back()->with('success', $user->is_active ? 'User account activated.' : 'User account deactivated.');
    }

    private function validateUser(Request $r, ?User $user = null): array
    {
        return $r->validate(['name' => 'required|max:255', 'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user)], 'role_id' => ['required', Rule::exists('roles', 'id')->whereNotIn('name', ['agency', 'company'])], 'password' => [$user ? 'nullable' : 'required', 'string', 'min:10', 'confirmed'], 'is_active' => 'nullable|boolean']);
    }
}
