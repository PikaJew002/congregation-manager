<?php

namespace App\Modules\ZoomRecordings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\ZoomRecordings\Actions\DeleteRecording;
use App\Modules\ZoomRecordings\Actions\DispatchRecordingPipeline;
use App\Modules\ZoomRecordings\Actions\UpdateRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecordingSetting;
use App\Storage\CongregationStorage;
use App\Support\Lists\ListPage;
use App\Support\Lists\ListSearch;
use App\Support\Lists\ListSort;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ZoomRecordingController extends Controller
{
    public function index(Request $request, Team $current_team): Response
    {
        $recordings = fn () => ZoomRecording::query()->forTeam($current_team);
        $search = ListSearch::fromRequest($request);
        $found = fn () => $search->apply($recordings());
        $archived = $request->query('view') === 'archived';

        // On the current list, recordings without a publish date are waiting
        // for someone, so they come before the published ones.
        $sort = $archived
            ? ListSort::fromRequest($request, ['archived_at' => 'last', 'recorded_at' => 'last', 'published_at' => 'last', 'created_at' => 'last'], '-archived_at')
            : ListSort::fromRequest($request, ['recorded_at' => 'last', 'published_at' => 'first', 'created_at' => 'last'], '-recorded_at');

        return Inertia::render('zoom-recordings/Index', [
            'recordings' => fn () => ListPage::of($sort->apply(
                $found()->with('team')->whereNull('archived_at', not: $archived),
            ))->through(fn (ZoomRecording $recording) => [
                ...$recording->withoutRelations()->toArray(),
                'preview_url' => $recording->previewUrl(),
            ]),
            'view' => $archived ? 'archived' : 'current',
            'sort' => $sort->value(),
            'search' => $search->value(),
            'counts' => fn () => [
                'current' => $found()->whereNull('archived_at')->count(),
                'archived' => $found()->whereNotNull('archived_at')->count(),
            ],
            'anyProcessing' => fn () => $recordings()->whereNotIn('status', [...ZoomRecording::FINISHED, 'failed'])->exists(),
            'publicBaseUrl' => $current_team->public_media_url,
            'timezone' => $current_team->localTimezone(),
            'defaultService' => ZoomRecording::DEFAULT_SERVICE,
            'uploadProblem' => CongregationStorage::uploadProblem($current_team),
            'storageSettingsUrl' => route('teams.edit', $current_team->slug),
        ]);
    }

    public function update(Request $request, Team $current_team, ZoomRecording $recording, UpdateRecording $updater): RedirectResponse
    {
        abort_unless($recording->team_id === $current_team->id, 404);
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'service' => ['nullable', 'string', 'max:255'],
            'speaker' => ['nullable', 'string', 'max:255'],
            'torah_portion' => ['nullable', 'string', 'max:255'],
            'archived' => ['required', 'boolean'],
        ]);
        $data['archived'] = (bool) $data['archived'];
        $updater->handle($recording, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Recording updated.')]);

        return back();
    }

    public function destroy(Team $current_team, ZoomRecording $recording, DeleteRecording $delete): RedirectResponse
    {
        abort_unless($recording->team_id === $current_team->id, 404);

        if (! DeleteRecording::canDelete($recording)) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('This recording is still processing. Delete it once it has finished or failed.')]);

            return back();
        }

        $delete->handle($recording);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Recording deleted.')]);

        return back();
    }

    public function retry(Team $current_team, ZoomRecording $recording, DispatchRecordingPipeline $pipeline): RedirectResponse
    {
        abort_unless($recording->team_id === $current_team->id, 404);
        abort_unless($recording->status === 'failed', 422);

        $pipeline->handle($recording, $recording->failed_step);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Retry queued.')]);

        return back();
    }

    public function settings(Team $current_team): Response
    {
        $settings = ZoomRecordingSetting::forTeam($current_team);

        return Inertia::render('zoom-recordings/Settings', [
            'settings' => [
                'r2_prefix' => $settings->r2_prefix,
                'public_media_url' => $current_team->public_media_url,
                'storage_problem' => CongregationStorage::problem($current_team),
                'storage_settings_url' => route('teams.edit', $current_team->slug),
                'preferred_recording_type' => $settings->preferred_recording_type,
                'has_webhook_secret' => filled($settings->webhook_secret),
                'webhook_url' => route('zoom-recordings.webhook', $current_team->uuid),
            ],
        ]);
    }

    public function updateSettings(Request $request, Team $current_team): RedirectResponse
    {
        $data = $request->validate([
            'webhook_secret' => ['nullable', 'string'],
            'clear_webhook_secret' => ['sometimes', 'boolean'],
            'r2_prefix' => ['required', 'string', 'max:255'],
            'preferred_recording_type' => ['required', 'string', 'max:255'],
        ]);

        $settings = ZoomRecordingSetting::forTeam($current_team);

        if ($data['clear_webhook_secret'] ?? false) {
            $data['webhook_secret'] = null;
        } elseif (blank($data['webhook_secret'] ?? null)) {
            unset($data['webhook_secret']);
        }

        unset($data['clear_webhook_secret']);
        $settings->update($data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Recording settings saved.')]);

        return back();
    }
}
