<?php

namespace App\Modules\ZoomRecordings\Actions;

use App\Modules\ZoomRecordings\Jobs\UpdateManifest;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Storage\CongregationStorage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Removes a recording for good: takes it off the public feed, deletes every
 * file it has in the congregation's bucket (source MP4, streams, poster), any
 * private copy left in the platform's files bucket from before recordings
 * moved to congregation storage, then the row.
 */
class DeleteRecording
{
    /** Statuses where a download or encode may still write files. */
    public const PROCESSING = ['received', 'downloading', 'downloaded', 'transcoding', 'uploading', 'uploaded'];

    public static function canDelete(ZoomRecording $recording): bool
    {
        return ! in_array($recording->status, self::PROCESSING, true);
    }

    public function handle(ZoomRecording $recording): void
    {
        if (! self::canDelete($recording)) {
            throw new RuntimeException('This recording is still processing. Delete it once it has finished or failed.');
        }

        // An upload that never finished has no files yet, only parts R2 holds
        // for the multipart upload. Aborting it frees them.
        if ($recording->status === RecordingUpload::STATUS) {
            app(RecordingUpload::class)->cancel($recording);

            return;
        }

        $directory = $recording->directory();
        if (! str_ends_with($directory, '/'.$recording->folder())) {
            throw new RuntimeException('Refusing to delete an unexpected folder: '.$directory);
        }

        if (filled($recording->hls_path) && ! $recording->isArchived()) {
            $recording->update(['archived_at' => now()]);
            (new UpdateManifest($recording->id))->handle();
        }

        CongregationStorage::disk($recording->team)->deleteDirectory($directory);
        Storage::disk('files')->deleteDirectory($directory);

        $recording->delete();
    }
}
