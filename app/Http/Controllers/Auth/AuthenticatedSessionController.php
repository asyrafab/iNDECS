<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticatedSessionController extends Controller
{
    // Staff sign in through the home page dialog; this address opens it on the Kakitangan tab, keeping any flashed message.
    public function create(Request $request): RedirectResponse
    {
        $request->session()->reflash();

        return redirect()->route('home')->with('open_welcome_login', 'staff');
    }

    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();
        $request->session()->regenerate();

        $user = $request->user();

        if (! $user?->canAccessStaffWorkspace()) {
            Auth::logout();

            return back()->withErrors(['email' => 'Akaun ini tidak mempunyai akses kepada ruang kerja staf iNDECS.']);
        }

        return redirect()->intended($request->input('_welcome_login') === '1' ? route('home') : $user->staffHomeRoute());
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')->with('skip_welcome_introduction', true);
    }
}
