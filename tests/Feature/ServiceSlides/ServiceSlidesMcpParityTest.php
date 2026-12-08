<?php

namespace Tests\Feature\ServiceSlides;

use App\Enums\TeamRole;
use App\Mcp\CongregationServer;
use App\Models\Team;
use App\Models\User;
use App\Modules\ServiceSlides\Jobs\GenerateServiceDeck;
use App\Modules\ServiceSlides\Mcp\Tools\DeleteService;
use App\Modules\ServiceSlides\Mcp\Tools\GenerateDeck;
use App\Modules\ServiceSlides\Mcp\Tools\GetService;
use App\Modules\ServiceSlides\Mcp\Tools\GetSlideHistory;
use App\Modules\ServiceSlides\Mcp\Tools\ListServices;
use App\Modules\ServiceSlides\Mcp\Tools\SearchLibrary;
use App\Modules\ServiceSlides\Mcp\Tools\UpdateDeck;
use App\Modules\ServiceSlides\Mcp\Tools\UpdateLibraryItem;
use App\Modules\ServiceSlides\Mcp\Tools\UpdateService;
use App\Modules\ServiceSlides\Mcp\Tools\UpdateTemplate;
use App\Modules\ServiceSlides\Mcp\Tools\UpsertServiceDeck;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\ServiceDeck;
use App\Modules\ServiceSlides\Models\SlideSource;
use App\Modules\ServiceSlides\Models\SlideTemplate;
use App\Modules\ServiceSlides\Support\OdpInspector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Mcp\Server\Tool;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The MCP tools can do what the slide pages can: list the whole library, edit library items and templates, and
 * edit, generate, and remove services and decks.
 */
class ServiceSlidesMcpParityTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_empty_search_lists_every_item_a_page_at_a_time(): void
    {
        [$team, $owner] = $this->agent();
        $this->source($team, 'Archived Song', archived: true);
        $this->source($team, 'Shema', kind: 'liturgy', format: 'pptx');

        foreach (range(1, 25) as $number) {
            $this->source($team, sprintf('Song %02d', $number));
        }

        $first = $this->tool($owner, SearchLibrary::class, ['query' => '']);
        $this->assertCount(25, $first['items']);
        $this->assertSame('Shema', $first['items'][0]['title']);
        $this->assertArrayNotHasKey('match', $first['items'][0]);
        $this->assertArrayHasKey('nextCursor', $first);

        $second = $this->tool($owner, SearchLibrary::class, ['cursor' => $first['nextCursor']]);
        $this->assertSame(['Song 25'], array_column($second['items'], 'title'));
        $this->assertArrayNotHasKey('nextCursor', $second);

        $songs = $this->tool($owner, SearchLibrary::class, ['kind' => 'liturgy']);
        $this->assertSame(['Shema'], array_column($songs['items'], 'title'));

        $withArchived = $this->tool($owner, SearchLibrary::class, ['archived' => true]);
        $this->assertSame('Archived Song', $withArchived['items'][0]['title']);
        $this->assertTrue($withArchived['items'][0]['archived']);

        CongregationServer::actingAs($owner)
            ->tool(SearchLibrary::class, ['archived' => true, 'cursor' => $first['nextCursor']])
            ->assertHasErrors(['That cursor is not valid for this search.']);
    }

    public function test_a_library_item_can_be_edited_archived_and_restored(): void
    {
        [$team, $owner] = $this->agent();
        $source = $this->source($team, 'Kumi Ori');
        $source->aliases()->create(['alias' => 'Old Name']);

        $updated = $this->tool($owner, UpdateLibraryItem::class, [
            'id' => $source->id,
            'title' => 'Kumi Ori Ki Va',
            'author' => 'Shlomo Carlebach',
            'notes' => '',
            'add_aliases' => ['Arise'],
            'remove_aliases' => ['Old Name'],
        ]);

        $this->assertSame('Kumi Ori Ki Va', $updated['title']);
        $this->assertSame('Shlomo Carlebach', $updated['author']);
        $this->assertSame(['Arise'], $updated['aliases']);

        $this->assertTrue($this->tool($owner, UpdateLibraryItem::class, ['id' => $source->id, 'archived' => true])['archived']);
        $this->source($team, 'Kumi Ori Ki Va');

        CongregationServer::actingAs($owner)
            ->tool(UpdateLibraryItem::class, ['id' => $source->id, 'archived' => false])
            ->assertHasErrors();
        $this->assertTrue($source->fresh()?->archived);

        CongregationServer::actingAs($owner)
            ->tool(UpdateLibraryItem::class, ['id' => $source->id])
            ->assertHasErrors();

        [$otherTeam] = $this->owner();
        CongregationServer::actingAs($owner)
            ->tool(UpdateLibraryItem::class, ['id' => $this->source($otherTeam, 'Elsewhere')->id, 'title' => 'Mine'])
            ->assertHasErrors(['No library item with that id in this congregation.']);
    }

    public function test_a_template_can_be_renamed_and_its_slides_relabeled(): void
    {
        [$team, $owner] = $this->agent();
        $template = $this->template($team);
        $index = $template->slides()->orderBy('slide_index')->value('slide_index');

        $updated = $this->tool($owner, UpdateTemplate::class, [
            'template' => 'Music',
            'name' => 'Shabbat Music',
            'is_history_tracked' => false,
            'slides' => [['index' => $index, 'label' => 'Welcome', 'role' => 'intro']],
        ]);

        $this->assertSame('Shabbat Music', $updated['name']);
        $this->assertFalse($updated['is_history_tracked']);
        $this->assertSame('Welcome', collect($updated['slides'])->firstWhere('index', $index)['label']);

        CongregationServer::actingAs($owner)
            ->tool(UpdateTemplate::class, ['template' => 'Shabbat Music', 'slides' => [['index' => 999, 'label' => 'Nope']]])
            ->assertHasErrors();

        CongregationServer::actingAs($owner)
            ->tool(UpdateTemplate::class, ['template' => 'Shabbat Music', 'default_kind' => 'liturgy'])
            ->assertHasErrors(['Liturgy must be PPTX files. Nothing was changed.']);
        $this->assertSame('song', $template->fresh()?->default_kind);
    }

    public function test_a_deck_can_be_added_reordered_renamed_and_removed(): void
    {
        [$team, $owner] = $this->agent();
        $this->template($team);
        $kumi = $this->source($team, 'Kumi Ori');
        $oseh = $this->source($team, 'Oseh Shalom');

        $this->tool($owner, UpsertServiceDeck::class, ['date' => '2026-11-07', 'template' => 'Music']);
        $this->assertSame(1, ServiceDeck::query()->count());

        $this->tool($owner, UpsertServiceDeck::class, ['date' => '2026-11-07', 'template' => 'Music', 'titles' => ['Kumi Ori', 'Oseh Shalom']]);
        $items = $this->tool($owner, GetService::class, ['date' => '2026-11-07'])['decks'][0]['items'];
        $this->assertSame([$kumi->id, $oseh->id], $this->sourceIds());

        $sources = array_values(array_filter($items, fn (array $item) => $item['type'] === 'source'));
        $others = array_values(array_filter($items, fn (array $item) => $item['type'] !== 'source' && empty($item['auto'])));
        $reordered = [...array_reverse($sources), ...$others];

        $deck = $this->tool($owner, UpdateDeck::class, ['date' => '2026-11-07', 'deck' => 'Music', 'items' => $reordered, 'name' => 'Songs']);
        $this->assertSame('Songs', $deck['name']);
        $this->assertSame([$oseh->id, $kumi->id], $this->sourceIds());

        CongregationServer::actingAs($owner)
            ->tool(UpdateDeck::class, ['date' => '2026-11-07', 'deck' => 'Songs', 'items' => [['type' => 'source', 'title' => 'Missing Song']]])
            ->assertHasErrors();
        $this->assertSame([$oseh->id, $kumi->id], $this->sourceIds());

        $this->tool($owner, UpdateDeck::class, ['date' => '2026-11-07', 'deck' => 'Songs', 'reset' => true]);
        $this->assertSame([], $this->sourceIds());

        $this->tool($owner, UpdateService::class, ['date' => '2026-11-07', 'title' => 'Shabbat Shira', 'notes' => 'Guest choir']);
        $this->assertDatabaseHas('services', ['title' => 'Shabbat Shira', 'notes' => 'Guest choir']);

        $this->tool($owner, DeleteService::class, ['date' => '2026-11-07', 'deck' => 'Songs']);
        $this->assertSame(0, ServiceDeck::query()->count());

        CongregationServer::actingAs($owner)
            ->tool(DeleteService::class, ['date' => '2026-11-07', 'confirm_title' => 'Wrong'])
            ->assertHasErrors();
        $this->assertSame(1, Service::query()->count());

        $this->tool($owner, DeleteService::class, ['date' => '2026-11-07', 'confirm_title' => 'Shabbat Shira']);
        $this->assertSame(0, Service::query()->count());
    }

    public function test_every_deck_of_a_service_can_be_generated_and_history_read(): void
    {
        Queue::fake();
        [$team, $owner] = $this->agent();
        $this->template($team);
        $this->source($team, 'Kumi Ori');
        $this->tool($owner, UpsertServiceDeck::class, ['date' => '2026-11-07', 'template' => 'Music', 'titles' => ['Kumi Ori']]);
        $this->tool($owner, UpsertServiceDeck::class, ['date' => '2026-11-14', 'template' => 'Music', 'titles' => ['Kumi Ori']]);

        $generated = $this->tool($owner, GenerateDeck::class, ['date' => '2026-11-07']);
        $this->assertSame(['Music'], $generated['queued']);
        Queue::assertPushed(GenerateServiceDeck::class, 1);

        $history = $this->tool($owner, GetSlideHistory::class, ['title' => 'kumi']);
        $this->assertSame(2, $history['items'][0]['count']);
        $this->assertSame('2026-11-14', $history['items'][0]['last_used']);
        $this->assertSame(['2026-11-14', '2026-11-07'], array_column($history['services'], 'date'));

        $listed = $this->tool($owner, ListServices::class, ['from' => '2026-11-10', 'limit' => 1]);
        $this->assertSame(['2026-11-14'], array_column($listed['services'], 'date'));
        $this->assertFalse($listed['more']);
        $this->assertTrue($this->tool($owner, ListServices::class, ['limit' => 1])['more']);
    }

    /**
     * @return list<int>
     */
    private function sourceIds(): array
    {
        return ServiceDeck::query()->firstOrFail()->entries()->where('entry_type', 'source')->pluck('slide_source_id')->all();
    }

    /**
     * @param  class-string<Tool>  $tool
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(User $owner, string $tool, array $arguments): array
    {
        $response = CongregationServer::actingAs($owner)->tool($tool, $arguments)->assertOk();
        $content = (new ReflectionMethod($response, 'content'))->invoke($response);
        $decoded = json_decode($content[0], true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function source(Team $team, string $title, string $kind = 'song', string $format = 'odp', bool $archived = false): SlideSource
    {
        return SlideSource::query()->create([
            'team_id' => $team->id,
            'kind' => $kind,
            'title' => $title,
            'original_path' => "slides/item.{$format}",
            'original_format' => $format,
            'file_path' => "slides/item.{$format}",
            'slide_count' => 1,
            'archived' => $archived,
        ]);
    }

    /**
     * @return array{0: Team, 1: User}
     */
    private function agent(): array
    {
        Storage::fake('files');
        [$team, $owner] = $this->owner();
        $this->approveMcp($team);

        return [$team, $owner];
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

    private function template(Team $team): SlideTemplate
    {
        $fixture = base_path('tests/Fixtures/slides/music-template.odp');
        Storage::disk('files')->put('templates/music.odp', (string) file_get_contents($fixture));
        $template = SlideTemplate::query()->create([
            'team_id' => $team->id,
            'name' => 'Music',
            'file_path' => 'templates/music.odp',
            'default_kind' => 'song',
            'is_history_tracked' => true,
        ]);

        foreach (app(OdpInspector::class)->slides($fixture) as $slide) {
            $template->slides()->create([
                'slide_index' => $slide['index'],
                'label' => $slide['label'],
                'role' => $slide['empty'] ? 'separator' : ($slide['index'] === 0 ? 'intro' : 'title'),
            ]);
        }

        return $template;
    }
}
