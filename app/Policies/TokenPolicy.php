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

    /** The token PDF exists once the application is submitted; a draft has none. */
    public function downloadPdf(User $user, Token $token): Response
    {
        $visibility = $this->view($user, $token);

        return $visibility->denied() || ! $token->is_draft ? $visibility : Response::denyAsNotFound();
    }

    /** Portal users may change their drafts, and a submitted token only while the High Commission has sent it back to them. */
    public function update(User $user, Token $token): Response
    {
        $access = $this->changeAccess($user, $token);

        if ($access->denied() || ! $user->isPortalUser() || $token->is_draft) {
            return $access;
        }

        return $token->isSentBackForUpdate()
            ? Response::allow()
            : Response::deny('This token is under review by the High Commission. You can change it again if it is sent back to you.');
    }

    public function uploadDocuments(User $user, Token $token): Response
    {
        return $this->update($user, $token);
    }

    /** TokenJourneyService::resubmit() reports a missing send-back as a validation error. A draft is submitted, not resubmitted. */
    public function resubmit(User $user, Token $token): Response
    {
        return $token->is_draft ? Response::deny('Submit this draft from its form.') : $this->changeAccess($user, $token);
    }

    /** Admins may change any token; portal users only tokens they own that are not accepted or cancelled. */
    private function changeAccess(User $user, Token $token): Response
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
}
