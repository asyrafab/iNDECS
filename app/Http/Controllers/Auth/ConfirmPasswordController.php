<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Contracts\StaffAuthenticator;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

/** KEJ-001: re-authentication before issuing or revoking official letters. Uses the same driver as staff login. */
final class ConfirmPasswordController extends Controller
{
    public function show(): View
    {
        return view('auth.confirm-password', ['usesMbsp' => $this->usesMbsp()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['password' => ['required', 'string', 'max:500']]);
        $user = $request->user();
        $key = 'password-confirm:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw ValidationException::withMessages(['password' => 'Terlalu banyak percubaan. Cuba semula dalam '.RateLimiter::availableIn($key).' saat.']);
        }

        $password = (string) $request->input('password');
        try {
            $confirmed = $this->usesMbsp()
                ? filled($user->staff_number) && ($profile = app(StaffAuthenticator::class)->authenticate((string) $user->staff_number, $password)) !== null
                    && (string) ($profile['staff_number'] ?? '') === (string) $user->staff_number
                : app()->environment(['local', 'testing']) && filled($user->password) && Hash::check($password, $user->password);
        } catch (RuntimeException $e) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['password' => $e->getMessage()]);
        }

        if (! $confirmed) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['password' => 'Kata laluan tidak sah.']);
        }
        RateLimiter::clear($key);
        $request->session()->passwordConfirmed();

        return redirect()->intended(route('home'));
    }

    private function usesMbsp(): bool
    {
        return config('indecs.staff_auth_driver') !== 'local';
    }
}
