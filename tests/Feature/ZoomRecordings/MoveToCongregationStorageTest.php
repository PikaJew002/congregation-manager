<?php

namespace Tests\Feature\ZoomRecordings;

use App\Models\Team;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Storage\CongregationStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MoveToCongregationStorageTest extends TestCase
{
    use RefreshDatabase;

    private const PLATFORM_ACCOUNT = 'f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0';

    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.disks.r2-public' => [
            'driver' => 's3',
            'bucket' => 'congregation-manager-recordings',
            'endpoint' => 'https://'.self::PLATFORM_ACCOUNT.'.r2.cloudflarestorage.com',
            'url' => 'https://old-media.example',
        ]]);
        Storage::fake('r2-public');
        Storage::fake('files');
    }

    public function test_it_copies_recordings_into_a_different_bucket_and_rewrites_the_list(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create();
        $target = CongregationStorage::fake($team);
        $recording = $this->published($team);
        $old = Storage::disk('r2-public');
        $old->put($recording->directory().'/playlist.m3u8', 'master');
        $old->put($recording->directory().'/480p/seg_000.ts', 'segment');
        $old->put($recording->directory().'/source.mp4', 'mp4');
        $old->put('recordings/recordings.json', json_encode(['recordings' => [[
            'id' => $recording->id,
            'title' => 'Shabbat',
            'hls' => 'https://old-media.example/recordings/'.$recording->id.'/playlist.m3u8',
        ]]]));

        $this->artisan('zoom-recordings:move-to-congregation-storage', ['team' => $team->slug])->assertSuccessful();

        $target->assertExists($recording->directory().'/playlist.m3u8');
        $target->assertExists($recording->directory().'/480p/seg_000.ts');
        $target->assertExists($recording->directory().'/source.mp4');
        $list = json_decode((string) $target->get('recordings/recordings.json'), true)['recordings'];
        $this->assertSame('https://media.shul.example/recordings/'.$recording->id.'/playlist.m3u8', $list[0]['hls']);
        $this->assertSame('Shabbat', $list[0]['title']);
        $old->assertExists($recording->directory().'/playlist.m3u8');
    }

    public function test_a_dry_run_copies_nothing(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create();
        $target = CongregationStorage::fake($team);
        $recording = $this->published($team);
        Storage::disk('r2-public')->put($recording->directory().'/playlist.m3u8', 'master');

        $this->artisan('zoom-recordings:move-to-congregation-storage', ['team' => $team->slug, '--dry-run' => true])->assertSuccessful();

        $target->assertMissing($recording->directory().'/playlist.m3u8');
    }

    public function test_the_platforms_own_bucket_is_never_copied_onto(): void
    {
        $team = $this->adopted();
        $target = CongregationStorage::fake($team);
        $recording = $this->published($team);
        Storage::disk('r2-public')->put($recording->directory().'/playlist.m3u8', 'master');

        $this->artisan('zoom-recordings:move-to-congregation-storage', ['team' => $team->slug])
            ->expectsOutputToContain('already uses the platform\'s public bucket')
            ->assertSuccessful();

        $this->assertSame([], $target->allFiles($recording->directory()));
    }

    public function test_it_refuses_a_congregation_whose_storage_has_not_passed(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create(['storage_check' => null]);

        $this->artisan('zoom-recordings:move-to-congregation-storage', ['team' => $team->slug])->assertFailed();
    }

    public function test_cleanup_deletes_platform_copies_only_once_they_are_in_the_new_bucket(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create();
        $target = CongregationStorage::fake($team);
        $copied = $this->published($team);
        $missing = $this->published($team);
        foreach ([$copied, $missing] as $recording) {
            Storage::disk('r2-public')->put($recording->directory().'/playlist.m3u8', 'master');
            Storage::disk('files')->put($recording->directory().'/source.mp4', 'mp4');
        }
        $target->put($copied->directory().'/playlist.m3u8', 'master');
        $target->put($copied->directory().'/source.mp4', 'mp4');

        $this->artisan('zoom-recordings:cleanup-platform-storage', ['team' => $team->slug, '--force' => true])->assertFailed();

        Storage::disk('r2-public')->assertMissing($copied->directory().'/playlist.m3u8');
        Storage::disk('files')->assertMissing($copied->directory().'/source.mp4');
        Storage::disk('r2-public')->assertExists($missing->directory().'/playlist.m3u8');
        Storage::disk('files')->assertExists($missing->directory().'/source.mp4');
    }

    public function test_cleanup_never_deletes_from_the_bucket_the_congregation_adopted(): void
    {
        $team = $this->adopted();
        $target = CongregationStorage::fake($team);
        $recording = $this->published($team);
        Storage::disk('r2-public')->put($recording->directory().'/playlist.m3u8', 'master');
        Storage::disk('r2-public')->put('recordings/recordings.json', '{}');
        Storage::disk('files')->put($recording->directory().'/source.mp4', 'mp4');
        $target->put($recording->directory().'/source.mp4', 'mp4');

        $this->artisan('zoom-recordings:cleanup-platform-storage', ['team' => $team->slug, '--force' => true])
            ->expectsOutputToContain('will not be touched')
            ->assertSuccessful();

        Storage::disk('r2-public')->assertExists($recording->directory().'/playlist.m3u8');
        Storage::disk('r2-public')->assertExists('recordings/recordings.json');
        Storage::disk('files')->assertMissing($recording->directory().'/source.mp4');
    }

    /** A congregation whose bucket is the platform's old public bucket, spelled loosely. */
    private function adopted(): Team
    {
        return Team::factory()->withRecordingsStorage()->create([
            'r2_account_id' => strtoupper(self::PLATFORM_ACCOUNT),
            'r2_bucket' => 'Congregation-Manager-Recordings',
        ]);
    }

    private function published(Team $team): ZoomRecording
    {
        $recording = ZoomRecording::query()->create([
            'team_id' => $team->id,
            'meeting_uuid' => 'meeting-'.uniqid(),
            'title' => 'Shabbat',
            'status' => 'completed',
        ]);
        $recording->update(['hls_path' => $recording->directory().'/playlist.m3u8']);

        return $recording;
    }
}
