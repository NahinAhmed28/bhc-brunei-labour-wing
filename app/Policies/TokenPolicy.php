<?php

namespace App\Policies;

use App\Models\Token;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class TokenPolicy
{
    public function viewAny(User $user): bool
    {
        return ! $user->isPortalUser() || $user->canAccessPortal();
    }

    public function view(User $user, Token $token): Response
    {
        if (! $user->isPortalUser()) {
            return Response::allow();
        }

        $ownsToken = ($user->isAgency() && $user->agency_id === $token->agency_id)
            || ($user->isCompany() && $user->company_id === $token->company_id);

        return $user->canAccessPortal() && $ownsToken
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function create(User $user): bool
    {
        return $user->isAdmin() || ($user->isPortalUser() && $user->canAccessPortal());
    }

    public function update(User $user, Token $token): Response
    {
        if ($user->isAdmin()) {
            return Response::allow();
        }

        if (! $user->isPortalUser()) {
            return Response::deny();
        }

        $visibility = $this->view($user, $token);

        return $visibility->denied() ? $visibility : ($token->isPortalLocked()
            ? Response::deny('This token is locked for portal updates.')
            : Response::allow());
    }

    public function uploadDocuments(User $user, Token $token): Response
    {
        return $this->update($user, $token);
    }

    public function resubmit(User $user, Token $token): Response
    {
        return $this->update($user, $token);
    }
}
