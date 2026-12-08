<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Modules\ServiceSlides\Actions\ServicePlanner;
use App\Modules\ServiceSlides\Jobs\GenerateServiceDeck;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\ServiceDeck;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class GenerateDeck extends Tool
{
    use ModuleTool;

    protected string $description = 'Queue merged decks for one service date: the deck named by template, or every deck of the service when template is left out. Each is an ODP or PPTX file, matching the deck\'s template. A deck with broken items (see get-service) is skipped until fixed. Generating takes a moment; call get-service afterwards for each deck\'s status and, once it is ready, its download link.';

    public function __construct(private CongregationContext $context, private ServicePlanner $planner) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Service date, YYYY-MM-DD: the day in the congregation\'s time zone (see the server instructions for today).')->required(),
            'template' => $schema->string()->description('Deck name, template name, or default kind. Leave out to generate every deck of the service.'),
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
            'template' => ['nullable', 'string'],
        ]);

        $service = Service::query()->forTeam($team)->whereDate('service_date', $team->localDate($data['date']))->first();
        if (! $service) {
            return Response::error('No service on that date.');
        }

        if (filled($data['template'] ?? null)) {
            $deck = $this->planner->findDeck($service, $data['template']);

            if (! $deck) {
                return Response::error('No deck matched that date and template.');
            }

            if ($deck->blocked) {
                return Response::error('This deck has items whose library item or template slide is gone. Fix them with update-deck or in the app first.');
            }

            $this->queue($deck);

            return Response::json(['date' => $service->service_date->toDateString(), 'deck' => $deck->name, 'status' => 'queued']);
        }

        $queued = [];
        $skipped = [];
        foreach ($service->decks as $deck) {
            if ($deck->blocked) {
                $skipped[] = $deck->name;

                continue;
            }

            $this->queue($deck);
            $queued[] = $deck->name;
        }

        if ($queued === [] && $skipped === []) {
            return Response::error('This service has no decks yet. Add one with upsert-service-deck.');
        }

        return Response::json(array_filter([
            'date' => $service->service_date->toDateString(),
            'queued' => $queued,
            'skipped' => $skipped !== [] ? $skipped : null,
            'note' => $skipped !== [] ? 'Skipped decks have broken items; fix them with update-deck first.' : null,
        ], fn ($value) => $value !== null));
    }

    private function queue(ServiceDeck $deck): void
    {
        $deck->update(['status' => 'generating']);
        GenerateServiceDeck::dispatch($deck->id);
    }
}
