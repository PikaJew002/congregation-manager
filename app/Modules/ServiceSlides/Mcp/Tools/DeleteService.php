<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Modules\ServiceSlides\Actions\ServicePlanner;
use App\Modules\ServiceSlides\Models\Service;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Title('Delete Service or Deck')]
#[IsDestructive]
class DeleteService extends Tool
{
    use ModuleTool;

    protected string $description = 'Permanently remove one deck from a service, or a whole service with all its decks and generated files. This cannot be undone; only use it when the person clearly asks. Send deck to remove only that deck. To remove the whole service, leave deck out and send confirm_title, the service\'s exact current title from get-service. Library items and templates are not affected.';

    public function __construct(private CongregationContext $context, private ServicePlanner $planner) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Service date, YYYY-MM-DD: the day in the congregation\'s time zone (see the server instructions for today).')->required(),
            'deck' => $schema->string()->description('Deck name, template name, or default kind of the one deck to remove. Leave out to remove the whole service.'),
            'confirm_title' => $schema->string()->description('The service\'s exact current title. Required to remove the whole service.'),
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
            'deck' => ['nullable', 'string'],
            'confirm_title' => ['nullable', 'string'],
        ]);

        $service = Service::query()->forTeam($team)->whereDate('service_date', $team->localDate($data['date']))->first();
        if (! $service) {
            return Response::error('No service on that date. Nothing was deleted.');
        }

        if (filled($data['deck'] ?? null)) {
            $deck = $this->planner->findDeck($service, $data['deck']);
            if (! $deck) {
                return Response::error('This service has no deck named "'.$data['deck'].'". Its decks are: '.($service->decks()->pluck('name')->implode(', ') ?: 'none').'. Nothing was deleted.');
            }

            $this->planner->deleteDeck($deck);

            return Response::json(['deleted' => 'deck', 'date' => $service->service_date->toDateString(), 'deck' => $deck->name]);
        }

        if (trim((string) ($data['confirm_title'] ?? '')) !== trim($service->title)) {
            return Response::error('To remove the whole service, confirm_title must be its exact title, "'.$service->title.'". Nothing was deleted.');
        }

        $summary = ['deleted' => 'service', 'date' => $service->service_date->toDateString(), 'title' => $service->title, 'decks' => $service->decks->pluck('name')->all()];
        $this->planner->deleteService($service);

        return Response::json($summary);
    }
}
