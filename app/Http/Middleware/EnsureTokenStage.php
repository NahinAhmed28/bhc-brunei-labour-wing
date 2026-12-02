<?php

namespace App\Http\Middleware;

use App\Models\Token;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps administrators on the one page that matches whether the token has been received: "review" routes
 * serve tokens waiting to be received, "edit" routes received ones. Other staff are not affected.
 */
class EnsureTokenStage
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string $stage): Response
    {
        $user = $request->user();
        $token = $request->route('token');

        if (! $user->isAdmin() || ! $token instanceof Token) {
            return $next($request);
        }

        if ($token->isAwaitingReceipt() !== ($stage === 'review')) {
            return $this->refuse($request, $token);
        }

        $response = $next($request);
        if ($request->isMethodSafe()) {
            // The Back button must ask the server again instead of showing a copy from before the token moved on.
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }

    private function refuse(Request $request, Token $token): Response
    {
        $url = $token->staffUrl($request->user());

        if ($request->isMethodSafe()) {
            $request->session()->reflash();

            return redirect()->to($url);
        }

        $message = $token->isAwaitingReceipt()
            ? 'Receive this token before editing it.'
            : 'This token has already been received, so its review is closed.';

        return $request->expectsJson()
            ? response()->json(['message' => $message, 'redirect' => $url], 409)
            : redirect()->to($url)->withErrors(['token' => $message]);
    }
}
