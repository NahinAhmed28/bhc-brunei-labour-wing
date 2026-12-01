<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortalUserRequest;
use App\Models\Agency;
use App\Models\Company;
use App\Models\Role;
use App\Models\Token;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** "Agency & Company Users": the portal logins of agencies and companies, managed by administrators. */
class PortalUserController extends Controller
{
    private const AUDITED = ['name', 'email', 'role_id', 'agency_id', 'company_id', 'is_active'];

    public function index(Request $request): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:255'], 'type' => ['nullable', Rule::in(['agency', 'company'])]]);
        $users = User::query()
            ->with(['role', 'agency', 'company'])
            ->whereHas('role', fn (Builder $roles): Builder => $roles->whereIn('name', isset($filters['type']) ? [$filters['type']] : ['agency', 'company']))
            ->when($filters['q'] ?? null, function (Builder $query, string $search): void {
                $query->where(fn (Builder $matches): Builder => $matches
                    ->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%')
                    ->orWhereHas('agency', fn (Builder $agency): Builder => $agency->where('name', 'like', '%'.$search.'%'))
                    ->orWhereHas('company', fn (Builder $company): Builder => $company->where('name', 'like', '%'.$search.'%')));
            })
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('portal-users.index', compact('users'));
    }

    public function create(): View
    {
        return view('portal-users.form', ['portalUser' => new User(['is_active' => true])] + $this->linkOptions());
    }

    public function store(PortalUserRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $type = $data['account_type'];

        try {
            $portalUser = DB::transaction(function () use ($request, $data, $type): User {
                $portalUser = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'role_id' => Role::where('name', $type)->firstOrFail()->id,
                    $type.'_id' => $data[$type.'_id'],
                    'is_active' => $request->boolean('is_active'),
                ]);
                AuditService::record('create', 'portal-access', $portalUser, [], $portalUser->only(self::AUDITED));

                return $portalUser;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([$type.'_id' => 'This '.$type.' already has a portal login, or the email address is already used.']);
        }

        return redirect()->route('portal-users.show', $portalUser)->with('success', 'Portal login created.');
    }

    public function show(User $user): View
    {
        $this->ensurePortalUser($user);
        $user->load(['role', 'agency', 'company']);
        $linkedColumn = $user->isAgency() ? 'agency_id' : 'company_id';
        $linkedId = $user->agency_id ?? $user->company_id;
        $counts = [
            'tokens' => $linkedId === null ? 0 : Token::query()->where($linkedColumn, $linkedId)->count(),
            'drafts' => $linkedId === null ? 0 : Token::query()->withDrafts()->where('is_draft', true)->where($linkedColumn, $linkedId)->count(),
            'created' => $user->createdTokens()->count(),
        ];

        return view('portal-users.show', ['portalUser' => $user, 'counts' => $counts]);
    }

    public function edit(User $user): View
    {
        $this->ensurePortalUser($user);

        return view('portal-users.form', ['portalUser' => $user->load(['role', 'agency', 'company'])] + $this->linkOptions());
    }

    public function update(PortalUserRequest $request, User $user): RedirectResponse
    {
        $this->ensurePortalUser($user);
        $data = $request->validated();
        $old = $user->only(self::AUDITED);
        $attributes = ['name' => $data['name'], 'email' => $data['email'], 'is_active' => $request->boolean('is_active')];
        if (filled($data['password'] ?? null)) {
            $attributes += ['password' => $data['password'], 'remember_token' => Str::random(60)];
        }
        $user->forceFill($attributes)->save();
        AuditService::record('update', 'portal-access', $user, $old, $user->only(self::AUDITED) + (isset($attributes['password']) ? ['password_changed' => true] : []));

        return redirect()->route('portal-users.show', $user)->with('success', 'Portal login updated.');
    }

    /**
     * The login is soft-deleted so its tokens, uploads and history keep their author. Its email and
     * agency or company link are released, so the same email or record can get a new login.
     */
    public function destroy(User $user): RedirectResponse
    {
        $this->ensurePortalUser($user);

        DB::transaction(function () use ($user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $old = $user->only(self::AUDITED);
            $user->forceFill([
                'email' => 'deleted-'.$user->id.'-'.now()->timestamp.'@portal-login.invalid',
                'agency_id' => null,
                'company_id' => null,
                'is_active' => false,
                'remember_token' => Str::random(60),
            ])->save();
            $user->delete();
            AuditService::record('delete', 'portal-access', $user, $old);
        });

        return redirect()->route('portal-users.index')->with('success', 'Portal login deleted. Its tokens and history are kept.');
    }

    private function ensurePortalUser(User $user): void
    {
        abort_unless($user->isPortalUser(), 404);
    }

    /** @return array{agencies: Collection<int, Agency>, companies: Collection<int, Company>} Records without a login yet. */
    private function linkOptions(): array
    {
        return [
            'agencies' => Agency::query()->whereDoesntHave('portalUser')->orderBy('name')->get(['id', 'name', 'email', 'is_active']),
            'companies' => Company::query()->whereDoesntHave('portalUser')->orderBy('name')->get(['id', 'name', 'email', 'is_active']),
        ];
    }
}
