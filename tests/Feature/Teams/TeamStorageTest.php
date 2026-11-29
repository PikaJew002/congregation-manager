<?php

namespace Tests\Feature\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Storage\CongregationStorage;
use Aws\Command;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Database\Factories\TeamFactory;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class TeamStorageTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CongregationStorage::fakeS3(null);
        parent::tearDown();
    }

    public function test_owner_saves_storage_with_the_secret_encrypted(): void
    {
        [$team, $owner] = $this->owner();

        $this->actingAs($owner)
            ->patch(route('teams.storage.update', $team->slug), $this->form([
                'r2_account_id' => ' '.strtoupper(str_repeat('ab', 16)).' ',
                'public_media_url' => 'https://media.shul.example/',
            ]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('teams.edit', $team->slug));

        $team->refresh();
        $this->assertSame(str_repeat('ab', 16), $team->r2_account_id);
        $this->assertSame('shul-media', $team->r2_bucket);
        $this->assertSame('key123', $team->r2_access_key_id);
        $this->assertSame('the-secret', $team->r2_secret_access_key);
        $this->assertSame('https://media.shul.example', $team->public_media_url);
        $this->assertNotSame('the-secret', DB::table('teams')->where('id', $team->id)->value('r2_secret_access_key'));
        $this->assertTrue(CongregationStorage::configured($team));
        $this->assertFalse(CongregationStorage::ready($team));
    }

    public function test_a_blank_secret_keeps_the_saved_one_and_clear_removes_it(): void
    {
        [$team, $owner] = $this->owner();
        $team->forceFill(['r2_secret_access_key' => 'kept'])->save();

        $this->actingAs($owner)->patch(route('teams.storage.update', $team->slug), $this->form(['r2_secret_access_key' => '']));
        $this->assertSame('kept', $team->fresh()->r2_secret_access_key);

        $this->actingAs($owner)->patch(route('teams.storage.update', $team->slug), $this->form(['r2_secret_access_key' => '', 'clear_r2_secret_access_key' => true]));
        $this->assertNull($team->fresh()->r2_secret_access_key);
    }

    public function test_changing_the_bucket_clears_the_last_check_and_saving_unchanged_keeps_it(): void
    {
        [$team, $owner] = $this->owner();
        $team->forceFill(TeamFactory::recordingsStorageAttributes())->save();
        $same = ['r2_account_id' => $team->r2_account_id, 'r2_bucket' => $team->r2_bucket, 'r2_access_key_id' => $team->r2_access_key_id, 'public_media_url' => $team->public_media_url, 'r2_secret_access_key' => ''];

        $this->actingAs($owner)->patch(route('teams.storage.update', $team->slug), $this->form($same));
        $this->assertTrue(CongregationStorage::ready($team->fresh()));

        $this->actingAs($owner)->patch(route('teams.storage.update', $team->slug), $this->form([...$same, 'r2_bucket' => 'another-bucket']));
        $this->assertNull($team->fresh()->storage_check);
        $this->assertFalse(CongregationStorage::ready($team->fresh()));
    }

    public function test_bad_values_are_refused(): void
    {
        [$team, $owner] = $this->owner();

        $this->actingAs($owner)
            ->patch(route('teams.storage.update', $team->slug), $this->form([
                'r2_account_id' => 'not-an-account',
                'r2_bucket' => 'Bad_Bucket',
                'public_media_url' => 'http://media.shul.example',
                'r2_jurisdiction' => 'mars',
            ]))
            ->assertSessionHasErrors(['r2_account_id', 'r2_bucket', 'public_media_url', 'r2_jurisdiction']);
    }

    public function test_members_cannot_see_or_change_storage(): void
    {
        [$team] = $this->owner();
        $member = User::factory()->create();
        $team->members()->attach($member, ['role' => TeamRole::Member->value]);
        $member->switchTeam($team);

        $this->actingAs($member)->patch(route('teams.storage.update', $team->slug), $this->form())->assertForbidden();
        $this->actingAs($member)->post(route('teams.storage.check', $team->slug))->assertForbidden();
        $this->actingAs($member)->get(route('teams.edit', $team->slug))
            ->assertInertia(fn (Assert $page) => $page->where('recordingsStorage', null));
    }

    public function test_the_settings_page_never_sends_the_secret(): void
    {
        [$team, $owner] = $this->owner();
        $team->forceFill(TeamFactory::recordingsStorageAttributes())->save();

        $this->actingAs($owner)->get(route('teams.edit', $team->slug))
            ->assertOk()
            ->assertDontSee('parent-secret')
            ->assertInertia(fn (Assert $page) => $page
                ->where('recordingsStorage.hasSecret', true)
                ->where('recordingsStorage.bucket', 'shul-media')
                ->where('recordingsStorage.problem', null)
                ->where('recordingsStorage.isPlatformBucket', false)
                ->has('recordingsStorage.steps', 5)
                ->missing('recordingsStorage.secret'));
    }

    public function test_the_page_flags_the_platforms_old_public_bucket(): void
    {
        [$team, $owner] = $this->owner();
        $team->forceFill(TeamFactory::recordingsStorageAttributes('congregation-manager-recordings'))->save();
        config(['filesystems.disks.r2-public.bucket' => 'congregation-manager-recordings', 'filesystems.disks.r2-public.endpoint' => CongregationStorage::endpoint($team)]);

        $this->actingAs($owner)->get(route('teams.edit', $team->slug))
            ->assertInertia(fn (Assert $page) => $page->where('recordingsStorage.isPlatformBucket', true));
    }

    public function test_check_runs_and_stores_the_result(): void
    {
        [$team, $owner] = $this->owner();
        $team->forceFill([...TeamFactory::recordingsStorageAttributes(), 'storage_check' => null, 'storage_checked_at' => null])->save();

        $written = '';
        $handler = new MockHandler;
        $handler->append(
            function (CommandInterface $command) use (&$written) {
                $written = (string) $command['Body'];

                return new Result([]);
            },
            new Result([]),
            new Result([]),
            new S3Exception('Denied', new Command('PutObject'), ['code' => 'AccessDenied', 'response' => new Response(403)]),
            new Result([]),
        );
        CongregationStorage::fakeS3($handler);
        Http::fake(['*.r2.cloudflarestorage.com/*' => Http::response('', 200, ['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Methods' => 'GET, HEAD, PUT']), 'media.shul.example/*' => function ($request) use (&$written) {
            return $request->hasHeader('Range')
                ? Http::response(substr($written, 0, 4), 206, ['Access-Control-Allow-Origin' => '*'])
                : Http::response($written, 200, ['Access-Control-Allow-Origin' => '*']);
        }]);

        $this->actingAs($owner)
            ->post(route('teams.storage.check', $team->slug))
            ->assertRedirect(route('teams.edit', $team->slug));

        $this->assertTrue($team->fresh()->storage_check['passed']);
        $this->assertTrue(CongregationStorage::ready($team->fresh()));
    }

    public function test_check_needs_every_field_first(): void
    {
        [$team, $owner] = $this->owner();

        $this->actingAs($owner)
            ->post(route('teams.storage.check', $team->slug))
            ->assertSessionHasErrors('storage_check');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return [
            'r2_account_id' => str_repeat('ab', 16),
            'r2_jurisdiction' => 'default',
            'r2_bucket' => 'shul-media',
            'r2_access_key_id' => 'key123',
            'r2_secret_access_key' => 'the-secret',
            'public_media_url' => 'https://media.shul.example',
            ...$overrides,
        ];
    }

    /**
     * @return array{0: Team, 1: User}
     */
    private function owner(): array
    {
        $user = User::factory()->create();
        $team = Team::factory()->create();
        $team->members()->attach($user, ['role' => TeamRole::Owner->value]);
        $user->switchTeam($team);

        return [$team, $user];
    }
}
