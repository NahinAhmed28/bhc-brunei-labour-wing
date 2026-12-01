<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role_id', 'is_active', 'last_login_at', 'agency_id', 'company_id'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function agency(): BelongsTo
    {
        return $this->belongsTo(Agency::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function isAdmin(): bool
    {
        return $this->hasAnyRole('super-admin', 'administrator');
    }

    public function isAgency(): bool
    {
        return $this->hasAnyRole('agency');
    }

    public function isCompany(): bool
    {
        return $this->hasAnyRole('company');
    }

    public function isPortalUser(): bool
    {
        return $this->isAgency() || $this->isCompany();
    }

    public function canAccessPortal(): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isAgency()) {
            return $this->agency_id !== null && $this->company_id === null
                && $this->agency()->where('is_active', true)->exists();
        }

        if ($this->isCompany()) {
            return $this->company_id !== null && $this->agency_id === null
                && $this->company()->where('is_active', true)->exists();
        }

        return false;
    }

    #[Scope]
    protected function staff(Builder $query): Builder
    {
        return $query->whereNull('agency_id')->whereNull('company_id')
            ->whereDoesntHave('role', fn (Builder $roles) => $roles->whereIn('name', ['agency', 'company']));
    }

    public function heldTokens(): HasMany
    {
        return $this->hasMany(Token::class, 'current_holder_id');
    }

    public function createdTokens(): HasMany
    {
        return $this->hasMany(Token::class, 'created_by');
    }

    public function isSuperAdmin(): bool
    {
        return $this->role?->name === 'super-admin';
    }

    public function hasAnyRole(string ...$roles): bool
    {
        return in_array($this->role?->name, $roles, true);
    }

    public function hasPermission(string $permission): bool
    {
        return $this->isSuperAdmin() || (bool) $this->role?->permissions()->where('name', $permission)->exists();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
