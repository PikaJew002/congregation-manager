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

class GetService extends Tool
{
    use ModuleTool;

    protected string $description = 'Get one service, including its notes and each deck with its status and items in order. An item\'s type is source (a library item) or template_slide (a slide from the template); slot is the preset slot it fills; auto marks a separator added after each item in a slot; broken marks an item whose library item or template slide is gone, which blocks generating. A deck with a generated file includes downloadUrl, a link that expires after 10 minutes; give it to the person to open rather than fetching it yourself. stale means the deck changed since it was generated.';

    public function __construct(private CongregationContext $context, private ServicePresenter $presenter) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'date' => $schema->string()->description('Service date, YYYY-MM-DD: the day in the congregation\'s time zone (see the server instructions for today).')->required(),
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

        $data = $request->validate(['date' => ['required', 'date']]);
        $service = Service::query()->forTeam($team)->whereDate('service_date', $team->localDate($data['date']))->first();

        if (! $service) {
            return Response::error('No service on that date.');
        }

        /** @var User $user */
        $user = $request->user();

        return Response::json($this->presenter->service($service, $user, $team));
    }
}
