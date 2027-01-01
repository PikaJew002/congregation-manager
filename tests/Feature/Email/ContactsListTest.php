<?php

namespace Tests\Feature\Email;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\Email\Models\EmailList;
use App\Modules\Email\Models\EmailRecipient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactsListTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create();
        $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->owner->switchTeam($this->team);
    }

    public function test_contacts_come_in_pages_and_the_counts_cover_all_of_them(): void
    {
        foreach (range(1, 30) as $number) {
            $this->contact(sprintf('p%02d@example.com', $number), status: $number > 28 ? 'unsubscribed' : 'subscribed');
        }

        $this->contact('elsewhere@example.com', team: Team::factory()->create());

        $this->assertCount(25, $this->props()['recipients']['data']);
        $this->assertListed(['page' => 2], ['p26@example.com', 'p27@example.com', 'p28@example.com', 'p29@example.com', 'p30@example.com']);

        foreach ([[], ['page' => 2], ['q' => 'nobody'], ['list' => 'none']] as $query) {
            $this->assertSame(['total' => 30, 'subscribed' => 28], $this->props($query)['counts']);
        }
    }

    public function test_contacts_are_sorted_by_address_unless_another_order_is_asked_for(): void
    {
        $this->travelTo('2026-11-03 12:00');
        $this->contact('a@example.com');
        $this->travelTo('2026-11-01 12:00');
        $this->contact('b@example.com', 'Zoe');
        $this->travelTo('2026-11-02 12:00');
        $this->contact('c@example.com', 'Ann');

        $this->assertListed([], ['a@example.com', 'b@example.com', 'c@example.com']);
        $this->assertListed(['sort' => '-created_at'], ['a@example.com', 'c@example.com', 'b@example.com']);
        // Contacts with no name come last either way.
        $this->assertListed(['sort' => 'name'], ['c@example.com', 'b@example.com', 'a@example.com']);
        $this->assertListed(['sort' => '-name'], ['b@example.com', 'c@example.com', 'a@example.com']);
        $this->assertListed(['sort' => 'unsubscribe_token'], ['a@example.com', 'b@example.com', 'c@example.com']);
    }

    public function test_contacts_are_searched_by_words_or_any_part_of_a_name_or_address(): void
    {
        $this->contact('bobsmith@example.com', 'Bob');
        $this->contact('jane_doe@example.com', 'Jane Cohen');
        $this->contact('other@example.com');
        $this->contact('bobsmith@example.com', team: Team::factory()->create());

        $this->assertListed(['q' => 'smith'], ['bobsmith@example.com']);
        $this->assertListed(['q' => 'SMITH@example'], ['bobsmith@example.com']);
        $this->assertListed(['q' => 'ohen'], ['jane_doe@example.com']);
        $this->assertListed(['q' => 'cohen jane'], ['jane_doe@example.com']);
        $this->assertListed(['q' => 'e_d'], ['jane_doe@example.com']);
        $this->assertListed(['q' => 'nobody'], []);
    }

    public function test_contacts_are_filtered_by_list(): void
    {
        $board = EmailList::query()->create(['team_id' => $this->team->id, 'name' => 'Board']);
        $theirs = EmailList::query()->create(['team_id' => Team::factory()->create()->id, 'name' => 'Theirs']);
        $board->recipients()->attach($this->contact('on@example.com'));
        $board->recipients()->attach($this->contact('left@example.com'), ['unsubscribed_at' => now()]);
        $this->contact('none@example.com');
        $all = ['left@example.com', 'none@example.com', 'on@example.com'];

        // People who left still show, crossed out, so they can be put back.
        $this->assertListed(['list' => $board->id], ['left@example.com', 'on@example.com']);
        $this->assertListed(['list' => $board->id, 'q' => 'left'], ['left@example.com']);
        $this->assertListed(['list' => 'none'], ['none@example.com']);
        $this->assertSame($board->id, $this->props(['list' => $board->id])['list']);

        foreach ([$theirs->id, 'nonsense', 999999] as $list) {
            $this->assertListed(['list' => $list], $all);
            $this->assertNull($this->props(['list' => $list])['list']);
        }

        $board->delete();
        $this->assertListed(['list' => $board->id], $all);
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $emails
     */
    private function assertListed(array $query, array $emails): void
    {
        $this->assertSame($emails, array_column($this->props($query)['recipients']['data'], 'email'), (string) json_encode($query));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->get(route('email.recipients', [$this->team->slug, ...$query]))
            ->assertOk()
            ->inertiaProps();
    }

    private function contact(string $email, ?string $name = null, string $status = 'subscribed', ?Team $team = null): EmailRecipient
    {
        return EmailRecipient::query()->create(['team_id' => ($team ?? $this->team)->id, 'email' => $email, 'name' => $name, 'status' => $status]);
    }
}
