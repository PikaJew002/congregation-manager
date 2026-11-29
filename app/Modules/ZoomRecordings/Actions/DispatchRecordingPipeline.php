<?php

namespace App\Modules\ZoomRecordings\Actions;

use App\Modules\ZoomRecordings\Jobs\DownloadRecording;
use App\Modules\ZoomRecordings\Jobs\TranscodeAndUpload;
use App\Modules\ZoomRecordings\Jobs\UpdateManifest;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Storage\CongregationStorage;
use Illuminate\Support\Facades\Bus;

class DispatchRecordingPipeline
{
    public function __construct(private MediaWorker $mediaWorker) {}

    public function handle(ZoomRecording $recording, ?string $fromStep = null): void
    {
        // No congregation bucket, no processing: there is nowhere to put the
        // files, and recordings never fall back to a platform bucket.
        $problem = CongregationStorage::problem($recording->team);
        if ($problem !== null) {
            $step = $fromStep ?? 'download';
            $recording->update(['status' => 'failed', 'failed_step' => $step, 'media_step' => null, 'error' => $problem]);
            $recording->note("Not processed: {$problem}");

            return;
        }

        if (MediaWorker::enabled()) {
            $this->mediaWorker->start($recording, $fromStep);

            return;
        }

        $jobs = [
            'download' => new DownloadRecording($recording->id),
            'transcode' => new TranscodeAndUpload($recording->id),
            'manifest' => new UpdateManifest($recording->id),
        ];

        $order = array_keys($jobs);
        $start = array_search($fromStep ?? 'download', $order, true);
        $start = $start === false ? 0 : $start;

        Bus::chain(array_values(array_slice($jobs, $start)))
            ->onConnection('database-media')
            ->dispatch();
    }
}
