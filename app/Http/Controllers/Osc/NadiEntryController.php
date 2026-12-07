<?php

declare(strict_types=1);

namespace App\Http\Controllers\Osc;

use App\Enums\Osc\MeetingRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Models\Osc\Meeting;
use App\Services\Osc\OscAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

final class NadiEntryController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $request->user();
        $access = $actor?->canAccessOsc() === true;
        $manager = $access && OscAccess::canManage($actor);
        $meetings = collect();
        if ($access) {
            $meetings = Meeting::query()->whereHas('versions')
                ->when(! $manager, fn (Builder $query) => $query->where(fn (Builder $scope) => $scope
                    ->whereHas('members', fn (Builder $members) => $members->where('user_id', $actor->id))
                    ->orWhereHas('items', fn (Builder $items) => $items->where('presenter_id', $actor->id))))
                ->with(['members' => fn ($members) => $members->where('user_id', $actor->id)])
                ->latest('scheduled_at')->orderByDesc('id')->paginate(20);
        }

        return response()->view('osc.nadi-entry', [
            'screen' => 'home', 'actor' => $actor, 'access' => $access, 'manager' => $manager,
            'localLogin' => config('indecs.staff_auth_driver') === 'local',
            'meetings' => $meetings, 'stenoRole' => MeetingRole::Steno, 'secretaryRole' => MeetingRole::Secretary,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function login(): Response
    {
        return response()->view('osc.nadi-entry', [
            'screen' => 'login', 'localLogin' => config('indecs.staff_auth_driver') === 'local',
        ], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function authenticate(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();
        $request->session()->regenerate();

        if ($request->user()?->canAccessOsc() !== true) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('nadi.login')->withErrors(['access' => 'Akaun ini belum diberikan akses NADI.']);
        }

        $home = route('nadi.home');
        $intended = $request->session()->pull('url.intended');

        return redirect(is_string($intended) && str_starts_with($intended, $home.'/meetings/') ? $intended : $home);
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('nadi.home');
    }
}
