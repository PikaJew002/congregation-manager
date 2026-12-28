<?php

namespace App\Modules\ZoomRecordings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\ZoomRecordings\Actions\PublishRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Where the "ready to publish" email leads: watch the recording, then publish
 * it with a button.
 */
class PublishRecordingController extends Controller
{
    public function show(Team $current_team, ZoomRecording $recording): Response
    {
        abort_unless($recording->team_id === $current_team->id, 404);

        return Inertia::render('zoom-recordings/Review', [
            'recording' => $recording->forPlayer() + ['id' => $recording->id],
            'published' => $recording->isPublished() && ! $recording->isArchived(),
            'problem' => PublishRecording::problem($recording),
            'previewUrl' => $recording->previewUrl(),
        ]);
    }

    public function store(Team $current_team, ZoomRecording $recording, PublishRecording $publish): RedirectResponse
    {
        abort_unless($recording->team_id === $current_team->id, 404);

        if (($problem = PublishRecording::problem($recording)) !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __($problem)]);

            return back();
        }

        try {
            $publish->handle($recording);
        } catch (Throwable $exception) {
            report($exception);
            Inertia::flash('toast', ['type' => 'error', 'message' => __('The website list could not be updated, so the recording was not published. Try again.')]);

            return back();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Recording published.')]);

        return back();
    }
}
