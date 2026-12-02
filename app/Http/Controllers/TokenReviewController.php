<?php

namespace App\Http\Controllers;

use App\Http\Requests\TokenReviewRequest;
use App\Models\Token;
use App\Services\TokenChecklistService;
use App\Services\TokenJourneyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TokenReviewController extends Controller
{
    /**
     * Saves the document, originals and payment checks, then applies the decision: approve, return for
     * correction with feedback, or reject. A refused decision also discards the checks sent with it, which
     * the form shows again from the old input.
     */
    public function update(TokenReviewRequest $request, Token $token): RedirectResponse
    {
        $decision = $request->validated('decision');
        $note = trim((string) $request->validated('decision_note')) ?: null;

        DB::transaction(function () use ($request, $token, $decision, $note): void {
            $token = Token::query()->lockForUpdate()->findOrFail($token->id);
            if (! $token->isAwaitingReceipt()) {
                throw ValidationException::withMessages(['token' => 'This token has already been received, so its review is closed.']);
            }
            if ($decision !== 'save' && $token->isPortalLocked()) {
                throw ValidationException::withMessages(['decision' => 'This token already has a final decision.']);
            }

            TokenChecklistService::saveReview($token, $request->validated(), $request->user());

            match ($decision) {
                'approve' => TokenJourneyService::approve($token, $request->user(), $note),
                'return' => TokenJourneyService::addFeedback($token, $request->user(), $note, true),
                'reject' => TokenJourneyService::reject($token, $request->user(), $note),
                default => null,
            };
        });

        return redirect()->to($token->staffUrl($request->user()).'#review')->with('success', match ($decision) {
            'approve' => 'Application approved. The agency can no longer change it.',
            'return' => 'Application returned for correction. The agency can now replace the documents marked missing or invalid.',
            'reject' => 'Application rejected.',
            default => 'Review saved.',
        });
    }
}
