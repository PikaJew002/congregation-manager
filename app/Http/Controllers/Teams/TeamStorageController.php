<?php

namespace App\Http\Controllers\Teams;

use App\Http\Controllers\Controller;
use App\Http\Requests\Teams\UpdateTeamStorageRequest;
use App\Models\Team;
use App\Storage\CongregationStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The congregation's own R2 bucket, where its recordings go and its website
 * plays them from.
 */
class TeamStorageController extends Controller
{
    public function update(UpdateTeamStorageRequest $request, Team $team): RedirectResponse
    {
        $data = $request->validated();

        $secret = match (true) {
            (bool) ($data['clear_r2_secret_access_key'] ?? false) => null,
            filled($data['r2_secret_access_key'] ?? null) => trim($data['r2_secret_access_key']),
            default => $team->r2_secret_access_key,
        };

        $team->forceFill([
            'r2_account_id' => $data['r2_account_id'] ?? null,
            'r2_jurisdiction' => $data['r2_jurisdiction'],
            'r2_bucket' => $data['r2_bucket'] ?? null,
            'r2_access_key_id' => $data['r2_access_key_id'] ?? null,
            'r2_secret_access_key' => $secret,
            'public_media_url' => $data['public_media_url'] ?? null,
        ]);

        // A check belongs to one account, bucket, key and address.
        if ($team->isDirty(['r2_account_id', 'r2_jurisdiction', 'r2_bucket', 'r2_access_key_id', 'r2_secret_access_key', 'public_media_url'])) {
            $team->storage_check = null;
            $team->storage_checked_at = null;
        }

        $team->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => CongregationStorage::configured($team)
            ? __('Recordings storage saved. Check it to start using it.')
            : __('Recordings storage saved.')]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }

    public function check(Team $team): RedirectResponse
    {
        Gate::authorize('update', $team);

        if (! CongregationStorage::configured($team)) {
            throw ValidationException::withMessages([
                'storage_check' => __('Fill in every field, including the secret access key, then check.'),
            ]);
        }

        CongregationStorage::check($team, force: true);

        $problem = CongregationStorage::problem($team->refresh());

        Inertia::flash('toast', $problem === null
            ? ['type' => 'success', 'message' => __('Everything passes. Recordings will go to this bucket.')]
            : ['type' => 'error', 'message' => $problem]);

        return to_route('teams.edit', ['team' => $team->slug]);
    }
}
