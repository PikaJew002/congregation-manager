<?php

namespace App\Modules\ZoomRecordings\Jobs;

use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecordingSetting;
use App\Modules\ZoomRecordings\Notifications\RecordingReady;
use App\Storage\CongregationStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Notification;

/**
 * The last step for every recording, and rerun when its details change: puts
 * a published recording in the website's recordings.json, or takes an
 * archived one out. The first time an unpublished recording gets here, the
 * congregation's admins are emailed that it is ready.
 */
class UpdateManifest implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $recordingId)
    {
        $this->onConnection('database-media');
    }

    public function handle(): void
    {
        $recording = ZoomRecording::query()->with('team')->findOrFail($this->recordingId);
        $firstFinish = ! in_array($recording->status, ZoomRecording::FINISHED, true);

        // An unpublished recording was never on the website, so there is
        // nothing to add or take off.
        if ($recording->isPublished()) {
            $this->writeManifest($recording);
        }

        $recording->update(['status' => 'completed']);
        $recording->note($recording->isPublished() ? 'Updated recordings manifest.' : 'Not published yet, so the website list was left alone.');

        if ($firstFinish && ! $recording->isPublished() && ! $recording->isArchived()) {
            // The recording is finished either way; a mail problem must not fail it.
            rescue(fn () => Notification::send($recording->team->privilegedMembers(), new RecordingReady($recording)));
        }
    }

    private function writeManifest(ZoomRecording $recording): void
    {
        $settings = ZoomRecordingSetting::forTeam($recording->team);
        $prefix = trim($settings->r2_prefix, '/');
        $team = $recording->team;
        $disk = CongregationStorage::disk($team);
        $path = $prefix.'/recordings.json';
        $existing = $disk->exists($path) ? json_decode((string) $disk->get($path), true) : null;
        $recordings = is_array($existing) && is_array($existing['recordings'] ?? null) ? $existing['recordings'] : [];
        $items = collect($recordings)->reject(fn ($item) => ($item['id'] ?? null) === $recording->id)->values();

        if (! $recording->isArchived()) {
            $items->prepend([
                'id' => $recording->id,
                'title' => $recording->title,
                'date' => $recording->localDate()?->toDateString(),
                'service' => $recording->serviceLabel(),
                'service_title' => $recording->serviceTitle(),
                'speaker' => $recording->speaker ?: null,
                'torah_portion' => $recording->torah_portion ?: null,
                'duration' => $recording->duration_minutes,
                'hls' => CongregationStorage::publicUrl($team, (string) $recording->hls_path),
                'mp4' => CongregationStorage::publicUrl($team, $recording->directory().'/source.mp4'),
                'poster' => CongregationStorage::publicUrl($team, $recording->directory().'/poster.jpg'),
            ]);
        }

        // Newest recording date first, so editing an older recording does not
        // move it to the top. Same date: the later recording (higher id) first.
        // Undated entries go last.
        $items = $items->sort(fn (array $a, array $b) => [$b['date'] ?? '', $b['id'] ?? 0] <=> [$a['date'] ?? '', $a['id'] ?? 0])->values();

        $disk->put($path, json_encode(['recordings' => $items->all()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), [
            'ContentType' => 'application/json',
            'CacheControl' => 'public, max-age=60',
        ]);
    }
}
