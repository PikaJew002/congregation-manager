<?php

namespace App\Modules\ServiceSlides\Support;

use App\Models\Team;
use App\Models\User;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\ServiceDeck;
use App\Modules\ServiceSlides\Models\ServiceDeckEntry;

/**
 * How MCP tools show a service and its decks. Deck items use the same shape update-deck accepts, so an agent can
 * copy them, edit, and send them back.
 */
class ServicePresenter
{
    public function __construct(private SlideFileLinks $links) {}

    /**
     * @return array<string, mixed>
     */
    public function service(Service $service, User $user, Team $team): array
    {
        $service->load('decks.service', 'decks.entries.source', 'decks.entries.templateSlide', 'decks.template');

        return [
            'date' => $service->service_date->toDateString(),
            'title' => $service->title,
            'notes' => $service->notes,
            'decks' => $service->decks->map(fn (ServiceDeck $deck) => $this->deck($deck, $user, $team))->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function deck(ServiceDeck $deck, User $user, Team $team): array
    {
        $deck->loadMissing('service', 'entries.source', 'entries.templateSlide', 'template');
        $presented = [
            'name' => $deck->name,
            'template' => $deck->template->name,
            'format' => $deck->template->format,
            'status' => $deck->status,
            'stale' => $deck->stale,
            'blocked' => $deck->blocked,
            'generated_at' => $deck->generated_at?->setTimezone($team->localTimezone())->toIso8601String(),
            'warnings' => $deck->warnings ?? [],
            'items' => $deck->entries->map(fn (ServiceDeckEntry $entry) => array_filter([
                'title' => $entry->source->title ?? $entry->templateSlide?->label,
                'type' => $entry->entry_type,
                'slot' => $entry->slot_key,
                'auto' => $entry->auto ?: null,
                'broken' => $entry->isBroken() ?: null,
            ], fn ($value) => $value !== null))->values()->all(),
        ];

        if ($this->links->deckDownloadable($deck)) {
            $link = $this->links->forDeck($user, $team, $deck);
            $presented['downloadUrl'] = $link['url'];
            $presented['expiresAt'] = $link['expiresAt'];
        }

        return $presented;
    }
}
