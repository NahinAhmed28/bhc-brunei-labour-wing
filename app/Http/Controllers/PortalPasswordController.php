<?php

namespace App\Http\Controllers;

use App\Http\Requests\PortalPasswordRequest;
use App\Services\AuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PortalPasswordController extends Controller
{
    public function edit(Request $request): View
    {
        abort_unless($request->user()->canAccessPortal(), 403);

        return view('portal.password');
    }

    public function update(PortalPasswordRequest $request): RedirectResponse
    {
        DB::transaction(function () use ($request): void {
            $user = $request->user();
            $user->forceFill([
                'password' => $request->validated('password'),
                'remember_token' => Str::random(60),
            ])->save();
            AuditService::record('change-password', 'portal-access', $user);
        });

        $request->session()->regenerate();

        return redirect()->route('portal.password.edit')->with('success', 'Password changed.');
    }
}
