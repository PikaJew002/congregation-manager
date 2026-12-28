<?php

namespace App\Modules\ZoomRecordings\Mcp\Tools;

use App\Mcp\ModuleTool;
use App\Modules\ZoomRecordings\Actions\PublishRecording;
use App\Modules\ZoomRecordings\Mcp\RecordingTools;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Throwable;

#[IsIdempotent]
class PublishRecordingTool extends Tool
{
    use ModuleTool;

    protected string $name = 'publish-recording';

    protected string $description = 'Put an unpublished recording on the congregation website. New recordings stay unpublished until someone does this. Only use it when the person asks to publish. Publishing a published recording changes nothing; an archived one has to be restored first.';

    public function __construct(
        private RecordingTools $tools,
        private PublishRecording $publish,
    ) {}

    protected function module(): string
    {
        return RecordingTools::MODULE;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Recording id from list-recordings with view "unpublished".')->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $team = $this->tools->team($request);
        if ($team instanceof Response) {
            return $team;
        }

        $data = $request->validate(['id' => ['required', 'integer']]);
        $recording = $this->tools->find($team, $data['id']);
        if ($recording instanceof Response) {
            return $recording;
        }

        if (($problem = PublishRecording::problem($recording)) !== null) {
            return Response::error($problem);
        }

        try {
            $this->publish->handle($recording);
        } catch (Throwable $exception) {
            report($exception);

            return Response::error('The website list could not be updated, so the recording was not published. Try again.');
        }

        return Response::structured($this->tools->present($recording->fresh()));
    }
}
