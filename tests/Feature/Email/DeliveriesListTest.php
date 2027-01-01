<?php

namespace Tests\Feature\Email;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\Email\Models\EmailDelivery;
use App\Modules\Email\Models\EmailRecipient;
use App\Modules\Email\Models\EmailRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveriesListTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private EmailRun $run;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create();
        $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->owner->switchTeam($this->team);
        $this->run = $this->newRun();
    }

    public function test_counts_and_retries_cover_the_whole_run_whatever_is_listed(): void
    {
        foreach (range(1, 28) as $number) {
            $this->delivery("sent{$number}@example.com", 'sent', $number);
        }

        $this->delivery('failed@example.com', 'failed', 40);
        $gone = $this->delivery('gone@example.com', 'failed', 41);
        $gone->recipient->update(['status' => 'bounced']);
        $other = $this->newRun();
        EmailDelivery::query()->create(['email_run_id' => $other->id, 'scheduled_at' => now(), 'status' => 'failed']);

        foreach ([[], ['status' => 'sent'], ['q' => 'nobody'], ['page' => 2]] as $query) {
            $props = $this->props($query);
            $this->assertSame(['pending' => 0, 'sent' => 28, 'bounced' => 0, 'failed' => 2, 'cancelled' => 0], $props['counts']);
            $this->assertSame(1, $props['retryable']);
        }

        $this->assertSame(30, $this->props()['deliveries']['total']);
        $this->assertCount(5, $this->props(['page' => 2])['deliveries']['data']);
        $this->assertListed(['status' => 'failed'], ['failed@example.com', 'gone@example.com']);
        $this->assertListed(['status' => 'failed', 'q' => 'gone'], ['gone@example.com']);
        $this->assertSame(30, $this->props(['status' => 'nonsense'])['deliveries']['total']);
    }

    public function test_deliveries_are_in_sending_order_unless_another_is_asked_for(): void
    {
        $this->delivery('b@example.com', 'sent', 2, sent: 9);
        $this->delivery('a@example.com', 'sent', 1, sent: 10);
        $this->delivery('c@example.com', 'pending', 3);

        $this->assertListed([], ['a@example.com', 'b@example.com', 'c@example.com']);
        $this->assertListed(['sort' => '-scheduled_at'], ['c@example.com', 'b@example.com', 'a@example.com']);
        // Not sent yet comes last either way.
        $this->assertListed(['sort' => 'sent_at'], ['b@example.com', 'a@example.com', 'c@example.com']);
        $this->assertListed(['sort' => '-sent_at'], ['a@example.com', 'b@example.com', 'c@example.com']);
    }

    public function test_deliveries_are_searched_by_the_persons_name_and_address(): void
    {
        $jane = $this->delivery('jane.doe@shalom.org', 'sent', 1, name: 'Jane Cohen');
        $this->delivery('john@example.com', 'sent', 2);
        EmailDelivery::query()->create(['email_run_id' => $this->run->id, 'scheduled_at' => now(), 'status' => 'sent']);

        $this->assertListed(['q' => 'cohen'], ['jane.doe@shalom.org']);
        $this->assertListed(['q' => 'jane.doe@shalom.org'], ['jane.doe@shalom.org']);
        $this->assertListed(['q' => 'shalom jane'], ['jane.doe@shalom.org']);
        $this->assertListed(['q' => 'ohe'], ['jane.doe@shalom.org']);

        $jane->recipient->update(['name' => 'Jane Levi']);
        $this->assertListed(['q' => 'cohen'], []);
        $this->assertListed(['q' => 'levi'], ['jane.doe@shalom.org']);

        $this->assertSame(['email', 'id', 'name', 'status'], collect($this->props(['q' => 'levi'])['deliveries']['data'][0]['recipient'])->keys()->sort()->values()->all());
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $emails
     */
    private function assertListed(array $query, array $emails): void
    {
        $this->assertSame($emails, array_column(array_column($this->props($query)['deliveries']['data'], 'recipient'), 'email'), (string) json_encode($query));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->get(route('email.runs.show', [$this->team->slug, $this->run, ...$query]))
            ->assertOk()
            ->inertiaProps();
    }

    private function newRun(): EmailRun
    {
        return EmailRun::query()->create([
            'team_id' => $this->team->id,
            'scheduled_for' => now(),
            'status' => 'completed',
            'subject' => 'Hello',
            'body' => 'Body',
        ]);
    }

    private function delivery(string $email, string $status, int $minute, ?int $sent = null, ?string $name = null): EmailDelivery
    {
        $recipient = EmailRecipient::query()->create(['team_id' => $this->team->id, 'email' => $email, 'name' => $name, 'status' => 'subscribed']);

        return EmailDelivery::query()->create([
            'email_run_id' => $this->run->id,
            'email_recipient_id' => $recipient->id,
            'scheduled_at' => now()->startOfDay()->addMinutes($minute),
            'sent_at' => $sent === null ? null : now()->startOfDay()->addMinutes($sent),
            'status' => $status,
        ]);
    }
}
