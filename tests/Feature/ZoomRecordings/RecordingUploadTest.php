<?php

namespace Tests\Feature\ZoomRecordings;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\ZoomRecordings\Actions\DeleteRecording;
use App\Modules\ZoomRecordings\Actions\RecordingUpload;
use App\Modules\ZoomRecordings\Jobs\TranscodeAndUpload;
use App\Modules\ZoomRecordings\Jobs\UpdateManifest;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Storage\CongregationStorage;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RecordingUploadTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    /** @var list<array{name: string, args: array<string, mixed>}> */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Http::fake();
        config(['services.media_worker.url' => null]);

        $this->owner = User::factory()->create();
        $this->team = Team::factory()->withRecordingsStorage()->create(['timezone' => 'America/New_York']);
        $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->owner->switchTeam($this->team);
    }

    protected function tearDown(): void
    {
        CongregationStorage::fakeS3(null);
        parent::tearDown();
    }

    public function test_starting_an_upload_creates_the_recording_and_a_multipart_upload(): void
    {
        $this->s3([new Result(['UploadId' => 'up-1'])]);

        $response = $this->start(['bytes' => 40 * 1048576 + 5])->assertCreated();

        $recording = ZoomRecording::query()->findOrFail($response->json('recording_id'));
        $this->assertSame(RecordingUpload::STATUS, $recording->status);
        $this->assertSame('Shabbat Morning Service', $recording->title);
        $this->assertSame('2026-11-21 15:30:00', $recording->recorded_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertStringStartsWith('upload-', $recording->meeting_uuid);
        $this->assertSame(['id' => 'up-1', 'key' => 'recordings/'.$recording->id.'-'.$recording->public_token.'/source.mp4', 'bytes' => 40 * 1048576 + 5, 'part_size' => 16 * 1048576, 'parts' => 3], $recording->upload);
        $response->assertJson(['part_size' => 16 * 1048576, 'parts' => 3]);
        $this->assertSame('CreateMultipartUpload', $this->commands[0]['name']);
        $this->assertSame($recording->upload['key'], $this->commands[0]['args']['Key']);
        $this->assertArrayNotHasKey('upload', $recording->toArray());
    }

    public function test_very_large_files_get_bigger_parts_to_stay_under_ten_thousand(): void
    {
        $this->assertSame(16 * 1048576, RecordingUpload::partSize(2 * 1024 ** 3));
        $parts = RecordingUpload::partSize(RecordingUpload::MAX_BYTES);
        $this->assertLessThanOrEqual(RecordingUpload::MAX_PARTS, (int) ceil(RecordingUpload::MAX_BYTES / $parts));
    }

    public function test_uploads_wait_until_the_bucket_allows_them(): void
    {
        $steps = $this->team->storage_check['steps'];
        $steps[4]['passed'] = false;
        $this->team->forceFill(['storage_check' => ['passed' => true, 'steps' => $steps]])->save();

        $this->start()->assertUnprocessable()->assertJsonFragment(['message' => CongregationStorage::uploadProblem($this->team->fresh())]);
        $this->assertSame(0, ZoomRecording::query()->count());
    }

    public function test_only_mp4_files_are_accepted(): void
    {
        $this->start(['filename' => 'service.mov'])->assertUnprocessable()->assertJsonValidationErrors('filename');
    }

    public function test_part_urls_are_presigned_for_this_upload_only(): void
    {
        $recording = $this->receiving(parts: 3);
        CongregationStorage::fakeS3(new MockHandler);

        $urls = $this->actingAs($this->owner)
            ->postJson(route('zoom-recordings.uploads.parts', [$this->team->slug, $recording]), ['parts' => [1, 3]])
            ->assertOk()
            ->json('urls');

        $this->assertSame(['1', '3'], array_map('strval', array_keys($urls)));
        $this->assertStringContainsString('/shul-media/recordings/'.$recording->id.'/source.mp4', $urls[3]);
        $this->assertStringContainsString('partNumber=3', $urls[3]);
        $this->assertStringContainsString('uploadId=up-1', $urls[3]);
        $this->assertStringContainsString('X-Amz-Signature=', $urls[3]);

        $this->actingAs($this->owner)
            ->postJson(route('zoom-recordings.uploads.parts', [$this->team->slug, $recording]), ['parts' => [4]])
            ->assertUnprocessable();
    }

    public function test_completing_joins_the_parts_and_starts_encoding(): void
    {
        $recording = $this->receiving(parts: 2, bytes: 20 * 1048576);
        $this->s3([new Result([]), new Result(['ContentLength' => 20 * 1048576])]);

        $this->actingAs($this->owner)
            ->postJson(route('zoom-recordings.uploads.complete', [$this->team->slug, $recording]), ['parts' => [
                ['number' => 2, 'etag' => '"b"'],
                ['number' => 1, 'etag' => '"a"'],
            ]])
            ->assertOk();

        $this->assertSame(['CompleteMultipartUpload', 'HeadObject'], array_column($this->commands, 'name'));
        $this->assertSame([['PartNumber' => 1, 'ETag' => '"a"'], ['PartNumber' => 2, 'ETag' => '"b"']], $this->commands[0]['args']['MultipartUpload']['Parts']);
        $recording->refresh();
        $this->assertSame('downloaded', $recording->status);
        $this->assertNull($recording->upload);
        $this->assertSame('recordings/'.$recording->id.'/source.mp4', $recording->source_path);
        Bus::assertChained([TranscodeAndUpload::class, UpdateManifest::class]);
    }

    public function test_completing_with_missing_parts_or_the_wrong_size_is_refused(): void
    {
        $recording = $this->receiving(parts: 2, bytes: 20 * 1048576);

        $this->actingAs($this->owner)
            ->postJson(route('zoom-recordings.uploads.complete', [$this->team->slug, $recording]), ['parts' => [['number' => 1, 'etag' => '"a"']]])
            ->assertUnprocessable()
            ->assertJsonFragment(['message' => 'The upload is missing parts. Expected 2, got 1.']);

        $this->s3([new Result([]), new Result(['ContentLength' => 5])]);
        $this->actingAs($this->owner)
            ->postJson(route('zoom-recordings.uploads.complete', [$this->team->slug, $recording]), ['parts' => [['number' => 1, 'etag' => '"a"'], ['number' => 2, 'etag' => '"b"']]])
            ->assertUnprocessable();

        $this->assertSame(RecordingUpload::STATUS, $recording->fresh()->status);
        Bus::assertNothingDispatched();
    }

    public function test_cancelling_aborts_the_upload_and_drops_the_recording(): void
    {
        $recording = $this->receiving();
        $this->s3([new Result([])]);

        $this->actingAs($this->owner)
            ->deleteJson(route('zoom-recordings.uploads.destroy', [$this->team->slug, $recording]))
            ->assertOk();

        $this->assertSame('AbortMultipartUpload', $this->commands[0]['name']);
        $this->assertSame('up-1', $this->commands[0]['args']['UploadId']);
        $this->assertNull($recording->fresh());
    }

    public function test_deleting_a_stopped_upload_cancels_it(): void
    {
        $recording = $this->receiving();
        $this->s3([new Result([])]);

        $this->assertTrue(DeleteRecording::canDelete($recording));
        app(DeleteRecording::class)->handle($recording);

        $this->assertSame('AbortMultipartUpload', $this->commands[0]['name']);
        $this->assertNull($recording->fresh());
    }

    public function test_another_congregation_cannot_touch_an_upload(): void
    {
        $recording = $this->receiving();
        $other = User::factory()->create();
        $otherTeam = Team::factory()->withRecordingsStorage()->create();
        $otherTeam->members()->attach($other, ['role' => TeamRole::Owner->value]);
        $other->switchTeam($otherTeam);

        $this->actingAs($other)
            ->postJson(route('zoom-recordings.uploads.parts', [$otherTeam->slug, $recording]), ['parts' => [1]])
            ->assertNotFound();
    }

    public function test_abandoned_uploads_are_aborted_and_marked_failed(): void
    {
        $stale = $this->receiving();
        ZoomRecording::query()->whereKey($stale->id)->update(['updated_at' => now()->subHours(RecordingUpload::STALE_HOURS + 1)]);
        $fresh = $this->receiving();
        $this->s3([new Result([])]);

        $this->assertSame(1, app(RecordingUpload::class)->abandonStale());

        $stale->refresh();
        $this->assertSame('failed', $stale->status);
        $this->assertSame('upload', $stale->failed_step);
        $this->assertNull($stale->upload);
        $this->assertSame(RecordingUpload::STATUS, $fresh->fresh()->status);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function start(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->owner)->postJson(route('zoom-recordings.uploads.store', $this->team->slug), [
            'title' => 'Shabbat Morning Service',
            'service' => null,
            'recorded_at' => '2026-11-21T10:30',
            'filename' => 'GMT20261121-153000_Recording_1920x1080.mp4',
            'bytes' => 20 * 1048576,
            ...$overrides,
        ]);
    }

    private function receiving(int $parts = 1, int $bytes = 1048576): ZoomRecording
    {
        $recording = ZoomRecording::query()->create([
            'team_id' => $this->team->id,
            'meeting_uuid' => 'upload-'.uniqid(),
            'title' => 'Shabbat',
            'status' => RecordingUpload::STATUS,
        ]);
        $recording->update(['upload' => [
            'id' => 'up-1',
            'key' => $recording->directory().'/source.mp4',
            'bytes' => $bytes,
            'part_size' => RecordingUpload::MIN_PART_SIZE,
            'parts' => $parts,
        ]]);

        return $recording->fresh();
    }

    /**
     * @param  list<Result>  $results
     */
    private function s3(array $results): void
    {
        $handler = new MockHandler;
        foreach ($results as $result) {
            $handler->append(function (CommandInterface $command) use ($result) {
                $this->commands[] = ['name' => $command->getName(), 'args' => $command->toArray()];

                return $result;
            });
        }
        CongregationStorage::fakeS3($handler);
    }
}
