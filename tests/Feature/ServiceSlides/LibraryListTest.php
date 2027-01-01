<?php

namespace Tests\Feature\ServiceSlides;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use App\Modules\ServiceSlides\Actions\SlideFiles;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\SlideSource;
use App\Modules\ServiceSlides\Models\SlideTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LibraryListTest extends TestCase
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

    public function test_items_come_in_pages_by_title(): void
    {
        foreach (range(30, 1) as $number) {
            $this->item(sprintf('Song %02d', $number));
        }

        $this->item('Elsewhere', team: Team::factory()->create());

        $this->assertSame(30, $this->props()['sources']['total']);
        $this->assertSame('Song 01', $this->props()['sources']['data'][0]['title']);
        $this->assertListed(['page' => 2], ['Song 26', 'Song 27', 'Song 28', 'Song 29', 'Song 30']);
    }

    public function test_items_are_sorted_by_when_they_were_used_or_added(): void
    {
        $this->travelTo('2026-11-03 12:00');
        $amazing = $this->item('Amazing');
        $this->travelTo('2026-11-01 12:00');
        $blessed = $this->item('Blessed');
        $this->travelTo('2026-11-02 12:00');
        $this->item('Come');
        $this->item('Also Unused');
        $this->useOn('2026-10-03', $amazing);
        $this->useOn('2026-10-10', $blessed);
        $this->useOn('2026-09-05', $blessed);

        // Never used comes last either way, by title.
        $this->assertListed(['sort' => '-last_used_on'], ['Blessed', 'Amazing', 'Also Unused', 'Come']);
        $this->assertListed(['sort' => 'last_used_on'], ['Amazing', 'Blessed', 'Also Unused', 'Come']);
        $this->assertListed(['sort' => '-created_at'], ['Amazing', 'Also Unused', 'Come', 'Blessed']);
        $this->assertListed(['sort' => 'slide_text'], ['Also Unused', 'Amazing', 'Blessed', 'Come']);
        $this->assertStringStartsWith('2026-10-10', $this->props(['q' => 'blessed'])['sources']['data'][0]['last_used_on']);
    }

    public function test_named_matches_come_before_slide_text_in_any_order(): void
    {
        $this->item('Amazing', [['Title'], ['Your grace is enough']]);
        $this->item('Grace Alone', [['Hallelujah']]);
        $this->item('Zion', [['Hallelujah']], aliases: ['Song of grace']);
        $this->item('Yeshua', [['Hallelujah']], author: 'Grace Cohen');
        $this->item('Other', [['Nothing here']]);

        $this->assertListed(['q' => 'grace'], ['Grace Alone', 'Yeshua', 'Zion', 'Amazing']);
        $this->assertListed(['q' => 'grace', 'sort' => '-title'], ['Zion', 'Yeshua', 'Grace Alone', 'Amazing']);

        $found = array_column($this->props(['q' => 'grace'])['sources']['data'], 'slide_match', 'title');
        $this->assertSame(['slide' => 2, 'excerpt' => 'Your grace is enough'], $found['Amazing']);
        $this->assertNull($found['Grace Alone']);

        // Words on slides can come in any order, and need three letters.
        $this->assertListed(['q' => 'enough grace'], ['Amazing']);
        $this->assertListed(['q' => 'gr'], ['Grace Alone', 'Yeshua', 'Zion']);
        $this->assertListed(['q' => '%'], []);
    }

    public function test_kind_and_archived_narrow_the_list_and_a_search(): void
    {
        $this->item('Grace Song');
        $this->item('Grace Prayer', kind: 'liturgy');
        $this->item('Old Grace', archived: true);

        $this->assertListed([], ['Grace Prayer', 'Grace Song']);
        $this->assertListed(['kind' => 'liturgy'], ['Grace Prayer']);
        $this->assertListed(['kind' => 'nonsense'], ['Grace Prayer', 'Grace Song']);
        $this->assertListed(['archived' => '1'], ['Grace Prayer', 'Grace Song', 'Old Grace']);
        $this->assertListed(['archived' => '1', 'q' => 'old'], ['Old Grace']);
        $this->assertListed(['q' => 'old'], []);
    }

    /**
     * @param  array<string, string|int>  $query
     * @param  list<string>  $titles
     */
    private function assertListed(array $query, array $titles): void
    {
        $this->assertSame($titles, array_column($this->props($query)['sources']['data'], 'title'), (string) json_encode($query));
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, mixed>
     */
    private function props(array $query = []): array
    {
        return $this->actingAs($this->owner)
            ->get(route('service-slides.library', [$this->team->slug, ...$query]))
            ->assertOk()
            ->inertiaProps();
    }

    /**
     * @param  list<list<string>>  $slides
     * @param  list<string>  $aliases
     */
    private function item(string $title, array $slides = [['Slide']], string $kind = 'song', bool $archived = false, array $aliases = [], ?string $author = null, ?Team $team = null): SlideSource
    {
        $source = SlideSource::query()->create([
            'team_id' => ($team ?? $this->team)->id,
            'kind' => $kind,
            'title' => $title,
            'author' => $author,
            'original_path' => 'slides/item.odp',
            'file_path' => 'slides/item.odp',
            'slide_count' => count($slides),
            'archived' => $archived,
            ...app(SlideFiles::class)->slideTextAttributes(array_map(fn (array $lines) => ['lines' => $lines], $slides)),
        ]);

        foreach ($aliases as $alias) {
            $source->aliases()->create(['alias' => $alias]);
        }

        return $source;
    }

    private function useOn(string $date, SlideSource $source): void
    {
        $template = SlideTemplate::query()->firstOrCreate(['team_id' => $this->team->id, 'name' => 'Music'], ['file_path' => 'templates/t.odp']);
        $service = Service::query()->create(['team_id' => $this->team->id, 'service_date' => $date, 'title' => 'Service']);
        $deck = $service->decks()->create(['slide_template_id' => $template->id, 'name' => 'Music', 'position' => 0, 'status' => 'draft']);
        $deck->entries()->create(['position' => 0, 'entry_type' => 'source', 'slide_source_id' => $source->id]);
    }
}
