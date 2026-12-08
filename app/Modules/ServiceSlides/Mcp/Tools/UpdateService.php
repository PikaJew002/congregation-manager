<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Models\User;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Support\ServicePresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class UpdateService extends Tool
{
    use ModuleTool;

    protected string $description = 'Rename a service or change its notes. Send only what changes; an empty string clears notes. title is the name without the date, such as "Erev Rosh Hashana Service". To create a service, use upsert-service-deck.';

    public function __construct(private CongregationContext $context, private ServicePresenter $presenter) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Service date, YYYY-MM-DD: the day in the congregation\'s time zone (see the server instructions for today).')->required(),
            'title' => $schema->string()->description('New service name, without the date.'),
            'notes' => $schema->string()->description('Notes for the service. Empty string clears them.'),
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
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ]);

        $changes = array_intersect_key($data, array_flip(['title', 'notes']));
        if ($changes === []) {
            return Response::error('Send title or notes.');
        }
        $changes = array_map(fn (?string $value) => filled($value) ? trim($value) : null, $changes);

        $service = Service::query()->forTeam($team)->whereDate('service_date', $team->localDate($data['date']))->first();
        if (! $service) {
            return Response::error('No service on that date.');
        }

        $service->update($changes);

        /** @var User $user */
        $user = $request->user();

        return Response::json($this->presenter->service($service, $user, $team));
    }
}
