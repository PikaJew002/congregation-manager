<?php

namespace App\Modules\ServiceSlides\Actions;

use App\Models\Team;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\ServiceDeck;
use App\Modules\ServiceSlides\Models\ServiceDeckEntry;
use App\Modules\ServiceSlides\Models\SlideSource;
use App\Support\Lists\ListSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Which library items were used, how often, and when, across decks whose templates track history.
 */
class SlideHistory
{
    /**
     * Each library item used, most used first, with how many service dates used it and the first and last of them.
     *
     * @return Collection<int, array{id: int, title: string, kind: string, archived: bool, count: int, first_used: string, last_used: string}>
     */
    public function items(Team $team): Collection
    {
        return $this->itemsQuery($team)->orderByDesc('count')->orderBy('title')->orderBy('id')->get()
            ->map($this->presentItem(...))->toBase();
    }

    /**
     * The library items used, with their count, first_used and last_used as columns to sort by.
     *
     * @return Builder<SlideSource>
     */
    public function itemsQuery(Team $team): Builder
    {
        $used = ServiceDeckEntry::query()
            ->join('service_decks', 'service_decks.id', '=', 'service_deck_entries.service_deck_id')
            ->join('services', 'services.id', '=', 'service_decks.service_id')
            ->join('slide_templates', 'slide_templates.id', '=', 'service_decks.slide_template_id')
            ->where('service_deck_entries.entry_type', 'source')
            ->where('slide_templates.is_history_tracked', true)
            ->where('slide_templates.team_id', $team->id)
            ->groupBy('service_deck_entries.slide_source_id')
            ->select('service_deck_entries.slide_source_id')
            ->selectRaw('count(distinct services.service_date) as date_count, min(services.service_date) as first_date, max(services.service_date) as last_date');

        $items = SlideSource::query()
            ->joinSub($used, 'used', 'used.slide_source_id', '=', 'slide_sources.id')
            ->select('slide_sources.id', 'slide_sources.title', 'slide_sources.kind', 'slide_sources.archived', 'used.date_count as count', 'used.first_date as first_used', 'used.last_date as last_used');

        // As if they were the table's own, so the list can sort by any of them.
        return SlideSource::query()->fromSub($items, 'slide_sources');
    }

    /**
     * @return array{id: int, title: string, kind: string, archived: bool, count: int, first_used: string, last_used: string}
     */
    public function presentItem(SlideSource $item): array
    {
        // SQLite keeps a time with the date.
        $date = fn (string $column) => substr((string) $item->getAttribute($column), 0, 10);

        return [
            'id' => $item->id,
            'title' => $item->title,
            'kind' => $item->kind,
            'archived' => $item->archived,
            'count' => (int) $item->getAttribute('count'),
            'first_used' => $date('first_used'),
            'last_used' => $date('last_used'),
        ];
    }

    /**
     * Services with tracked decks, newest first, with the library titles in each tracked deck.
     *
     * @return Collection<int, array{id: int, title: string, service_date: string, decks: Collection<int, array{name: string, items: list<string>}>}>
     */
    public function services(Team $team, ?string $from = null, ?string $to = null, ?int $limit = null): Collection
    {
        return $this->servicesQuery($team)
            ->when($from, fn ($query) => $query->whereDate('service_date', '>=', $team->localDate($from)))
            ->when($to, fn ($query) => $query->whereDate('service_date', '<=', $team->localDate($to)))
            ->orderByDesc('service_date')
            ->when($limit, fn ($query) => $query->limit($limit))
            ->get()
            ->map($this->presentService(...))->toBase();
    }

    /**
     * Services with tracked decks. A search finds them by title, date, or a library item in one of those decks.
     *
     * @return Builder<Service>
     */
    public function servicesQuery(Team $team, ?ListSearch $search = null): Builder
    {
        $tracked = fn ($query) => $query->whereHas('template', fn ($template) => $template->where('is_history_tracked', true));

        return Service::query()->forTeam($team)
            ->whereHas('decks', $tracked)
            ->when($search !== null && $search->value() !== '' ? $search : null, fn ($query, ListSearch $search) => $query->where(
                fn ($query) => $search->apply($query)->orWhereHas(
                    'decks',
                    fn ($deck) => $tracked($deck)->whereHas('entries.source', fn ($source) => $source->titled($search->value())),
                ),
            ))
            ->with(['decks' => $tracked, 'decks.entries.source:id,title']);
    }

    /**
     * @return array{id: int, title: string, service_date: string, decks: Collection<int, array{name: string, items: list<string>}>}
     */
    public function presentService(Service $service): array
    {
        return [
            'id' => $service->id,
            'title' => $service->title,
            'service_date' => $service->service_date->toDateString(),
            'decks' => $service->decks->map(fn (ServiceDeck $deck) => [
                'name' => $deck->name,
                'items' => $this->titles($deck),
            ])->toBase(),
        ];
    }

    /**
     * @return list<string>
     */
    private function titles(ServiceDeck $deck): array
    {
        $titles = [];

        foreach ($deck->entries as $entry) {
            if ($entry->source !== null) {
                $titles[] = $entry->source->title;
            }
        }

        return $titles;
    }
}
