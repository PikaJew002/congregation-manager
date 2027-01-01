<?php

namespace Tests\Feature\ServiceSlides;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\SlideSource;
use App\Modules\ServiceSlides\Models\SlideTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HistoryListTest extends TestCase
{
    use RefreshDatabase;

    private Team $team;

    private User $owner;

    private SlideTemplate $tracked;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->owner = User::factory()->create();
        $this->team = Team::factory()->create();
        $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
        $this->owner->switchTeam($this->team);
        $this->tracked = $this->template($this->team, 'Music', true);
    }

    public function test_items_are_counted_by_service_date_and_sorted(): void
    {
        $kumi = $this->song('Kumi Ori');
        $trees = $this->song('Trees of the Field');
        $amazing = $this->song('Amazing Grace');
        $unused = $this->song('Never Sung');
        // Twice on one date is one use.
        $this->service('2026-11-07', [$kumi, $kumi, $trees]);
        $this->service('2026-11-14', [$kumi]);
        $this->service('2026-10-03', [$amazing]);
        // Decks of templates that do not track history are left out.
        $this->service('2026-11-21', [$unused], $this->template($this->team, 'Liturgy', false));
        $other = Team::factory()->create();
        $this->service('2026-11-07', [$this->song('Elsewhere', $other)], $this->template($other, 'Music', true), $other);

        $this->assertItems([], ['Kumi Ori', 'Amazing Grace', 'Trees of the Field'], '-count');
        $this->assertItems(['sort' => 'count'], ['Amazing Grace', 'Trees of the Field', 'Kumi Ori'], 'count');
        $this->assertItems(['sort' => '-last_used'], ['Kumi Ori', 'Trees of the Field', 'Amazing Grace'], '-last_used');
        $this->assertItems(['sort' => 'first_used'], ['Amazing Grace', 'Kumi Ori', 'Trees of the Field'], 'first_used');
        $this->assertItems(['sort' => 'title'], ['Amazing Grace', 'Kumi Ori', 'Trees of the Field'], 'title');
        $this->assertItems(['sort' => 'service_date'], ['Kumi Ori', 'Amazing Grace', 'Trees of the Field'], '-count');

        $this->assertSame(
            ['id' => $kumi->id, 'title' => 'Kumi Ori', 'kind' => 'song', 'archived' => false, 'count' => 2, 'first_used' => '2026-11-07', 'last_used' => '2026-11-14'],
            $this->props()['items']['data'][0],
        );
    }

    public function test_items_are_searched_by_title_and_alias(): void
    {
        $kumi = $this->song('Kumi Ori');
        $kumi->aliases()->create(['alias' => 'Arise, Shine']);
        $this->service('2026-11-07', [$kumi, $this->song('100% Yours')]);

        $this->assertItems(['q' => 'ori kumi'], ['Kumi Ori'], '-count');
        $this->assertItems(['q' => 'shine'], ['Kumi Ori'], '-count');
        $this->assertItems(['q' => '%'], ['100% Yours'], '-count');
        $this->assertItems(['q' => 'nothing'], [], '-count');
    }

    public function test_services_are_found_by_date_title_or_what_was_used(): void
    {
        $kumi = $this->song('Kumi Ori');
        $hidden = $this->song('Hidden');
        $this->service('2026-11-07', [$kumi]);
        $second = $this->service('2026-11-14', [$this->song('Trees of the Field')]);
        $this->deck($second, [$hidden], $this->template($this->team, 'Liturgy', false));
        $this->service('2026-11-21', [$hidden], $this->template($this->team, 'Notes', false));

        $this->assertServices([], ['2026-11-14', '2026-11-07']);
        $this->assertServices(['sort' => 'service_date'], ['2026-11-07', '2026-11-14']);
        $this->assertServices(['q' => 'nov 7'], ['2026-11-07']);
        $this->assertServices(['q' => 'kumi'], ['2026-11-07']);
        $this->assertServices(['q' => 'shabbat'], ['2026-11-14', '2026-11-07']);
        // Only in a deck the page does not show.
        $this->assertServices(['q' => 'hidden'], []);
        $this->assertServices(['q' => 'nov 21'], []);
    }

    public function test_both_views_come_in_pages(): void
    {
        foreach (range(1, 30) as $number) {
            $this->service(now()->subWeeks($number)->toDateString(), [$this->song("Song {$number}")]);
        }

        foreach ([['items', []], ['services', ['view' => 'dates']]] as [$list, $query]) {
            $ids = [...$this->props($query)[$list]['data'], ...$this->props([...$query, 'page' => 2])[$list]['data']];
            $this->assertCount(30, array_unique(array_column($ids, 'id')), $list);
        }
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $titles
     */
    private function assertItems(array $query, array $titles, string $sort): void
    {
        $props = $this->props($query);
        $this->assertSame($titles, array_column($props['items']['data'], 'title'), (string) json_encode($query));
        $this->assertSame($sort, $props['sort']);
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $dates
     */
    private function assertServices(array $query, array $dates): void
    {
        $this->assertSame($dates, array_column($this->props(['view' => 'dates', ...$query])['services']['data'], 'service_date'), (string) json_encode($query));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->get(route('service-slides.history', [$this->team->slug, ...$query]))
            ->assertOk()
            ->inertiaProps();
    }

    private function template(Team $team, string $name, bool $tracked): SlideTemplate
    {
        return SlideTemplate::query()->create(['team_id' => $team->id, 'name' => $name, 'file_path' => 'templates/t.odp', 'is_history_tracked' => $tracked]);
    }

    private function song(string $title, ?Team $team = null): SlideSource
    {
        return SlideSource::query()->create([
            'team_id' => ($team ?? $this->team)->id,
            'kind' => 'song',
            'title' => $title,
            'original_path' => 'slides/s.odp',
            'file_path' => 'slides/s.odp',
            'slide_count' => 1,
        ]);
    }

    /**
     * @param  list<SlideSource>  $songs
     */
    private function service(string $date, array $songs, ?SlideTemplate $template = null, ?Team $team = null): Service
    {
        $service = Service::query()->create(['team_id' => ($team ?? $this->team)->id, 'service_date' => $date, 'title' => 'Shabbat Morning Service']);
        $this->deck($service, $songs, $template ?? $this->tracked);

        return $service;
    }

    /**
     * @param  list<SlideSource>  $songs
     */
    private function deck(Service $service, array $songs, SlideTemplate $template): void
    {
        $deck = $service->decks()->create(['slide_template_id' => $template->id, 'name' => $template->name, 'position' => 0, 'status' => 'draft']);

        foreach ($songs as $position => $song) {
            $deck->entries()->create(['position' => $position, 'entry_type' => 'source', 'slide_source_id' => $song->id]);
        }
    }
}
