<?php

namespace Tests\Feature\Email;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\Email\Models\Email;
use App\Modules\Email\Models\EmailRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SentPageTest extends TestCase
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

    public function test_sends_are_newest_first_unless_another_order_is_asked_for(): void
    {
        $email = $this->email('Weekly');
        $this->send($email, 'Beta', '2026-11-05 14:00:00');
        $this->send($email, 'Alpha', '2026-11-12 14:00:00');
        $this->send($email, 'Gamma', '2026-10-29 14:00:00');

        $this->assertListed([], ['Alpha', 'Beta', 'Gamma'], '-scheduled_for');
        $this->assertListed(['sort' => 'scheduled_for'], ['Gamma', 'Beta', 'Alpha'], 'scheduled_for');
        $this->assertListed(['sort' => '-subject'], ['Gamma', 'Beta', 'Alpha'], '-subject');
        $this->assertListed(['sort' => 'body'], ['Alpha', 'Beta', 'Gamma'], '-scheduled_for');
    }

    public function test_every_send_can_be_reached_with_its_counts(): void
    {
        $email = $this->email('Weekly');

        foreach (range(1, 60) as $number) {
            $run = $this->send($email, "Send {$number}", now()->subDays($number)->toDateTimeString());
        }

        $run->deliveries()->create(['scheduled_at' => now(), 'status' => 'sent']);
        $run->deliveries()->create(['scheduled_at' => now(), 'status' => 'failed']);

        $runs = $this->runs(['page' => 3]);
        $last = $runs['data'][9];

        $this->assertSame(60, $runs['total']);
        $this->assertCount(10, $runs['data']);
        $this->assertSame(['Send 60', 'Weekly', 2, 1, 1], [$last['subject'], $last['email']['name'], $last['deliveries_count'], $last['sent_count'], $last['failed_count']]);
        $this->assertArrayNotHasKey('search_text', $last);
    }

    public function test_sends_are_searched_by_email_subject_and_send_date(): void
    {
        $shabbat = $this->email('Shabbat invite');
        $newsletter = $this->email('Newsletter');
        // 8 PM on November 12 in New York is already the 13th in UTC.
        $this->send($shabbat, 'Join us on Zoom', '2026-11-13 01:00:00');
        $this->send($newsletter, 'Hanukkah schedule', '2026-12-01 15:00:00');
        $other = Team::factory()->create();
        $this->send($this->email('Shabbat invite', $other), 'Elsewhere', '2026-11-12 15:00:00', $other);

        $this->assertListed(['q' => 'shabbat nov 12'], ['Join us on Zoom'], '-scheduled_for');
        $this->assertListed(['q' => '11/12/2026'], ['Join us on Zoom'], '-scheduled_for');
        $this->assertListed(['q' => 'nov 13'], [], '-scheduled_for');
        $this->assertListed(['q' => 'hanuk'], ['Hanukkah schedule'], '-scheduled_for');
        $this->assertListed(['q' => '2026', 'sort' => 'scheduled_for'], ['Join us on Zoom', 'Hanukkah schedule'], 'scheduled_for');
    }

    public function test_search_follows_the_emails_name_and_the_time_zone(): void
    {
        $email = $this->email('Shabbat invite');
        $run = $this->send($email, 'Join us', '2026-11-13 01:00:00');
        $updated = $run->fresh()->updated_at;
        $this->travel(1)->hours();

        $email->update(['name' => 'Weekly letter']);
        $this->assertListed(['q' => 'shabbat'], [], '-scheduled_for');
        $this->assertListed(['q' => 'weekly letter'], ['Join us'], '-scheduled_for');

        $this->team->update(['timezone' => 'Asia/Jerusalem']);
        $this->assertListed(['q' => 'weekly nov 13'], ['Join us'], '-scheduled_for');

        $email->delete();
        $this->assertListed(['q' => 'weekly'], [], '-scheduled_for');
        $this->assertListed(['q' => 'deleted join'], ['Join us'], '-scheduled_for');
        $this->assertNull($run->fresh()->email_id);
        $this->assertEquals($updated, $run->fresh()->updated_at);
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $subjects
     */
    private function assertListed(array $query, array $subjects, string $sort): void
    {
        $this->assertSame($subjects, array_column($this->runs($query)['data'], 'subject'), (string) json_encode($query));
        $this->assertSame($sort, $this->actingAs($this->owner)->get(route('email.runs', [$this->team->slug, ...$query]))->inertiaProps('sort'));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function runs(array $query): array
    {
        return $this->actingAs($this->owner)
            ->get(route('email.runs', [$this->team->slug, ...$query]))
            ->assertOk()
            ->inertiaProps('runs');
    }

    private function email(string $name, ?Team $team = null): Email
    {
        return Email::query()->create([
            'team_id' => ($team ?? $this->team)->id,
            'name' => $name,
            'status' => 'scheduled',
            'send_mode' => 'recurring',
            'subject' => 'Subject',
            'body' => 'Body',
        ]);
    }

    private function send(Email $email, string $subject, string $at, ?Team $team = null): EmailRun
    {
        return EmailRun::query()->create([
            'team_id' => ($team ?? $this->team)->id,
            'email_id' => $email->id,
            'scheduled_for' => $at,
            'status' => 'completed',
            'subject' => $subject,
            'body' => 'Body',
        ]);
    }
}
