<?php

namespace App\Http\Controllers\Teams;

use App\Actions\Teams\CreateTeam;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\DeleteTeamRequest;
use App\Http\Requests\Teams\SaveTeamRequest;
use App\Mail\EmailSending;
use App\Models\Membership;
use App\Models\Team;
use App\Models\User;
use App\Storage\CongregationStorage;
use App\Support\Logos\CongregationLogo;
use App\Support\Modules\ModuleAccess;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TeamController extends Controller
{
    /**
     * Display a listing of the user's teams.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('teams/Index', [
            'teams' => $user->toUserTeams(includeCurrent: true),
        ]);
    }

    /**
     * Store a newly created team.
     */
    public function store(SaveTeamRequest $request, CreateTeam $createTeam): RedirectResponse
    {
        $team = $createTeam->handle($request->user(), $request->validated('name'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Congregation created.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Show the team edit page.
     */
    public function edit(Request $request, Team $team, ModuleRegistry $modules, ModuleAccess $access): Response
    {
        $user = $request->user();

        $catalog = collect($modules->all())->map(fn ($module) => [
            'key' => $module->key(),
            'name' => $module->name(),
            'enabled' => $access->isEnabled($team, $module->key()),
        ])->values();

        return Inertia::render('teams/Edit', [
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => $team->slug,
                'isPersonal' => $team->is_personal,
                'timezone' => $team->localTimezone(),
                'logo' => CongregationLogo::forPage($team),
                'themeColor' => $team->theme_color,
            ],
            // Not 'modules': that shared prop is the sidebar's navigation.
            'congregationModules' => $catalog,
            'emailSending' => Gate::allows('update', $team) ? [
                'hasApiKey' => filled($team->mailchannels_api_key),
                'accountId' => $team->mailchannels_account_id,
                'sendingDomain' => $team->sending_domain,
                'dkimSelector' => $team->dkim_selector,
                'dailyEmailLimit' => $team->daily_email_limit,
                'checkedAt' => $team->domain_checked_at?->toISOString(),
                'records' => EmailSending::records($team),
                'problem' => EmailSending::problem($team),
                'deliveryEvents' => [
                    'connected' => EmailSending::deliveryEventsConnected($team),
                    'url' => $team->delivery_events_url,
                    'appUrl' => EmailSending::webhookUrl(),
                ],
            ] : null,
            'recordingsStorage' => Gate::allows('update', $team) ? [
                'accountId' => $team->r2_account_id,
                'jurisdiction' => $team->r2_jurisdiction,
                'bucket' => $team->r2_bucket,
                'accessKeyId' => $team->r2_access_key_id,
                'hasSecret' => filled($team->r2_secret_access_key),
                'publicUrl' => $team->public_media_url,
                'checkedAt' => $team->storage_checked_at?->toISOString(),
                'steps' => $team->storage_check['steps'] ?? [],
                'problem' => CongregationStorage::problem($team),
                'isPlatformBucket' => CongregationStorage::configured($team) && CongregationStorage::isPlatformPublicBucket($team),
                'corsRule' => json_encode(CongregationStorage::CORS_RULE, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            ] : null,
            'members' => $team->members()->get()->map(function (User $member) use ($access, $team) {
                /** @var Membership $membership */
                $membership = $member->getRelation('pivot');

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'avatar' => $member->avatar ?? null,
                    'role' => $membership->role->value,
                    'role_label' => $membership->role->label(),
                    'modules' => $access->grantsFor($team, $member),
                ];
            }),
            'invitations' => $team->invitations()
                ->whereNull('accepted_at')
                ->get()
                ->map(fn ($invitation) => [
                    'code' => $invitation->code,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'role_label' => $invitation->role->label(),
                    'created_at' => $invitation->created_at->toISOString(),
                ]),
            'permissions' => $user->toTeamPermissions($team),
            'availableRoles' => TeamRole::assignable(),
        ]);
    }

    /**
     * Update the specified team.
     */
    public function update(SaveTeamRequest $request, Team $team): RedirectResponse
    {
        Gate::authorize('update', $team);

        $team = DB::transaction(function () use ($request, $team) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();

            $team->update($request->safe()->only(['name', 'timezone']));

            return $team;
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Congregation updated.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    /**
     * Switch the user's current team.
     */
    public function switch(Request $request, Team $team): RedirectResponse
    {
        abort_unless($request->user()->belongsToTeam($team), 403);

        $request->user()->switchTeam($team);

        return back();
    }

    /**
     * Leave the specified team.
     */
    public function leave(Request $request, Team $team): RedirectResponse
    {
        Gate::authorize('leave', $team);

        $user = $request->user();

        $fallbackTeam = $user->isCurrentTeam($team)
            ? $user->fallbackTeam($team)
            : null;

        $team->memberships()
            ->where('user_id', $user->id)
            ->delete();

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You left the congregation ":name"', ['name' => $team->name])]);

        return to_route('teams.index');
    }

    /**
     * Delete the specified team.
     */
    public function destroy(DeleteTeamRequest $request, Team $team): RedirectResponse
    {
        $user = $request->user();
        $fallbackTeam = $user->isCurrentTeam($team)
            ? $user->fallbackTeam($team)
            : null;

        DB::transaction(function () use ($user, $team) {
            User::where('current_team_id', $team->id)
                ->where('id', '!=', $user->id)
                ->each(function (User $affectedUser) use ($team) {
                    $fallback = $affectedUser->fallbackTeam($team);

                    if ($fallback) {
                        $affectedUser->switchTeam($fallback);
                    }
                });

            $team->invitations()->delete();
            $team->memberships()->delete();
            $team->delete();
        });

        if ($fallbackTeam) {
            $user->switchTeam($fallbackTeam);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Congregation deleted.')]);

        return to_route('teams.index');
    }
}
