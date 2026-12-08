<?php

namespace App\Modules\ServiceSlides\Actions;

use App\Models\Team;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\ServiceDeck;
use App\Modules\ServiceSlides\Models\ServiceDeckEntry;
use Illuminate\Support\Collection;

/**
 * Which library items were used, how often, and when, across decks whose templates track history.
 */
class SlideHistory
{
    /**
     * Each library item used, most used first, with how many service dates used it and the first and last of them.
     *
     * @return Collection<int, array{id: int, title: string, kind: string, archived: bool, count: int, first_used: string|null, last_used: string|null}>
     */
    public function items(Team $team): Collection
    {
        $entries = ServiceDeckEntry::query()
            ->where('entry_type', 'source')
            ->whereNotNull('slide_source_id')
            ->whereHas('deck.template', fn ($query) => $query->where('is_history_tracked', true)->where('team_id', $team->id))
            ->with('source:id,title,kind,archived', 'deck.service:id,service_date')
            ->get();

        return $entries->groupBy('slide_source_id')->map(function ($group) {
            $source = $group->first()->source;

            if (! $source) {
                return null;
            }

            $dates = $group->map(fn ($entry) => $entry->deck->service->service_date->toDateString())->unique()->sort()->values();

            return [
                'id' => $source->id,
                'title' => $source->title,
                'kind' => $source->kind,
                'archived' => $source->archived,
                'count' => $dates->count(),
                'first_used' => $dates->first(),
                'last_used' => $dates->last(),
            ];
        })->filter()->sortByDesc('count')->values();
    }

    /**
     * Services with tracked decks, newest first, with the library titles in each tracked deck.
     *
     * @return Collection<int, array{id: int, title: string, service_date: string, decks: Collection<int, array{name: string, items: list<string>}>}>
     */
    public function services(Team $team, ?string $from = null, ?string $to = null, ?int $limit = null): Collection
    {
        return Service::query()->forTeam($team)
            ->whereHas('decks.template', fn ($query) => $query->where('is_history_tracked', true))
            ->when($from, fn ($query) => $query->whereDate('service_date', '>=', $team->localDate($from)))
            ->when($to, fn ($query) => $query->whereDate('service_date', '<=', $team->localDate($to)))
            ->with([
                'decks' => fn ($query) => $query->whereHas('template', fn ($template) => $template->where('is_history_tracked', true)),
                'decks.entries.source:id,title',
            ])
            ->orderByDesc('service_date')
            ->when($limit, fn ($query) => $query->limit($limit))
            ->get()
            ->map(fn (Service $service) => [
                'id' => $service->id,
                'title' => $service->title,
                'service_date' => $service->service_date->toDateString(),
                'decks' => $service->decks->map(fn (ServiceDeck $deck) => [
                    'name' => $deck->name,
                    'items' => $this->titles($deck),
                ]),
            ]);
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
