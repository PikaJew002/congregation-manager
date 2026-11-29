<?php

namespace App\Modules\ZoomRecordings\Console;

use App\Modules\ZoomRecordings\Console\Concerns\FindsTeam;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecordingSetting;
use App\Storage\CongregationStorage;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * After a move, deletes what the platform still holds of a congregation's
 * recordings: the private MP4 copies in the files bucket, and, when the
 * congregation moved to a different bucket, its files in the old public one.
 *
 * Nothing is deleted unless the congregation's bucket has the same file at the
 * same size. When the congregation adopted the old public bucket, that bucket
 * is never touched: its files are the congregation's live recordings.
 */
class CleanupPlatformStorageCommand extends Command
{
    use FindsTeam;

    protected $signature = 'zoom-recordings:cleanup-platform-storage
        {team : The congregation\'s slug or id}
        {--dry-run : Show what would be deleted without deleting}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete platform copies of a congregation\'s recordings once they are in its own bucket.';

    public function handle(): int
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
        $samePublicBucket = CongregationStorage::isPlatformPublicBucket($team);
        $platform = config('filesystems.disks.r2-public');
        $touchPublic = ! $samePublicBucket && is_array($platform) && filled($platform['bucket'] ?? null);

        if ($samePublicBucket) {
            $this->components->info('This congregation uses the platform\'s former public bucket as its own. Its files there are live and will not be touched; only private copies are deleted.');
        }

        if (! $dryRun && ! $this->option('force') && ! $this->confirm('Delete the platform copies of '.$team->name.'\'s recordings?')) {
            return self::FAILURE;
        }

        $target = CongregationStorage::disk($team);
        $private = Storage::disk('files');
        $public = $touchPublic ? Storage::disk('r2-public') : null;
        $deleted = 0;
        $kept = 0;

        foreach (ZoomRecording::query()->forTeam($team)->with('team')->orderBy('id')->get() as $recording) {
            $directory = $recording->directory();

            foreach ($private->allFiles($directory) as $path) {
                $this->deleteIfCopied($private, $target, $path, $dryRun, 'files') ? $deleted++ : $kept++;
            }

            if ($public !== null) {
                foreach ($public->allFiles($directory) as $path) {
                    $this->deleteIfCopied($public, $target, $path, $dryRun, 'r2-public') ? $deleted++ : $kept++;
                }
            }
        }

        // The old website list, unless another congregation shares the folder.
        if ($public !== null) {
            $prefix = trim(ZoomRecordingSetting::forTeam($team)->r2_prefix, '/');
            $shared = ZoomRecordingSetting::query()->where('team_id', '!=', $team->id)->get()
                ->contains(fn (ZoomRecordingSetting $settings) => trim($settings->r2_prefix, '/') === $prefix);

            if (! $shared) {
                $this->deleteIfCopied($public, $target, $prefix.'/recordings.json', $dryRun, 'r2-public', checkSize: false) ? $deleted++ : $kept++;
            }
        }

        $this->components->info(sprintf('%s %d file(s). Kept %d that are not in the congregation\'s bucket yet.', $dryRun ? 'Would delete' : 'Deleted', $deleted, $kept));

        return $kept > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** @return bool True when deleted (or would be), false when kept. */
    private function deleteIfCopied(Filesystem $from, Filesystem $target, string $path, bool $dryRun, string $label, bool $checkSize = true): bool
    {
        if (! $from->exists($path)) {
            return true;
        }

        if (! $target->exists($path) || ($checkSize && $target->size($path) !== $from->size($path))) {
            $this->components->warn("Kept {$label}:{$path}: not in the congregation's bucket at the same size. Run the move command first.");

            return false;
        }

        if (! $dryRun) {
            $from->delete($path);
        }

        return true;
    }
}
