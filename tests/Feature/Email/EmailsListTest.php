<?php

namespace Tests\Feature\Email;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\Email\Models\Email;
use App\Modules\Email\Models\EmailRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmailsListTest extends TestCase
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

    public function test_emails_come_in_pages_by_name(): void
    {
        $this->assertFalse($this->props()['hasEmails']);

        foreach (range(27, 1) as $number) {
            $this->email(sprintf('Email %02d', $number));
        }

        $this->email('Elsewhere', team: Team::factory()->create());

        $this->assertSame(27, $this->props()['emails']['total']);
        $this->assertSame('Email 01', $this->props()['emails']['data'][0]['name']);
        $this->assertListed(['page' => 2], ['Email 26', 'Email 27']);
    }

    public function test_emails_are_sorted_by_when_they_were_last_sent(): void
    {
        $this->email('Never');
        $this->sent($this->email('Often'), '2026-11-01 09:00', '2026-11-15 09:00');
        $this->sent($this->email('Once'), '2026-11-08 09:00');

        $this->assertListed([], ['Never', 'Often', 'Once']);
        $this->assertListed(['sort' => '-last_sent_at'], ['Often', 'Once', 'Never']);
        $this->assertListed(['sort' => 'last_sent_at'], ['Once', 'Often', 'Never']);
        $this->assertListed(['sort' => 'body'], ['Never', 'Often', 'Once']);

        $sent = array_column($this->props()['emails']['data'], 'last_sent_at', 'name');
        $this->assertSame(['Never' => null, 'Often' => '2026-11-15T09:00:00+00:00', 'Once' => '2026-11-08T09:00:00+00:00'], $sent);
    }

    public function test_drafts_come_first_in_any_order(): void
    {
        $this->sent($this->email('Alef'), '2026-11-01 09:00');
        $this->email('Bet');
        $this->email('Yod', attributes: ['status' => 'draft']);
        $this->sent($this->email('Zayin', attributes: ['status' => 'draft']), '2026-10-01 09:00');

        $this->assertListed([], ['Yod', 'Zayin', 'Alef', 'Bet']);
        $this->assertListed(['sort' => '-name'], ['Zayin', 'Yod', 'Bet', 'Alef']);
        $this->assertListed(['sort' => '-last_sent_at'], ['Zayin', 'Yod', 'Alef', 'Bet']);
        $this->assertListed(['view' => 'recurring'], ['Yod', 'Zayin', 'Alef', 'Bet']);
    }

    public function test_emails_are_searched_by_name_and_subject_within_a_view(): void
    {
        $this->email('Shabbat invite', 'Join us on Zoom');
        $this->email('Newsletter', '100% kosher news', ['send_mode' => 'once', 'status' => 'sent']);
        $this->email('Zoom reminder', 'Soon', ['status' => 'draft']);

        $this->assertListed(['q' => 'zoom'], ['Zoom reminder', 'Shabbat invite']);
        $this->assertListed(['q' => 'zoom shabbat'], ['Shabbat invite']);
        $this->assertListed(['q' => '%'], ['Newsletter']);
        $this->assertListed(['q' => 'nothing'], []);
        $this->assertTrue($this->props(['q' => 'nothing'])['hasEmails']);

        $this->assertListed(['view' => 'recurring'], ['Zoom reminder', 'Shabbat invite']);
        $this->assertListed(['view' => 'once'], ['Newsletter']);
        $this->assertListed(['view' => 'draft'], ['Zoom reminder']);
        $this->assertListed(['view' => 'draft', 'q' => 'shabbat'], []);
        $this->assertListed(['view' => 'nonsense'], ['Zoom reminder', 'Newsletter', 'Shabbat invite']);
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $names
     */
    private function assertListed(array $query, array $names): void
    {
        $this->assertSame($names, array_column($this->props($query)['emails']['data'], 'name'), (string) json_encode($query));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->get(route('email.index', [$this->team->slug, ...$query]))
            ->assertOk()
            ->inertiaProps();
    }

    /**
     * @param  array<string, string>  $attributes
     */
    private function email(string $name, string $subject = 'Hello', array $attributes = [], ?Team $team = null): Email
    {
        return Email::query()->create(['team_id' => ($team ?? $this->team)->id, 'name' => $name, 'status' => 'scheduled', 'send_mode' => 'recurring', 'subject' => $subject, 'body' => 'Body', ...$attributes]);
    }

    private function sent(Email $email, string ...$times): void
    {
        foreach ($times as $time) {
            EmailRun::query()->create(['team_id' => $email->team_id, 'email_id' => $email->id, 'scheduled_for' => $time, 'status' => 'completed', 'subject' => 'Hello', 'body' => 'Body']);
        }
    }
}
