<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Modules\ServiceSlides\Models\Service;
use App\Modules\ServiceSlides\Models\ServiceDeck;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ListServices extends Tool
{
    use ModuleTool;

    private const LIMIT = 30;

    private const MAX_LIMIT = 200;

    protected string $description = 'List services newest first, with each deck\'s name and status. Without from or to, the 30 most recent services are listed; give from and/or to (YYYY-MM-DD) for a date range, including upcoming services, and limit for more (up to 200). more is true when there are further services in the range.';

    public function __construct(private CongregationContext $context) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'from' => $schema->string()->description('Optional first service date, YYYY-MM-DD.'),
            'to' => $schema->string()->description('Optional last service date, YYYY-MM-DD.'),
            'limit' => $schema->integer()->description('Optional number of services, 1 to 200. Default 30.'),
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
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);
        $limit = (int) ($data['limit'] ?? self::LIMIT);

        $services = Service::query()->forTeam($team)->with('decks')
            ->when($data['from'] ?? null, fn ($query, $from) => $query->whereDate('service_date', '>=', $team->localDate($from)))
            ->when($data['to'] ?? null, fn ($query, $to) => $query->whereDate('service_date', '<=', $team->localDate($to)))
            ->orderByDesc('service_date')
            ->limit($limit + 1)
            ->get();

        return Response::json([
            'services' => $services->take($limit)->map(fn (Service $service) => [
                'date' => $service->service_date->toDateString(),
                'title' => $service->title,
                'decks' => $service->decks->map(fn (ServiceDeck $deck) => [
                    'name' => $deck->name,
                    'status' => $deck->status,
                    'blocked' => $deck->blocked,
                ])->all(),
            ])->values()->all(),
            'more' => $services->count() > $limit,
        ]);
    }
}
