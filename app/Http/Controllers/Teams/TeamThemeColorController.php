<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\UpdateTeamThemeColorRequest;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

class TeamThemeColorController extends Controller
{
    public function __invoke(UpdateTeamThemeColorRequest $request, Team $team): RedirectResponse
    {
        $color = $request->validated('theme_color');
        $team->forceFill(['theme_color' => $color])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => $color === null ? __('Theme color removed.') : __('Theme color saved.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }
}
