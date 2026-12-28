<?php

namespace App\Modules\ZoomRecordings\Actions;

use App\Models\Team;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Storage\CongregationStorage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * An MP4 uploaded from the browser, for when Zoom's webhook is not sending a
 * recording. The browser sends the file straight to the congregation's bucket
 * in parts, over URLs Laravel presigns one part at a time, so a 2 GB file
 * never passes through the app. Once the parts are in, the recording joins
 * the normal pipeline at the encode step.
 */
class RecordingUpload
{
    /** R2 allows up to 10,000 parts of at least 5 MiB. 16 MiB keeps requests few. */
    public const MIN_PART_SIZE = 16 * 1024 * 1024;

    public const MAX_PARTS = 10000;

    public const MAX_BYTES = 20 * 1024 * 1024 * 1024;

    /** How long a presigned part URL works. A slow connection still finishes a part. */
    public const URL_TTL_MINUTES = 120;

    /** An upload with no progress for this long is abandoned and cleaned up. */
    public const STALE_HOURS = 24;

    public const STATUS = 'receiving';

    public function __construct(private DispatchRecordingPipeline $pipeline) {}

    public static function partSize(int $bytes): int
    {
        $mib = 1024 * 1024;

        return max(self::MIN_PART_SIZE, (int) ceil($bytes / self::MAX_PARTS / $mib) * $mib);
    }

    /**
     * Create the recording and start a multipart upload for its source MP4.
     *
     * @param  array{title: string, service?: string|null, recorded_at: string, bytes: int}  $data
     */
    public function start(Team $team, array $data): ZoomRecording
    {
        $recordedAt = CarbonImmutable::parse($data['recorded_at'], $team->localTimezone())->utc();

        $recording = ZoomRecording::query()->create([
            'team_id' => $team->id,
            'meeting_uuid' => 'upload-'.Str::uuid(),
            'title' => $data['title'],
            'service' => filled($data['service'] ?? null) ? $data['service'] : null,
            'recorded_at' => $recordedAt,
            'status' => self::STATUS,
            'public_token' => ZoomRecording::newPublicToken(),
        ]);

        $key = $recording->directory().'/source.mp4';
        $bytes = (int) $data['bytes'];
        $partSize = self::partSize($bytes);

        try {
            $result = CongregationStorage::s3($team)->createMultipartUpload([
                'Bucket' => (string) $team->r2_bucket,
                'Key' => $key,
                'ContentType' => 'video/mp4',
            ]);
        } catch (Throwable $exception) {
            $recording->delete();

            throw new RuntimeException('The bucket refused the upload: '.$exception->getMessage(), previous: $exception);
        }

        $recording->update(['upload' => [
            'id' => (string) $result['UploadId'],
            'key' => $key,
            'bytes' => $bytes,
            'part_size' => $partSize,
            'parts' => (int) ceil($bytes / $partSize),
        ]]);
        $recording->note('Upload started from the browser ('.number_format($bytes / 1048576, 1).' MB).');

        return $recording;
    }

    /**
     * Presigned URLs for the browser to PUT these parts to.
     *
     * @param  list<int>  $partNumbers
     * @return array<int, string>
     */
    public function partUrls(ZoomRecording $recording, array $partNumbers): array
    {
        $upload = $this->upload($recording);
        $client = CongregationStorage::s3($recording->team);
        $urls = [];

        foreach ($partNumbers as $number) {
            if ($number < 1 || $number > $upload['parts']) {
                throw new RuntimeException("Part {$number} is outside this upload.");
            }

            $urls[$number] = (string) $client->createPresignedRequest($client->getCommand('UploadPart', [
                'Bucket' => (string) $recording->team->r2_bucket,
                'Key' => $upload['key'],
                'UploadId' => $upload['id'],
                'PartNumber' => $number,
            ]), '+'.self::URL_TTL_MINUTES.' minutes')->getUri();
        }

        // Progress: a fresh timestamp keeps the upload from looking abandoned.
        $recording->touch();

        return $urls;
    }

    /**
     * Join the parts, make sure the file is whole, and start processing.
     *
     * @param  list<array{number: int, etag: string}>  $parts
     */
    public function complete(ZoomRecording $recording, array $parts): void
    {
        $upload = $this->upload($recording);
        $team = $recording->team;
        $client = CongregationStorage::s3($team);

        $numbers = array_map(fn (array $part) => (int) $part['number'], $parts);
        sort($numbers);
        if ($numbers !== range(1, $upload['parts'])) {
            throw new RuntimeException('The upload is missing parts. Expected '.$upload['parts'].', got '.count($parts).'.');
        }

        usort($parts, fn (array $a, array $b) => $a['number'] <=> $b['number']);

        $client->completeMultipartUpload([
            'Bucket' => (string) $team->r2_bucket,
            'Key' => $upload['key'],
            'UploadId' => $upload['id'],
            'MultipartUpload' => ['Parts' => array_map(
                fn (array $part) => ['PartNumber' => (int) $part['number'], 'ETag' => $part['etag']],
                $parts,
            )],
        ]);

        $size = (int) $client->headObject(['Bucket' => (string) $team->r2_bucket, 'Key' => $upload['key']])['ContentLength'];
        if ($size !== $upload['bytes']) {
            throw new RuntimeException("The uploaded file is {$size} bytes, but the browser sent {$upload['bytes']}.");
        }

        $recording->update([
            'upload' => null,
            'source_path' => $upload['key'],
            'status' => 'downloaded',
            'failed_step' => null,
            'error' => null,
        ]);
        $recording->note('Upload finished.');

        // 'transcode' skips the Zoom download: the media worker's download step
        // finds the MP4 already in the bucket, and the queue goes straight to
        // encoding.
        $this->pipeline->handle($recording, 'transcode');
    }

    /** Stop an upload and forget the recording. */
    public function cancel(ZoomRecording $recording): void
    {
        $this->abort($recording);
        $recording->delete();
    }

    /**
     * Uploads with no progress for a day: abort them so R2 frees the parts,
     * and mark the recording failed so it can be deleted.
     */
    public function abandonStale(): int
    {
        $stale = ZoomRecording::query()
            ->with('team')
            ->where('status', self::STATUS)
            ->where('updated_at', '<', now()->subHours(self::STALE_HOURS))
            ->get();

        foreach ($stale as $recording) {
            $this->abort($recording);
            $recording->update([
                'upload' => null,
                'status' => 'failed',
                'failed_step' => 'upload',
                'error' => 'The upload did not finish. Delete this recording and upload the file again.',
            ]);
        }

        return $stale->count();
    }

    private function abort(ZoomRecording $recording): void
    {
        $upload = $recording->upload;
        if (! is_array($upload)) {
            return;
        }

        try {
            CongregationStorage::s3($recording->team)->abortMultipartUpload([
                'Bucket' => (string) $recording->team->r2_bucket,
                'Key' => $upload['key'],
                'UploadId' => $upload['id'],
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * @return array{id: string, key: string, bytes: int, part_size: int, parts: int}
     */
    private function upload(ZoomRecording $recording): array
    {
        if ($recording->status !== self::STATUS || ! is_array($recording->upload)) {
            throw new RuntimeException('This recording is not waiting for an upload.');
        }

        return $recording->upload;
    }
}
