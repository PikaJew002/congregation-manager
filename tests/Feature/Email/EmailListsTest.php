<?php

namespace Tests\Feature\Email;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\Email\Actions\EmailDashboard;
use App\Modules\Email\Jobs\SendEmailJob;
use App\Modules\Email\Models\Email;
use App\Modules\Email\Models\EmailList;
use App\Modules\Email\Models\EmailRecipient;
use App\Modules\Email\Models\EmailRun;
use App\Modules\Email\Models\EmailSetting;
use Carbon\CarbonImmutable;
use Database\Factories\TeamFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class EmailListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_email_reaches_its_lists_and_people_once_each(): void
    {
        [$team] = $this->owner();
        $this->readyToSend($team);
        $board = $this->list($team, 'Board');
        $news = $this->list($team, 'Newsletter');
        $other = $this->list($team, 'Volunteers');

        $both = $this->contact($team, 'both@example.com', [$board, $news]);
        $boardOnly = $this->contact($team, 'board@example.com', [$board]);
        $left = $this->contact($team, 'left@example.com', [$news]);
        $news->recipients()->updateExistingPivot($left->id, ['unsubscribed_at' => now()]);
        $stopped = $this->contact($team, 'stopped@example.com', [$news], 'unsubscribed');
        $this->contact($team, 'volunteer@example.com', [$other]);
        $chosen = $this->contact($team, 'chosen@example.com');
        $chosenAndOnList = $this->contact($team, 'chosen-too@example.com', [$board]);

        $email = $this->email($team);
        $email->lists()->sync([$board->id, $news->id]);
        $email->recipients()->sync([$chosen->id, $chosenAndOnList->id, $stopped->id]);

        $this->dispatchAt('2026-11-01 09:05');

        $run = EmailRun::query()->sole();
        $this->assertEqualsCanonicalizing(
            [$both->id, $boardOnly->id, $chosen->id, $chosenAndOnList->id],
            $run->deliveries()->pluck('email_recipient_id')->all(),
        );
        $this->assertSame([$board->id, $news->id], $run->list_ids);
        $this->assertEqualsCanonicalizing([$chosen->id, $chosenAndOnList->id, $stopped->id], $run->recipient_ids);
    }

    public function test_a_recurring_email_reaches_whoever_is_on_its_lists_at_each_send(): void
    {
        [$team] = $this->owner();
        $this->readyToSend($team);
        $board = $this->list($team, 'Board');
        $email = $this->email($team);
        $email->lists()->sync([$board->id]);

        $this->contact($team, 'a@example.com', [$board]);
        $this->dispatchAt('2026-11-01 09:05');
        $this->contact($team, 'b@example.com', [$board]);
        $this->dispatchAt('2026-11-08 09:05');

        $this->assertSame([1, 2], EmailRun::query()->orderBy('id')->withCount('deliveries')->pluck('deliveries_count')->all());
    }

    public function test_saving_an_email_keeps_its_lists_and_people_and_turns_new_addresses_into_contacts(): void
    {
        [$team, $owner] = $this->owner();
        $this->readyToSend($team);
        $board = $this->list($team, 'Board');
        $existing = $this->contact($team, 'rabbi@example.com');
        $otherTeam = Team::factory()->create();
        $foreignList = $this->list($otherTeam, 'Theirs');

        $form = [
            'name' => 'Board meeting',
            'send_mode' => 'recurring',
            'status' => 'draft',
            'subject' => 'Board',
            'body' => 'Hello {{name}}',
            'send_days' => [1],
            'send_time' => '19:00',
        ];

        $this->actingAs($owner)
            ->post(route('email.store', $team->slug), [...$form, 'list_ids' => [$foreignList->id]])
            ->assertSessionHasErrors('list_ids.0');

        $this->actingAs($owner)
            ->post(route('email.store', $team->slug), [...$form, 'new_addresses' => ['not an address']])
            ->assertSessionHasErrors('new_addresses.0');

        $this->actingAs($owner)
            ->post(route('email.store', $team->slug), [
                ...$form,
                'list_ids' => [$board->id],
                'recipient_ids' => [$existing->id],
                'new_addresses' => ['Guest@Example.com', 'rabbi@example.com'],
            ])
            ->assertSessionHasNoErrors();

        $email = Email::query()->sole();
        $guest = EmailRecipient::query()->where('email', 'guest@example.com')->sole();
        $this->assertSame([$board->id], $email->lists()->pluck('email_lists.id')->all());
        $this->assertEqualsCanonicalizing([$existing->id, $guest->id], $email->recipients()->pluck('email_recipients.id')->all());
        $this->assertSame(0, $guest->lists()->count());
        $this->assertSame(2, EmailRecipient::query()->forTeam($team)->count());

        $this->actingAs($owner)->post(route('email.duplicate', [$team->slug, $email]));
        $copy = Email::query()->whereKeyNot($email->id)->sole();
        $this->assertSame([$board->id], $copy->lists()->pluck('email_lists.id')->all());
        $this->assertSame(2, $copy->recipients()->count());
    }

    public function test_unsubscribing_from_a_send_leaves_its_lists_and_keeps_other_mail(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->withoutVite();
        [$team] = $this->owner();
        $board = $this->list($team, 'Board');
        $news = $this->list($team, 'Newsletter');
        $person = $this->contact($team, 'a@example.com', [$board, $news]);
        $run = $this->makeRun($team, [$news->id]);

        $this->get($person->unsubscribeUrl($run))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('email/Unsubscribe')
                ->where('run', $run->id)
                ->where('lists', ['Newsletter'])
                ->where('left', []));

        $this->post(route('email.unsubscribe.store', ['token' => $person->unsubscribe_token, 'run' => $run->id]), ['scope' => 'lists'])
            ->assertRedirect();

        $person->refresh();
        $this->assertSame('subscribed', $person->status);
        $this->assertNotNull($person->lists()->whereKey($news->id)->sole()->pivot->getAttribute('unsubscribed_at'));
        $this->assertNull($person->lists()->whereKey($board->id)->sole()->pivot->getAttribute('unsubscribed_at'));

        $this->get($person->unsubscribeUrl($run))
            ->assertInertia(fn (Assert $page) => $page->where('lists', [])->where('left', ['Newsletter']));

        $this->post(route('email.unsubscribe.store', ['token' => $person->unsubscribe_token, 'run' => $run->id]), ['scope' => 'all']);
        $this->assertSame('unsubscribed', $person->fresh()->status);
    }

    public function test_one_click_unsubscribe_leaves_the_sends_lists_or_else_stops_all_mail(): void
    {
        [$team] = $this->owner();
        $news = $this->list($team, 'Newsletter');
        $onList = $this->contact($team, 'a@example.com', [$news]);
        $chosen = $this->contact($team, 'b@example.com');
        $run = $this->makeRun($team, [$news->id], [$chosen->id]);

        $this->post($onList->unsubscribeUrl($run), ['List-Unsubscribe' => 'One-Click']);
        $this->post($chosen->unsubscribeUrl($run), ['List-Unsubscribe' => 'One-Click']);

        $this->assertSame('subscribed', $onList->fresh()->status);
        $this->assertSame(0, $onList->lists()->wherePivotNull('unsubscribed_at')->count());
        $this->assertSame('unsubscribed', $chosen->fresh()->status);
    }

    public function test_a_link_naming_another_congregations_send_only_stops_all_mail(): void
    {
        [$team] = $this->owner();
        $news = $this->list($team, 'Newsletter');
        $person = $this->contact($team, 'a@example.com', [$news]);
        $otherTeam = Team::factory()->create();
        $theirRun = $this->makeRun($otherTeam, [$news->id]);

        $this->post(route('email.unsubscribe.store', ['token' => $person->unsubscribe_token, 'run' => $theirRun->id]));

        $this->assertSame('unsubscribed', $person->fresh()->status);
    }

    public function test_someone_who_left_the_list_after_the_run_started_is_skipped(): void
    {
        Http::fake();
        [$team] = $this->owner();
        $this->readyToSend($team);
        EmailSetting::forTeam($team)->update(['from_address' => 'office@shul.example']);
        $news = $this->list($team, 'Newsletter');
        $person = $this->contact($team, 'a@example.com', [$news]);
        $run = $this->makeRun($team, [$news->id]);
        $delivery = $run->deliveries()->create(['email_recipient_id' => $person->id, 'scheduled_at' => now(), 'status' => 'pending']);
        $news->recipients()->updateExistingPivot($person->id, ['unsubscribed_at' => now()]);

        SendEmailJob::dispatchSync($delivery->id, $team->id);

        $this->assertSame('cancelled', $delivery->fresh()->status);
        $this->assertSame('Left the list before this email went out.', $delivery->fresh()->error);
        Http::assertNothingSent();
    }

    public function test_lists_and_their_members_are_managed_on_the_contacts_page(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->withoutVite();
        [$team, $owner] = $this->owner();
        $this->actingAs($owner);

        $this->post(route('email.lists.store', $team->slug), ['name' => 'Board'])->assertSessionHasNoErrors();
        $this->post(route('email.lists.store', $team->slug), ['name' => 'Board'])->assertSessionHasErrors('name');
        $board = EmailList::query()->sole();

        $this->post(route('email.recipients.store', $team->slug), [
            'entries' => "a@example.com, Ann\nb@example.com",
            'list_id' => $board->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, $board->members()->count());

        $ann = EmailRecipient::query()->where('email', 'a@example.com')->sole();
        $this->delete(route('email.lists.members.destroy', [$team->slug, $board, $ann]));
        $this->assertSame(1, $board->members()->count());

        $this->put(route('email.lists.members.store', [$team->slug, $board, $ann]));
        $this->assertSame(2, $board->members()->count());

        // Putting someone back on a list they left themselves.
        $board->recipients()->updateExistingPivot($ann->id, ['unsubscribed_at' => now()]);
        $this->put(route('email.lists.members.store', [$team->slug, $board, $ann]));
        $this->assertSame(2, $board->members()->count());

        $this->patch(route('email.lists.update', [$team->slug, $board]), ['name' => 'Trustees'])->assertSessionHasNoErrors();
        $this->assertSame('Trustees', $board->fresh()->name);

        $this->get(route('email.recipients', $team->slug))
            ->assertInertia(fn (Assert $page) => $page->component('email/Recipients')
                ->where('lists.0.members_count', 2)
                ->has('recipients.data.0.lists', 1));

        $this->delete(route('email.lists.destroy', [$team->slug, $board]));
        $this->assertSame(0, EmailList::query()->count());
        $this->assertSame(2, EmailRecipient::query()->count());
    }

    public function test_a_contact_can_be_named_later_without_changing_their_status(): void
    {
        [$team, $owner] = $this->owner();
        $this->actingAs($owner);
        $person = $this->contact($team, 'a@example.com');
        $left = $this->contact($team, 'b@example.com', [], 'unsubscribed');
        $left->update(['unsubscribed_at' => '2026-11-01 09:00:00']);
        $reported = $this->contact($team, 'c@example.com', [], 'complained');
        $reported->update(['status_reason' => 'Marked as spam', 'soft_bounce_count' => 2]);

        foreach ([$person, $left, $reported] as $contact) {
            $this->patch(route('email.recipients.update', [$team->slug, $contact]), ['name' => 'Ann Levy'])->assertSessionHasNoErrors();
            $this->assertSame('Ann Levy', $contact->fresh()->name);
        }

        $this->assertSame('subscribed', $person->fresh()->status);
        $this->assertSame('unsubscribed', $left->fresh()->status);
        $this->assertSame('2026-11-01 09:00:00', $left->fresh()->unsubscribed_at->toDateTimeString());
        $this->assertSame('complained', $reported->fresh()->status);
        $this->assertSame('Marked as spam', $reported->fresh()->status_reason);
        $this->assertSame(2, $reported->fresh()->soft_bounce_count);

        // Changing only the status keeps the name; a blank name clears it.
        $this->patch(route('email.recipients.update', [$team->slug, $person]), ['status' => 'unsubscribed'])->assertSessionHasNoErrors();
        $this->assertSame('Ann Levy', $person->fresh()->name);
        $this->assertSame('unsubscribed', $person->fresh()->status);
        $this->patch(route('email.recipients.update', [$team->slug, $person]), ['name' => ''])->assertSessionHasNoErrors();
        $this->assertNull($person->fresh()->name);

        $theirs = $this->contact(Team::factory()->create(), 'd@example.com');
        $this->patch(route('email.recipients.update', [$team->slug, $theirs]), ['name' => 'Mine'])->assertNotFound();
    }

    public function test_another_congregations_lists_cannot_be_touched(): void
    {
        [$team, $owner] = $this->owner();
        $otherTeam = Team::factory()->create();
        $theirs = $this->list($otherTeam, 'Theirs');
        $mine = $this->contact($team, 'a@example.com');

        $this->actingAs($owner)->patch(route('email.lists.update', [$team->slug, $theirs]), ['name' => 'Mine'])->assertNotFound();
        $this->actingAs($owner)->delete(route('email.lists.destroy', [$team->slug, $theirs]))->assertNotFound();
        $this->actingAs($owner)->put(route('email.lists.members.store', [$team->slug, $theirs, $mine]))->assertNotFound();
        $this->actingAs($owner)->post(route('email.recipients.store', $team->slug), ['entries' => 'b@example.com', 'list_id' => $theirs->id])->assertSessionHasErrors('list_id');
    }

    public function test_the_dashboard_says_when_a_scheduled_email_reaches_nobody(): void
    {
        [$team] = $this->owner();
        $this->readyToSend($team);
        $this->contact($team, 'a@example.com');
        $email = $this->email($team, ['name' => 'Board meeting']);
        $email->lists()->sync([$this->list($team, 'Board')->id]);

        $titles = collect(app(EmailDashboard::class)->handle($team)['attention'])->pluck('title');

        $this->assertContains('A scheduled email reaches nobody', $titles);
    }

    public function test_the_migration_puts_everyone_on_one_list_that_every_email_goes_to(): void
    {
        [$team] = $this->owner();
        $migration = require app_path('Modules/Email/database/migrations/2026_12_21_100000_add_email_lists.php');
        $migration->down();

        $a = DB::table('email_recipients')->insertGetId(['team_id' => $team->id, 'email' => 'a@example.com', 'status' => 'subscribed', 'unsubscribe_token' => 'token-a', 'created_at' => now(), 'updated_at' => now()]);
        $b = DB::table('email_recipients')->insertGetId(['team_id' => $team->id, 'email' => 'b@example.com', 'status' => 'unsubscribed', 'unsubscribe_token' => 'token-b', 'created_at' => now(), 'updated_at' => now()]);
        $emailId = DB::table('emails')->insertGetId(['team_id' => $team->id, 'name' => 'Weekly email', 'status' => 'scheduled', 'send_mode' => 'recurring', 'subject' => 'Hi', 'body' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);
        $emptyTeam = Team::factory()->create();

        $migration->up();

        $list = EmailList::query()->forTeam($team)->sole();
        $this->assertSame('Everyone', $list->name);
        $this->assertEqualsCanonicalizing([$a, $b], $list->recipients()->pluck('email_recipients.id')->all());
        $this->assertSame([$list->id], Email::query()->find($emailId)->lists()->pluck('email_lists.id')->all());
        $this->assertSame('unsubscribed', EmailRecipient::query()->find($b)->status);
        $this->assertSame(0, EmailList::query()->forTeam($emptyTeam)->count());
    }

    private function list(Team $team, string $name): EmailList
    {
        return EmailList::query()->create(['team_id' => $team->id, 'name' => $name]);
    }

    /**
     * @param  list<EmailList>  $lists
     */
    private function contact(Team $team, string $address, array $lists = [], string $status = 'subscribed'): EmailRecipient
    {
        $recipient = EmailRecipient::query()->create(['team_id' => $team->id, 'email' => $address, 'status' => $status]);

        foreach ($lists as $list) {
            $list->recipients()->attach($recipient->id);
        }

        return $recipient;
    }

    /**
     * A scheduled email, Sundays at 9:00.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function email(Team $team, array $attributes = []): Email
    {
        return Email::query()->create([
            'team_id' => $team->id,
            'name' => 'Weekly email',
            'status' => 'scheduled',
            'send_mode' => 'recurring',
            'subject' => 'Hello',
            'body' => 'Hello {{name}}',
            'send_days' => [0],
            'send_time' => '09:00',
            ...$attributes,
        ]);
    }

    /**
     * @param  list<int>  $listIds
     * @param  list<int>  $recipientIds
     */
    private function makeRun(Team $team, array $listIds, array $recipientIds = []): EmailRun
    {
        return EmailRun::query()->create([
            'team_id' => $team->id,
            'scheduled_for' => now(),
            'status' => 'sending',
            'subject' => 'Hello',
            'body' => 'Body',
            'list_ids' => $listIds,
            'recipient_ids' => $recipientIds,
        ]);
    }

    private function dispatchAt(string $local): void
    {
        $this->travelTo(CarbonImmutable::parse($local, 'America/New_York'));

        Team::query()->each(fn (Team $team) => $team->forceFill([
            ...TeamFactory::emailSendingAttributes(),
            'domain_checked_at' => now(),
        ])->save());

        $this->artisan('email:dispatch-due')->assertSuccessful();
    }

    private function readyToSend(Team $team): void
    {
        $team->forceFill(TeamFactory::emailSendingAttributes())->save();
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
