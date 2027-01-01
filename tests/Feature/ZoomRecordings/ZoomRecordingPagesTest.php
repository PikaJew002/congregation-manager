<?php

namespace Tests\Feature\ZoomRecordings;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\ZoomRecordings\Actions\IndexRecordingSearch;
use App\Modules\ZoomRecordings\Jobs\TranscodeAndUpload;
use App\Modules\ZoomRecordings\Jobs\UpdateManifest;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecordingSetting;
use App\Storage\CongregationStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ZoomRecordingPagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_open_both_pages_without_seeing_the_download_token(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        [$team, $owner] = $this->owner();
        ZoomRecordingSetting::forTeam($team)->update(['webhook_secret' => 'zz-hidden-secret']);
        $this->recording($team, ['download_token' => 'zoom-token']);

        foreach (['Index', 'Settings'] as $component) {
            $this->assertFileExists(resource_path("js/modules/zoom-recordings/pages/{$component}.vue"));
        }

        $this->actingAs($owner)
            ->get(route('zoom-recordings.index', $team->slug))
            ->assertOk()
            ->assertDontSee('zoom-token')
            ->assertInertia(fn (Assert $page) => $page->component('zoom-recordings/Index')
                ->has('recordings.data', 1)
                ->missing('recordings.data.0.download_token')
                ->has('publicBaseUrl'));

        $this->actingAs($owner)
            ->get(route('zoom-recordings.settings', $team->slug))
            ->assertOk()
            ->assertDontSee('zz-hidden-secret')
            ->assertInertia(fn (Assert $page) => $page->component('zoom-recordings/Settings')
                ->where('settings.has_webhook_secret', true)
                ->missing('settings.webhook_secret'));
    }

    public function test_recordings_are_ordered_by_service_date_unless_another_order_is_asked_for(): void
    {
        [$team, $owner] = $this->owner();
        $old = $this->dated($team, 'old', recorded: '2026-11-07', published: '2026-12-20', created: '2026-12-03');
        $new = $this->dated($team, 'new', recorded: '2026-12-05', published: '2026-12-06', created: '2026-12-01');
        $waiting = $this->dated($team, 'waiting', recorded: '2026-11-21', published: null, created: '2026-12-02');
        $undated = $this->dated($team, 'undated', recorded: null, published: '2026-12-10', created: '2026-12-04');

        $orders = [
            '' => ['-recorded_at', [$new, $waiting, $old, $undated]],
            'recorded_at' => ['recorded_at', [$old, $waiting, $new, $undated]],
            // Waiting to be published comes first either way.
            '-published_at' => ['-published_at', [$waiting, $old, $undated, $new]],
            'published_at' => ['published_at', [$waiting, $new, $undated, $old]],
            '-created_at' => ['-created_at', [$undated, $old, $waiting, $new]],
            'title' => ['-recorded_at', [$new, $waiting, $old, $undated]],
            '-archived_at' => ['-recorded_at', [$new, $waiting, $old, $undated]],
        ];

        foreach ($orders as $asked => [$used, $expected]) {
            $this->assertListed($owner, $team, array_filter(['sort' => $asked]), $expected, $used);
        }

        $this->actingAs($owner)
            ->get(route('zoom-recordings.index', [$team->slug, 'sort' => ['recorded_at']]))
            ->assertOk();
    }

    public function test_archived_recordings_are_listed_apart_newest_archived_first(): void
    {
        [$team, $owner] = $this->owner();
        $current = $this->dated($team, 'current', recorded: '2026-12-05', published: null);
        $first = $this->dated($team, 'first', recorded: '2026-11-28', published: null);
        $first->update(['archived_at' => '2026-12-01']);
        $last = $this->dated($team, 'last', recorded: '2026-11-21', published: '2026-11-22');
        $last->update(['archived_at' => '2026-12-08']);

        $this->assertListed($owner, $team, [], [$current], '-recorded_at');
        $this->assertListed($owner, $team, ['view' => 'archived'], [$last, $first], '-archived_at');
        $this->assertListed($owner, $team, ['view' => 'archived', 'sort' => '-recorded_at'], [$first, $last], '-recorded_at');
        $this->assertListed($owner, $team, ['view' => 'archived', 'sort' => 'published_at'], [$last, $first], 'published_at');

        $this->actingAs($owner)
            ->get(route('zoom-recordings.index', $team->slug))
            ->assertInertia(fn (Assert $page) => $page->where('counts', ['current' => 1, 'archived' => 2]));
    }

    public function test_pages_keep_the_order_and_cover_every_recording_once(): void
    {
        [$team, $owner] = $this->owner();

        // All on one date, so only the tie break keeps the pages apart.
        foreach (range(1, 30) as $number) {
            $this->dated($team, "r{$number}", recorded: '2026-12-05', published: null);
        }

        $ids = [];
        $url = route('zoom-recordings.index', [$team->slug, 'sort' => 'recorded_at']);

        while ($url !== null) {
            $this->assertStringContainsString('sort=recorded_at', $url);
            $recordings = $this->actingAs($owner)->get($url)->assertOk()->inertiaProps('recordings');
            array_push($ids, ...array_column($recordings['data'], 'id'));
            $this->assertSame(30, $recordings['total']);
            $url = $recordings['next_page_url'];
        }

        $this->assertSame(ZoomRecording::query()->orderBy('id')->pluck('id')->all(), $ids);

        // Past the end, as after archiving the last page's only recording.
        $recordings = $this->actingAs($owner)
            ->get(route('zoom-recordings.index', [$team->slug, 'page' => 9]))
            ->inertiaProps('recordings');
        $this->assertSame(2, $recordings['current_page']);
        $this->assertCount(5, $recordings['data']);
    }

    public function test_recordings_are_searched_by_their_words_and_service_date(): void
    {
        [$team, $owner] = $this->owner();
        $make = fn (string $title, string $recorded, array $more = []) => $this->recording($team, ['meeting_uuid' => $title, 'title' => $title, 'recorded_at' => $recorded, ...$more]);
        // 8:30 PM on November 21 in New York is already the 22nd in UTC.
        $evening = $make('Evening teaching', '2026-11-22 01:30:00', ['speaker' => 'Rabbi Levi', 'service' => 'Havdalah']);
        $second = $make('Chayei Sarah', '2026-11-02 15:00:00', ['speaker' => 'Dana Cohen', 'torah_portion' => 'Chayei Sarah']);
        $half = $make('Noach, part 1/2', '2025-10-25 15:00:00', ['speaker' => 'Rabbi Levi']);
        $newYear = $make('New year', '2027-01-02 15:00:00');

        $searches = [
            'nov 21' => [$evening],
            'Nov. 21st, 2026' => [$evening],
            '11/21/2026' => [$evening],
            '11/21/26' => [$evening],
            '11/21' => [$evening],
            '2026-11-21' => [$evening],
            'nov 22' => [],
            'nov 2' => [$second],
            '11/02/2026' => [$second],
            'november' => [$evening, $second],
            '2026' => [$evening, $second],
            'levi 2026' => [$evening],
            'LEVI rab' => [$evening, $half],
            'saturday levi' => [$evening, $half],
            'chayei' => [$second],
            'havdal' => [$evening],
            // The name shown when a recording has none of its own.
            'shabbat morning' => [$newYear, $second, $half],
            // Both readings: January 2, and the title.
            '1/2' => [$newYear, $half],
            '13/45' => [],
            'ovember' => [],
            '%' => [],
            ' ' => [$newYear, $evening, $second, $half],
        ];

        foreach ($searches as $typed => $expected) {
            $this->assertListed($owner, $team, ['q' => (string) $typed], $expected, '-recorded_at');
        }

        $this->actingAs($owner)->get(route('zoom-recordings.index', [$team->slug, 'q' => ['nov']]))->assertOk();
    }

    public function test_search_counts_both_views_and_keeps_to_the_congregation(): void
    {
        [$team, $owner] = $this->owner();
        [$other] = $this->owner();
        $current = $this->dated($team, 'noach one', recorded: '2026-10-17', published: null);
        $archived = $this->dated($team, 'noach two', recorded: '2025-10-25', published: null);
        $archived->update(['archived_at' => now()]);
        $this->dated($team, 'toldot', recorded: '2026-11-14', published: null);
        $this->dated($other, 'noach elsewhere', recorded: '2026-10-17', published: null);

        $this->assertListed($owner, $team, ['q' => 'noach', 'sort' => 'recorded_at'], [$current], 'recorded_at');
        $this->assertListed($owner, $team, ['q' => 'noach', 'view' => 'archived'], [$archived], '-archived_at');

        $this->actingAs($owner)
            ->get(route('zoom-recordings.index', [$team->slug, 'q' => 'noach']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('search', 'noach')
                ->where('counts', ['current' => 1, 'archived' => 1])
                ->missing('recordings.data.0.search_text'));
    }

    public function test_search_follows_edits_and_the_congregations_time_zone(): void
    {
        [$team, $owner] = $this->owner();
        $recording = $this->recording($team, ['title' => 'Before', 'recorded_at' => '2026-11-22 01:30:00']);
        $recording->update(['title' => 'After']);

        $this->assertListed($owner, $team, ['q' => 'before'], [], '-recorded_at');
        $this->assertListed($owner, $team, ['q' => 'after nov 21'], [$recording], '-recorded_at');

        $this->travel(1)->hours();
        $updated = $recording->fresh()->updated_at;
        $team->update(['timezone' => 'Asia/Jerusalem']);

        $this->assertListed($owner, $team, ['q' => 'nov 21'], [], '-recorded_at');
        $this->assertListed($owner, $team, ['q' => 'nov 22'], [$recording], '-recorded_at');
        $this->assertEquals($updated, $recording->fresh()->updated_at);
    }

    public function test_recordings_from_before_search_are_indexed(): void
    {
        [$team, $owner] = $this->owner();
        $recording = $this->dated($team, 'older', recorded: '2026-11-07', published: null);
        ZoomRecording::query()->toBase()->update(['search_text' => null]);
        [$deleted] = $this->owner();
        $this->dated($deleted, 'of a deleted congregation', recorded: '2026-11-07', published: null);
        $deleted->delete();

        app(IndexRecordingSearch::class)->handle();

        $this->assertListed($owner, $team, ['q' => 'older november'], [$recording], '-recorded_at');
    }

    public function test_processing_is_reported_for_recordings_on_other_pages(): void
    {
        [$team, $owner] = $this->owner();
        $processing = $this->dated($team, 'processing', recorded: '2026-01-03', published: null);

        foreach (range(1, 25) as $number) {
            $this->dated($team, "r{$number}", recorded: '2026-12-05', published: null)->update(['status' => 'completed']);
        }

        $url = route('zoom-recordings.index', $team->slug);
        $this->actingAs($owner)->get($url)->assertInertia(fn (Assert $page) => $page->where('anyProcessing', true));

        $processing->update(['status' => 'failed']);
        $this->actingAs($owner)->get($url)->assertInertia(fn (Assert $page) => $page->where('anyProcessing', false));
    }

    public function test_saving_settings_keeps_secrets_left_blank(): void
    {
        [$team, $owner] = $this->owner();
        ZoomRecordingSetting::forTeam($team)->update(['webhook_secret' => 'keep-me']);

        $this->actingAs($owner)
            ->put(route('zoom-recordings.settings.update', $team->slug), [
                'webhook_secret' => '',
                'clear_webhook_secret' => false,
                'r2_prefix' => 'sermons',
                'preferred_recording_type' => 'speaker_view',
            ])
            ->assertRedirect();

        $settings = ZoomRecordingSetting::forTeam($team)->fresh();
        $this->assertSame('keep-me', $settings->webhook_secret);
        $this->assertSame('sermons', $settings->r2_prefix);
    }

    public function test_saving_settings_can_clear_the_webhook_secret(): void
    {
        [$team, $owner] = $this->owner();
        ZoomRecordingSetting::forTeam($team)->update(['webhook_secret' => 'remove-me']);

        $this->actingAs($owner)
            ->put(route('zoom-recordings.settings.update', $team->slug), [
                'webhook_secret' => '',
                'clear_webhook_secret' => true,
                'r2_prefix' => 'sermons',
                'preferred_recording_type' => 'speaker_view',
            ])
            ->assertRedirect();

        $this->assertNull(ZoomRecordingSetting::forTeam($team)->fresh()->webhook_secret);
    }

    public function test_editing_a_processing_recording_does_not_touch_the_manifest(): void
    {
        [$team, $owner] = $this->owner();
        CongregationStorage::fake($team);
        $recording = $this->recording($team, ['status' => 'transcoding']);

        $this->actingAs($owner)
            ->patch(route('zoom-recordings.update', [$team->slug, $recording]), ['title' => 'Sunday', 'archived' => false])
            ->assertRedirect();

        $this->assertSame('Sunday', $recording->fresh()->title);
        $this->assertSame('transcoding', $recording->fresh()->status);
        CongregationStorage::disk($team)->assertMissing('recordings/recordings.json');
    }

    public function test_editing_a_completed_recording_updates_the_manifest_and_keeps_its_status(): void
    {
        [$team, $owner] = $this->owner();
        CongregationStorage::fake($team);
        $recording = $this->recording($team, ['status' => 'completed', 'hls_path' => 'recordings/1/playlist.m3u8', 'published_at' => now()]);

        $this->actingAs($owner)
            ->patch(route('zoom-recordings.update', [$team->slug, $recording]), ['title' => 'Sunday', 'archived' => false])
            ->assertRedirect();

        $this->assertSame('completed', $recording->fresh()->status);
        CongregationStorage::disk($team)->assertExists('recordings/recordings.json');
    }

    public function test_only_failed_recordings_can_be_retried(): void
    {
        Bus::fake();
        [$team, $owner] = $this->owner();
        $done = $this->recording($team, ['status' => 'completed']);
        $failed = $this->recording($team, ['meeting_uuid' => 'other', 'status' => 'failed', 'failed_step' => 'transcode']);

        $this->actingAs($owner)
            ->post(route('zoom-recordings.retry', [$team->slug, $done]))
            ->assertStatus(422);

        $this->actingAs($owner)
            ->post(route('zoom-recordings.retry', [$team->slug, $failed]))
            ->assertRedirect();

        Bus::assertChained([
            TranscodeAndUpload::class,
            UpdateManifest::class,
        ]);
    }

    /**
     * @param  array<string, string>  $query
     * @param  list<ZoomRecording>  $expected
     */
    private function assertListed(User $user, Team $team, array $query, array $expected, string $sort): void
    {
        $response = $this->actingAs($user)->get(route('zoom-recordings.index', [$team->slug, ...$query]))->assertOk();

        $this->assertSame(
            array_map(fn (ZoomRecording $recording) => $recording->title, $expected),
            array_column($response->inertiaProps('recordings')['data'], 'title'),
            'Order for '.json_encode($query),
        );
        $this->assertSame($sort, $response->inertiaProps('sort'));
    }

    private function dated(Team $team, string $name, ?string $recorded, ?string $published, ?string $created = null): ZoomRecording
    {
        $recording = $this->recording($team, ['meeting_uuid' => $name, 'title' => $name, 'recorded_at' => $recorded, 'published_at' => $published]);

        if ($created !== null) {
            $recording->forceFill(['created_at' => $created])->save();
        }

        return $recording;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recording(Team $team, array $attributes = []): ZoomRecording
    {
        return ZoomRecording::query()->create([
            'team_id' => $team->id,
            'meeting_uuid' => 'abc',
            'title' => 'Recording',
            'status' => 'received',
            ...$attributes,
        ]);
    }

    /**
     * @return array{0: Team, 1: User}
     */
    private function owner(): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->withRecordingsStorage()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->switchTeam($team);

        return [$team, $user];
    }
}
