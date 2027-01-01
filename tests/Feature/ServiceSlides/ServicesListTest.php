<?php

namespace Tests\Feature\ServiceSlides;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\ServiceSlides\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServicesListTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create(['timezone' => 'Pacific/Honolulu']);
        $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->owner->switchTeam($this->team);
    }

    public function test_services_are_newest_first_unless_another_order_is_asked_for(): void
    {
        $this->service('2026-11-07', 'Shabbat Morning Service');
        $this->service('2026-09-21', 'Yom Kippur Service');
        $this->service('2026-11-14', 'Baptism');

        $this->assertListed([], ['2026-11-14', '2026-11-07', '2026-09-21'], '-service_date');
        $this->assertListed(['sort' => 'service_date'], ['2026-09-21', '2026-11-07', '2026-11-14'], 'service_date');
        $this->assertListed(['sort' => 'title'], ['2026-11-14', '2026-11-07', '2026-09-21'], 'title');
        $this->assertListed(['sort' => 'notes'], ['2026-11-14', '2026-11-07', '2026-09-21'], '-service_date');
    }

    public function test_services_come_in_pages(): void
    {
        foreach (range(1, 30) as $number) {
            $this->service(now()->subWeeks($number)->toDateString(), 'Shabbat Morning Service');
        }

        $first = $this->services(['sort' => 'title']);
        $second = $this->services(['sort' => 'title', 'page' => 2]);

        $this->assertSame(30, $first['total']);
        $this->assertCount(30, array_unique(array_column([...$first['data'], ...$second['data']], 'id')));
        $this->assertArrayHasKey('decks', $first['data'][0]);
        $this->assertArrayNotHasKey('search_text', $first['data'][0]);
    }

    public function test_services_are_searched_by_title_and_date(): void
    {
        $shabbat = $this->service('2026-11-21', 'Shabbat Morning Service');
        $this->service('2026-11-02', 'Thanksgiving gathering');
        $other = Team::factory()->create();
        Service::query()->create(['team_id' => $other->id, 'service_date' => '2026-11-21', 'title' => 'Elsewhere']);

        // The day is as written, even for a congregation far behind UTC.
        $this->assertListed(['q' => 'nov 21'], ['2026-11-21'], '-service_date');
        $this->assertListed(['q' => 'nov 20'], [], '-service_date');
        $this->assertListed(['q' => '11/2/2026'], ['2026-11-02'], '-service_date');
        $this->assertListed(['q' => 'shab saturday 2026'], ['2026-11-21'], '-service_date');
        $this->assertListed(['q' => '2026', 'sort' => 'service_date'], ['2026-11-02', '2026-11-21'], 'service_date');

        $shabbat->update(['title' => 'Shabbat Shira']);
        $this->assertListed(['q' => 'morning'], [], '-service_date');
        $this->assertListed(['q' => 'shira'], ['2026-11-21'], '-service_date');
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $dates
     */
    private function assertListed(array $query, array $dates, string $sort): void
    {
        $this->assertSame($dates, array_column($this->services($query)['data'], 'service_date'), (string) json_encode($query));
        $this->assertSame($sort, $this->actingAs($this->owner)->get(route('service-slides.services', [$this->team->slug, ...$query]))->inertiaProps('sort'));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function services(array $query): array
    {
        return $this->actingAs($this->owner)
            ->get(route('service-slides.services', [$this->team->slug, ...$query]))
            ->assertOk()
            ->inertiaProps('services');
    }

    private function service(string $date, string $title): Service
    {
        return Service::query()->create(['team_id' => $this->team->id, 'service_date' => $date, 'title' => $title]);
    }
}
