<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\UpdateTeamLogoRequest;
use App\Models\Team;
use App\Support\Logos\CongregationLogo;
use App\Support\Logos\LogoFinisher;
use App\Support\Logos\UnusableLogo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TeamLogoController extends Controller
{
    public function update(UpdateTeamLogoRequest $request, Team $team, LogoFinisher $finisher): RedirectResponse
    {
        try {
            $logo = $finisher->finish((string) $request->file('logo')->get());
        } catch (UnusableLogo $exception) {
            throw ValidationException::withMessages(['logo' => $exception->getMessage()]);
        }

        CongregationLogo::store($team, $logo);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Logo saved.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    public function destroy(Team $team): RedirectResponse
    {
        Gate::authorize('update', $team);

        CongregationLogo::remove($team);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Logo removed.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * The image itself, for anyone: people who unsubscribe or open an
     * invitation are not signed in.
     */
    public function show(string $name): Response
    {
        $contents = CongregationLogo::contents($name);

        abort_if($contents === null, 404);

        return response($contents, 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
