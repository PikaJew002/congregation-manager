<?php

namespace App\Modules\ZoomRecordings\Actions;

use App\Modules\ZoomRecordings\Jobs\UpdateManifest;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use RuntimeException;
use Throwable;

/**
 * Puts a finished recording on the congregation's website. Shared by the web
 * app and the MCP tool. Publishing a published recording changes nothing.
 */
class PublishRecording
{
    /** Why the recording cannot be published, or null when it can. */
    public static function problem(ZoomRecording $recording): ?string
    {
        return match (true) {
            $recording->isArchived() => 'This recording is archived. Restore it before publishing.',
            ! $recording->isFinished() => 'This recording has not finished processing yet.',
            default => null,
        };
    }

    public function handle(ZoomRecording $recording): void
    {
        if (($problem = self::problem($recording)) !== null) {
            throw new RuntimeException($problem);
        }

        if ($recording->isPublished()) {
            return;
        }

        $recording->update(['published_at' => now()]);

        try {
            (new UpdateManifest($recording->id))->handle();
        } catch (Throwable $exception) {
            // The website list was not written, so it is not published.
            $recording->update(['published_at' => null]);

            throw $exception;
        }
    }
}
