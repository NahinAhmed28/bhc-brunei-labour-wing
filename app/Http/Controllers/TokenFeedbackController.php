<?php

namespace App\Http\Controllers;

use App\Http\Requests\TokenFeedbackRequest;
use App\Models\Token;
use App\Models\TokenFeedback;
use App\Services\TokenJourneyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TokenFeedbackController extends Controller
{
    /** The page receives with a script, so it can replace itself with the edit page in the browser history. */
    public function receive(Request $request, Token $token): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);
        TokenJourneyService::receive($token, $request->user(), $data['note'] ?? null);

        $url = $token->refresh()->staffUrl($request->user());
        $request->session()->flash('success', 'Portal submission received.');

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : redirect()->to($url);
    }

    public function store(TokenFeedbackRequest $request, Token $token): RedirectResponse
    {
        TokenJourneyService::addFeedback($token, $request->user(), $request->validated('message'), $request->boolean('return_token'));

        return back()->with('success', 'Feedback sent.');
    }

    public function resolve(Request $request, Token $token, TokenFeedback $feedback): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);
        abort_unless($feedback->token_id === $token->id, 404);
        TokenJourneyService::resolveFeedback($feedback, $request->user());

        return back()->with('success', 'Feedback resolved.');
    }
}
