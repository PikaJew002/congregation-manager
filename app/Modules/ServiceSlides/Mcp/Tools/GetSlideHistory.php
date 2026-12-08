<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Modules\ServiceSlides\Actions\SlideHistory;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class GetSlideHistory extends Tool
{
    use ModuleTool;

    private const DEFAULT_SERVICES = 20;

    protected string $description = 'See which library items have been used and when, counting only decks from templates that track history. items lists each item used, most used first, with how many service dates used it and the first and last of them. services lists services newest first with the library titles in each tracked deck: the most recent 20 unless from or to is given. Use it to answer questions such as when a song was last sung or which songs are used most.';

    public function __construct(private CongregationContext $context, private SlideHistory $history) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'title' => $schema->string()->description('Optional: only items whose title contains this text, case ignored.'),
            'from' => $schema->string()->description('Optional first service date, YYYY-MM-DD, for services.'),
            'to' => $schema->string()->description('Optional last service date, YYYY-MM-DD, for services.'),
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
            'title' => ['nullable', 'string'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $items = $this->history->items($team);
        if (filled($data['title'] ?? null)) {
            $needle = mb_strtolower(trim($data['title']));
            $items = $items->filter(fn (array $item) => str_contains(mb_strtolower($item['title']), $needle))->values();
        }

        $from = ($data['from'] ?? null) ?: null;
        $to = ($data['to'] ?? null) ?: null;
        $services = $this->history->services($team, $from, $to, $from || $to ? null : self::DEFAULT_SERVICES);

        return Response::json([
            'items' => $items->all(),
            'services' => $services->map(fn (array $service) => [
                'date' => $service['service_date'],
                'title' => $service['title'],
                'decks' => $service['decks']->all(),
            ])->all(),
        ]);
    }
}
