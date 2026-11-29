<?php

namespace App\Modules\ZoomRecordings\Console;

use App\Modules\ZoomRecordings\Actions\RewriteManifestUrls;
use App\Modules\ZoomRecordings\Console\Concerns\FindsTeam;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecordingSetting;
use App\Storage\CongregationStorage;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Copies a congregation's recordings from the platform's old public bucket
 * (the r2-public disk) into the congregation's own bucket. Deletes nothing.
 *
 * When the congregation adopted the old bucket as its own, there is nothing
 * to copy: it only points recordings.json at the congregation's address.
 */
class MoveToCongregationStorageCommand extends Command
{
    use FindsTeam;

    protected $signature = 'zoom-recordings:move-to-congregation-storage
        {team : The congregation\'s slug or id}
        {--dry-run : Show what would be copied without copying}';

    protected $description = 'Copy a congregation\'s recordings from the platform public bucket into its own bucket.';

    public function handle(RewriteManifestUrls $rewrite): int
    {
        $team = $this->team();
        if ($team === null) {
            return self::FAILURE;
        }

        if (($problem = CongregationStorage::problem($team)) !== null) {
            $this->components->error($problem);

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (CongregationStorage::isPlatformPublicBucket($team)) {
            $this->components->info('This congregation already uses the platform\'s public bucket; nothing to copy.');
            $changed = $rewrite->handle($team, $dryRun);
            $this->components->info(match (true) {
                $changed === null => 'There is no recordings.json yet.',
                $changed === 0 => 'recordings.json already uses '.$team->public_media_url.'.',
                default => ($dryRun ? 'Would point ' : 'Pointed ').$changed.' entr'.($changed === 1 ? 'y' : 'ies').' in recordings.json at '.$team->public_media_url.'.',
            });

            return self::SUCCESS;
        }

        $platform = config('filesystems.disks.r2-public');
        if (! is_array($platform) || blank($platform['bucket'] ?? null)) {
            $this->components->error('The platform public bucket (R2_BUCKET) is not configured, so there is nothing to copy from.');

            return self::FAILURE;
        }

        $source = Storage::disk('r2-public');
        $private = Storage::disk('files');
        $target = CongregationStorage::disk($team);
        $copied = 0;
        $skipped = 0;

        $recordings = ZoomRecording::query()->forTeam($team)->with('team')->orderBy('id')->get();

        foreach ($recordings as $recording) {
            $directory = $recording->directory();
            $files = $source->allFiles($directory);

            // Recordings processed before the public copy existed keep their
            // only MP4 in the private bucket.
            $mp4 = $directory.'/source.mp4';
            $mp4Source = in_array($mp4, $files, true) ? $source : ($private->exists($mp4) ? $private : null);
            $files = array_values(array_diff($files, [$mp4]));

            foreach ($files as $path) {
                $this->copy($source, $target, $path, $dryRun) ? $copied++ : $skipped++;
            }
            if ($mp4Source !== null) {
                $this->copy($mp4Source, $target, $mp4, $dryRun) ? $copied++ : $skipped++;
            }

            $this->line(sprintf('#%d %s: %d file(s)', $recording->id, $recording->serviceTitle(), count($files) + ($mp4Source ? 1 : 0)));
        }

        $manifest = trim(ZoomRecordingSetting::forTeam($team)->r2_prefix, '/').'/recordings.json';
        if ($source->exists($manifest) && ! $target->exists($manifest)) {
            $dryRun || $target->put($manifest, (string) $source->get($manifest), ['ContentType' => 'application/json', 'CacheControl' => 'public, max-age=60']);
        }
        if (! $dryRun) {
            $rewrite->handle($team);
        }

        $this->components->info(sprintf('%s %d file(s), skipped %d already there. Nothing was deleted.', $dryRun ? 'Would copy' : 'Copied', $copied, $skipped));
        $this->components->info('Point the website at '.CongregationStorage::publicUrl($team, $manifest).', check playback, then run zoom-recordings:cleanup-platform-storage '.$team->slug.'.');

        return self::SUCCESS;
    }

    /** @return bool True when copied (or would be), false when already there. */
    private function copy(Filesystem $from, Filesystem $to, string $path, bool $dryRun): bool
    {
        if ($to->exists($path) && $to->size($path) === $from->size($path)) {
            return false;
        }

        if ($dryRun) {
            return true;
        }

        $stream = $from->readStream($path);
        try {
            $to->writeStream($path, $stream, array_filter([
                'ContentType' => $from->mimeType($path) ?: null,
                'CacheControl' => self::cacheControl($path),
            ]));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return true;
    }

    /** Same caching as when the files were first written. */
    private static function cacheControl(string $path): ?string
    {
        return match (true) {
            str_ends_with($path, '.m3u8'), str_ends_with($path, '.json') => 'public, max-age=60',
            str_ends_with($path, '.mp4') => null,
            default => 'public, max-age=31536000',
        };
    }
}
