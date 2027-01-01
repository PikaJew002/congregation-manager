<?php

namespace Tests\Feature\ZoomRecordings;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\ZoomRecordings\Actions\DeleteRecording;
use App\Modules\ZoomRecordings\Actions\PublishRecording;
use App\Modules\ZoomRecordings\Actions\UpdateRecording;
use App\Modules\ZoomRecordings\Jobs\UpdateManifest;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Notifications\RecordingReady;
use App\Storage\CongregationStorage;
use App\Support\Modules\ModuleAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class PublishRecordingTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['inertia.testing.ensure_pages_exist' => false]);
        Notification::fake();
        Storage::fake('files');
        $this->owner = User::factory()->create();
        $this->team = Team::factory()->withRecordingsStorage()->create();
        $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        CongregationStorage::fake($this->team);
    }

    public function test_the_pages_exist(): void
    {
        foreach (['Preview', 'Review'] as $component) {
            $this->assertFileExists(resource_path("js/modules/zoom-recordings/pages/{$component}.vue"));
        }
    }

    public function test_a_finished_recording_stays_off_the_feed_and_emails_the_admins_once(): void
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $this->team->members()->attach($admin, ['role' => TeamRole::SuperAdmin->value]);
        $this->team->members()->attach($member, ['role' => TeamRole::Member->value]);
        app(ModuleAccess::class)->grant($this->team, $member, 'zoom-recordings');
        $recording = $this->recording(['status' => 'uploaded']);

        (new UpdateManifest($recording->id))->handle();
        app(UpdateRecording::class)->handle($recording->fresh(), ['title' => 'Renamed']);

        $this->assertSame('completed', $recording->fresh()->status);
        $this->assertNull($recording->fresh()->published_at);
        $this->assertSame([], $this->feedIds());
        Notification::assertSentToTimes($this->owner, RecordingReady::class, 1);
        Notification::assertSentToTimes($admin, RecordingReady::class, 1);
        Notification::assertNotSentTo($member, RecordingReady::class);
    }

    public function test_a_recording_archived_while_processing_sends_no_email(): void
    {
        $recording = $this->recording(['status' => 'uploaded', 'archived_at' => now()]);

        (new UpdateManifest($recording->id))->handle();

        Notification::assertNothingSent();
    }

    public function test_a_mail_problem_does_not_fail_the_recording(): void
    {
        Notification::shouldReceive('send')->once()->andThrow(new \RuntimeException('Queue is down'));
        $recording = $this->recording(['status' => 'uploaded']);

        (new UpdateManifest($recording->id))->handle();

        $this->assertSame('completed', $recording->fresh()->status);
    }

    public function test_the_email_links_to_the_publish_page_and_the_preview(): void
    {
        $recording = $this->recording();

        $mail = (new RecordingReady($recording))->toMail($this->owner);
        $html = (string) $mail->render();

        $this->assertSame('Ready to publish: Shabbat Morning Service - Nov 21, 2026', $mail->subject);
        $this->assertNull($mail->mailer);
        $this->assertStringContainsString('href="'.route('zoom-recordings.review', [$this->team->slug, $recording->id]).'"', $html);
        $this->assertStringContainsString('href="'.route('zoom-recordings.preview', $recording->public_token).'"', $html);
        $this->assertStringContainsString('Rabbi Levi', $html);
    }

    public function test_opening_the_publish_page_does_not_publish_but_its_button_does(): void
    {
        $recording = $this->recording();

        $this->actingAs($this->owner)
            ->get(route('zoom-recordings.review', [$this->team->slug, $recording]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('zoom-recordings/Review')
                ->where('published', false)
                ->where('problem', null)
                ->where('previewUrl', $recording->previewUrl()));
        $this->assertSame([], $this->feedIds());

        $this->post(route('zoom-recordings.publish', [$this->team->slug, $recording]))->assertRedirect();

        $this->assertNotNull($recording->fresh()->published_at);
        $this->assertSame([$recording->id], $this->feedIds());
        $this->get(route('zoom-recordings.review', [$this->team->slug, $recording]))
            ->assertInertia(fn (Assert $page) => $page->where('published', true));
    }

    public function test_publishing_needs_a_login_and_access_to_the_congregations_recordings(): void
    {
        $recording = $this->recording();
        $url = route('zoom-recordings.publish', [$this->team->slug, $recording]);

        $this->post($url)->assertRedirect(route('login'));

        $member = User::factory()->create();
        $this->team->members()->attach($member, ['role' => TeamRole::Member->value]);
        $this->actingAs($member)->post($url)->assertForbidden();

        $other = Team::factory()->create();
        $other->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->actingAs($this->owner)->post(route('zoom-recordings.publish', [$other->slug, $recording]))->assertNotFound();
        $this->get(route('zoom-recordings.review', [$other->slug, $recording]))->assertNotFound();

        $this->assertNull($recording->fresh()->published_at);
    }

    public function test_archived_and_processing_recordings_cannot_be_published(): void
    {
        foreach ([['archived_at' => now()], ['status' => 'transcoding', 'hls_path' => null]] as $attributes) {
            $recording = $this->recording($attributes);

            $this->actingAs($this->owner)
                ->post(route('zoom-recordings.publish', [$this->team->slug, $recording]))
                ->assertRedirect();

            $this->assertNull($recording->fresh()->published_at);
        }
        $this->assertSame([], $this->feedIds());
    }

    public function test_a_failed_feed_update_leaves_the_recording_unpublished(): void
    {
        $recording = $this->recording();
        // An entry that is not an array makes the job throw while it rebuilds the list.
        CongregationStorage::disk($this->team)->put('recordings/recordings.json', '{"recordings":["broken"]}');

        try {
            app(PublishRecording::class)->handle($recording);
            $this->fail('Publishing should have thrown.');
        } catch (\TypeError) {
            $this->assertNull($recording->fresh()->published_at);
        }
    }

    public function test_restoring_returns_a_recording_to_the_state_it_was_archived_in(): void
    {
        $unpublished = $this->recording(['archived_at' => now()]);
        $published = $this->recording(['archived_at' => now(), 'published_at' => now()]);

        foreach ([$unpublished, $published] as $recording) {
            app(UpdateRecording::class)->handle($recording, ['archived' => false]);
        }

        $this->assertSame([$published->id], $this->feedIds());
        Notification::assertNothingSent();
    }

    public function test_anyone_with_the_preview_link_can_watch_and_search_engines_are_told_not_to_list_it(): void
    {
        $recording = $this->recording();
        $folder = 'recordings/'.$recording->id.'-'.$recording->public_token;

        $this->get((string) $recording->previewUrl())
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn (Assert $page) => $page->component('zoom-recordings/Preview')
                ->where('recording.hls', CongregationStorage::publicUrl($this->team, $folder.'/playlist.m3u8'))
                ->where('recording.mp4', CongregationStorage::publicUrl($this->team, $folder.'/source.mp4'))
                ->where('recording.speaker', 'Rabbi Levi')
                ->missing('recording.id'));
    }

    public function test_the_preview_is_gone_when_archived_unfinished_or_the_module_is_off(): void
    {
        $recording = $this->recording();
        $url = route('zoom-recordings.preview', $recording->public_token);

        $this->get(route('zoom-recordings.preview', str_repeat('a', 40)))->assertNotFound();

        $recording->update(['archived_at' => now()]);
        $this->get($url)->assertNotFound();

        $recording->update(['archived_at' => null, 'status' => 'transcoding']);
        $this->get($url)->assertNotFound();

        $recording->update(['status' => 'completed']);
        $this->get($url)->assertOk();
        app(ModuleAccess::class)->setEnabled($this->team, 'zoom-recordings', false);
        $this->get($url)->assertNotFound();
    }

    public function test_the_recordings_page_gets_the_preview_link_but_not_the_token_field(): void
    {
        $recording = $this->recording();

        $this->actingAs($this->owner)
            ->get(route('zoom-recordings.index', $this->team->slug))
            ->assertInertia(fn (Assert $page) => $page
                ->where('recordings.data.0.preview_url', $recording->previewUrl())
                ->missing('recordings.data.0.public_token')
                ->missing('recordings.data.0.team'));
    }

    public function test_deleting_an_unpublished_recording_removes_its_random_folder(): void
    {
        $recording = $this->recording();
        $disk = CongregationStorage::disk($this->team);
        $disk->put($recording->directory().'/source.mp4', 'x');

        app(DeleteRecording::class)->handle($recording);

        $this->assertModelMissing($recording);
        $this->assertSame([], $disk->allFiles('recordings'));
    }

    public function test_the_migration_marks_finished_recordings_published(): void
    {
        $migration = require base_path('app/Modules/ZoomRecordings/database/migrations/2026_12_27_100000_add_publishing_to_zoom_recordings.php');
        $migration->down();

        $base = ['team_id' => $this->team->id, 'title' => 'x', 'created_at' => '2026-11-01 00:00:00', 'updated_at' => '2026-11-25 13:05:35'];
        foreach (['completed', 'manifested', 'transcoding', 'failed'] as $status) {
            DB::table('zoom_recordings')->insert($base + ['meeting_uuid' => $status, 'status' => $status]);
        }

        $migration->up();

        $dates = ZoomRecording::query()->orderBy('id')->get()->map(fn (ZoomRecording $r) => $r->published_at?->toDateTimeString())->all();
        $this->assertSame(['2026-11-25 13:05:35', '2026-11-25 13:05:35', null, null], $dates);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function recording(array $attributes = []): ZoomRecording
    {
        $recording = ZoomRecording::query()->create($attributes + [
            'team_id' => $this->team->id,
            'meeting_uuid' => 'meeting-'.uniqid('', true),
            'title' => 'Shabbat',
            'speaker' => 'Rabbi Levi',
            'recorded_at' => '2026-11-21 17:00:00',
            'status' => 'completed',
            'public_token' => ZoomRecording::newPublicToken(),
        ]);

        if (! array_key_exists('hls_path', $attributes)) {
            $recording->update(['hls_path' => $recording->directory().'/playlist.m3u8']);
        }

        return $recording;
    }

    /**
     * @return list<int>
     */
    private function feedIds(): array
    {
        $disk = CongregationStorage::disk($this->team);

        // Nothing published yet means the website list was never written.
        return $disk->exists('recordings/recordings.json')
            ? array_column(json_decode((string) $disk->get('recordings/recordings.json'), true)['recordings'], 'id')
            : [];
    }
}
