<?php

namespace App\Modules\ZoomRecordings\Actions;

use App\Models\Team;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecordingSetting;
use App\Storage\CongregationStorage;

/**
 * Points every entry in the congregation's recordings.json at its current
 * public address, after a move or a change of address. Nothing else in the
 * list changes.
 */
class RewriteManifestUrls
{
    /** @return int|null How many entries changed, or null when there is no list. */
    public function handle(Team $team, bool $dryRun = false): ?int
    {
        $disk = CongregationStorage::disk($team);
        $path = trim(ZoomRecordingSetting::forTeam($team)->r2_prefix, '/').'/recordings.json';

        if (! $disk->exists($path)) {
            return null;
        }

        $manifest = json_decode((string) $disk->get($path), true);
        $items = is_array($manifest) && is_array($manifest['recordings'] ?? null) ? $manifest['recordings'] : [];
        $recordings = ZoomRecording::query()->forTeam($team)->whereKey(collect($items)->pluck('id')->filter()->all())->get()->keyBy('id');
        $changed = 0;

        foreach ($items as $index => $item) {
            $recording = $recordings->get($item['id'] ?? null);
            if (! $recording instanceof ZoomRecording || blank($recording->hls_path)) {
                continue;
            }

            $urls = [
                'hls' => CongregationStorage::publicUrl($team, (string) $recording->hls_path),
                'mp4' => CongregationStorage::publicUrl($team, $recording->directory().'/source.mp4'),
                'poster' => CongregationStorage::publicUrl($team, $recording->directory().'/poster.jpg'),
            ];

            if (array_intersect_key($item, $urls) != $urls) {
                $items[$index] = [...$item, ...$urls];
                $changed++;
            }
        }

        if ($changed > 0 && ! $dryRun) {
            $disk->put($path, json_encode(['recordings' => $items], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), [
                'ContentType' => 'application/json',
                'CacheControl' => 'public, max-age=60',
            ]);
        }

        return $changed;
    }
}
