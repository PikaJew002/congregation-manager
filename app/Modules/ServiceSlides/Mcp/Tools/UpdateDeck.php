<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Models\User;
use App\Modules\ServiceSlides\Actions\ServicePlanner;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\ServiceDeck;
use App\Modules\ServiceSlides\Support\Preset;
use App\Modules\ServiceSlides\Support\PresetSteps;
use App\Modules\ServiceSlides\Support\ServicePresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * What the deck editor does beyond filling slots: rename a deck, reset it to its template's preset, and lay out its
 * items in any order, including library items outside a slot and template slides anywhere.
 */
class UpdateDeck extends Tool
{
    use ModuleTool;

    protected string $description = 'Change one deck of a service. Send only what changes. name renames the deck. reset true lays it out again from its template\'s preset and weekly defaults. items replaces every item in the deck, in order: copy items from get-service, then reorder, add, or remove them. Each item is {"type":"source","title":"Kumi Ori","slot":"songs"} for a library item or {"type":"template_slide","title":"Congregational Prayer"} for a template slide by label; slot is optional and must be one of the template\'s slot keys. Leave out items marked auto: each library item in a slot with a separator gets that separator after it automatically. Library titles must match an item in the deck\'s format (ODP or PPTX); if any title or slide is not found, nothing is changed. To fill slots by title, use upsert-service-deck. The deck needs to be generated again afterwards.';

    public function __construct(
        private CongregationContext $context,
        private ServicePlanner $planner,
        private Preset $preset,
        private PresetSteps $steps,
        private ServicePresenter $presenter,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Service date, YYYY-MM-DD: the day in the congregation\'s time zone (see the server instructions for today).')->required(),
            'deck' => $schema->string()->description('Deck name, template name, or default kind.')->required(),
            'name' => $schema->string()->description('New deck name.'),
            'reset' => $schema->boolean()->description('true lays the deck out again from its template\'s preset, before items are applied.'),
            'items' => $schema->array()->items($schema->object([
                'type' => $schema->string()->enum(['source', 'template_slide'])->description('source for a library item, template_slide for a template slide.')->required(),
                'title' => $schema->string()->description('Library title or alias, or the template slide label.')->required(),
                'slot' => $schema->string()->description('Optional slot key this item belongs to.'),
                'auto' => $schema->boolean()->description('Items marked auto are ignored; separators are added for you.'),
            ]))->description('Every item in the deck, in order.'),
        ];
    }

    protected function module(): string
    {
        return 'service-slides';
    }

    public function handle(Request $request): Response
    {
        $team = $this->context->resolve($request, 'service-slides');
        if ($team instanceof Response) {
            return $team;
        }

        $data = $request->validate([
            'date' => ['required', 'date'],
            'deck' => ['required', 'string'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'reset' => ['sometimes', 'boolean'],
            'items' => ['sometimes', 'array'],
            'items.*.type' => ['required', 'in:source,template_slide,item,slide'],
            'items.*.title' => ['required', 'string'],
            'items.*.slot' => ['nullable', 'string', 'max:50'],
            'items.*.auto' => ['nullable', 'boolean'],
        ]);

        if (! isset($data['name']) && empty($data['reset']) && ! array_key_exists('items', $data)) {
            return Response::error('Send name, reset, or items.');
        }

        $service = Service::query()->forTeam($team)->whereDate('service_date', $team->localDate($data['date']))->first();
        $deck = $service ? $this->planner->findDeck($service, $data['deck']) : null;

        if (! $service || ! $deck) {
            return Response::error('No deck matched that date and deck name.');
        }

        $entries = null;
        if (array_key_exists('items', $data)) {
            $entries = $this->entries($deck, $data['items']);

            if (is_string($entries)) {
                return Response::error($entries.' Nothing was changed.');
            }
        }

        if (isset($data['name'])) {
            $deck->update(['name' => trim($data['name'])]);
        }

        if (! empty($data['reset'])) {
            $this->planner->resetDeck($deck);
        }

        if ($entries !== null) {
            $this->planner->replaceEntries($deck, $entries);
        }

        /** @var User $user */
        $user = $request->user();

        return Response::json(['date' => $service->service_date->toDateString(), ...$this->presenter->deck($deck->fresh() ?? $deck, $user, $team)]);
    }

    /**
     * Deck entries for the items, or a message naming every title, slide, or slot that was not found.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>|string
     */
    private function entries(ServiceDeck $deck, array $items): array|string
    {
        $template = $deck->template;
        $slots = collect($this->preset->steps($template))->where('type', 'slot')->keyBy('key');
        $entries = [];
        $problems = [];

        foreach ($items as $item) {
            if (! empty($item['auto'])) {
                continue;
            }

            $title = trim((string) $item['title']);
            $slotKey = filled($item['slot'] ?? null) ? trim((string) $item['slot']) : null;
            $slot = $slotKey !== null ? $slots->get($slotKey) : null;

            if ($slotKey !== null && $slot === null) {
                $problems[] = "the template has no slot \"{$slotKey}\" (its slots are: ".($slots->keys()->implode(', ') ?: 'none').')';

                continue;
            }

            if (in_array($item['type'], ['template_slide', 'slide'], true)) {
                try {
                    $slideId = $this->steps->slideId($template, $title);
                } catch (InvalidArgumentException $exception) {
                    $problems[] = $exception->getMessage();

                    continue;
                }

                $entries[] = ['entry_type' => 'template_slide', 'slide_template_slide_id' => $slideId, 'slide_source_id' => null, 'slot_key' => $slotKey, 'auto' => false];

                continue;
            }

            $source = $this->planner->match($deck->service->team, $title, $template->format, $slot['kind'] ?? null);
            if (! $source) {
                $problems[] = "no library item in this deck's format is titled \"{$title}\"";

                continue;
            }

            $entries[] = ['entry_type' => 'source', 'slide_source_id' => $source->id, 'slide_template_slide_id' => null, 'slot_key' => $slotKey, 'auto' => false];

            if (! empty($slot['separator_slide_id'])) {
                $entries[] = ['entry_type' => 'template_slide', 'slide_template_slide_id' => $slot['separator_slide_id'], 'slide_source_id' => null, 'slot_key' => $slotKey, 'auto' => true];
            }
        }

        if ($problems !== []) {
            return 'Some items were not found: '.implode('; ', array_unique($problems)).'.';
        }

        return $entries;
    }
}
