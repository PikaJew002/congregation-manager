<?php

namespace App\Modules\ZoomRecordings\Actions;

use App\Models\Team;
use App\Modules\ZoomRecordings\Models\ZoomRecording;

/**
 * Writes what the Recordings page searches for recordings that are not being
 * saved themselves: ones from before search, and a congregation's recordings
 * when its time zone changes, which can move a service to another date.
 */
class IndexRecordingSearch
{
    public function handle(?Team $team = null): void
    {
        ZoomRecording::query()
            ->when($team, fn ($query, Team $team) => $query->forTeam($team))
            ->with(['team' => fn ($query) => $query->withoutGlobalScopes()])
            ->eachById(function (ZoomRecording $recording) {
                // Nothing about the recording changed, so it is not "updated".
                $recording->timestamps = false;
                $recording->search_text = $recording->searchableText();
                $recording->saveQuietly();
            });
    }
}
