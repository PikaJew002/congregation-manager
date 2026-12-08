<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Modules\ServiceSlides\Actions\ServicePlanner;
use App\Modules\ServiceSlides\Actions\SlideFiles;
use App\Modules\ServiceSlides\Models\SlideTemplate;
use App\Modules\ServiceSlides\Support\EncodedUpload;
use App\Modules\ServiceSlides\Support\PresetSteps;
use App\Modules\ServiceSlides\Support\SlideFormats;
use App\Modules\ServiceSlides\Support\SlideLinkDownloader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Everything the templates page can change about a template besides its preset (set-preset): its name, default kind,
 * history tracking, slide labels and roles, and its file.
 */
class UpdateTemplate extends Tool
{
    use ModuleTool;

    protected string $description = 'Change a slide template. Send only what changes. name renames it; default_kind is song, liturgy, or other (songs must be ODP, liturgy PPTX); is_history_tracked counts its library items on the history. slides relabels template slides or changes their role, by index from list-templates: role is intro, separator, or title. file (base64) or url (Dropbox or Google Drive link) replaces the base file; it must be the same format, labels and roles are kept by slide position, and slides past the end of the new file are marked missing, which blocks decks that use them until fixed. Decks from this template need to be generated again after a new file. Change the arrangement with set-preset.';

    public function __construct(
        private CongregationContext $context,
        private ServicePlanner $planner,
        private SlideFiles $files,
        private SlideFormats $formats,
        private SlideLinkDownloader $links,
        private EncodedUpload $uploads,
        private PresetSteps $steps,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'template' => $schema->string()->description('Current template name or default kind.')->required(),
            'name' => $schema->string()->description('New template name.'),
            'default_kind' => $schema->string()->description('song, liturgy, or other. Empty string clears it.'),
            'is_history_tracked' => $schema->boolean()->description('Whether library items in its decks count on the history.'),
            'slides' => $schema->array()->items($schema->object([
                'index' => $schema->integer()->description('Slide index from list-templates.')->required(),
                'label' => $schema->string()->description('New label.'),
                'role' => $schema->string()->enum(['intro', 'separator', 'title'])->description('New role.'),
            ]))->description('Slide labels and roles to change.'),
            'file' => $schema->string()->description('Replacement base file, base64-encoded, optionally as a data URL. Send this or url.'),
            'url' => $schema->string()->description('Replacement base file as an https Dropbox or Google Drive share, view, edit, or file link.'),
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
            'template' => ['required', 'string'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'default_kind' => ['sometimes', 'nullable', Rule::in(['', ...array_keys(config('modules.slide_kinds'))])],
            'is_history_tracked' => ['sometimes', 'boolean'],
            'slides' => ['sometimes', 'array'],
            'slides.*.index' => ['required', 'integer', 'min:0'],
            'slides.*.label' => ['sometimes', 'required', 'string', 'max:255'],
            'slides.*.role' => ['sometimes', 'required', Rule::in(['intro', 'separator', 'title'])],
            'file' => ['sometimes', 'nullable', 'string'],
            'url' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        try {
            $template = $this->planner->template($team, $data['template']);
        } catch (InvalidArgumentException $exception) {
            return Response::error($exception->getMessage());
        }

        $attributes = array_intersect_key($data, array_flip(['name', 'default_kind', 'is_history_tracked']));
        if (array_key_exists('default_kind', $attributes)) {
            $attributes['default_kind'] = filled($attributes['default_kind']) ? $attributes['default_kind'] : null;
        }
        if (isset($attributes['name'])) {
            $attributes['name'] = trim($attributes['name']);
        }
        $replacing = filled($data['file'] ?? null) || filled($data['url'] ?? null);

        if ($attributes === [] && empty($data['slides']) && ! $replacing) {
            return Response::error('Send at least one change: name, default_kind, is_history_tracked, slides, file, or url.');
        }

        if (isset($attributes['name']) && SlideTemplate::query()->forTeam($team)->where('name', $attributes['name'])->whereKeyNot($template->id)->exists()) {
            return Response::error($attributes['name'].' is already a template for this congregation. Nothing was changed.');
        }

        $kind = array_key_exists('default_kind', $attributes) ? $attributes['default_kind'] : $template->default_kind;
        if ($mismatch = $this->formats->kindRequiresFormat($kind, $template->format)) {
            return Response::error($mismatch.' Nothing was changed.');
        }

        $slides = $template->slides()->get()->keyBy('slide_index');
        foreach ($data['slides'] ?? [] as $change) {
            if (! $slides->has($change['index'])) {
                return Response::error("This template has no slide {$change['index']}. Nothing was changed.");
            }
        }

        $upload = null;
        if ($replacing) {
            $upload = filled($data['file'] ?? null) ? $this->uploads->decode($data['file']) : $this->links->download($data['url']);

            if (is_string($upload)) {
                return Response::error($upload.' Nothing was changed.');
            }

            $rejection = $this->formats->rejection($upload->getRealPath(), $template->format, $kind);
            if ($rejection !== null) {
                $this->forget($upload);

                return Response::error($rejection.' Nothing was changed.');
            }
        }

        $messages = [];

        try {
            if ($attributes !== []) {
                $template->update($attributes);
            }

            foreach ($data['slides'] ?? [] as $change) {
                $slides->get($change['index'])?->update(array_intersect_key($change, array_flip(['label', 'role'])));
            }

            if ($upload !== null) {
                $this->files->replaceTemplate($template, $upload);
                $missing = $template->slides()->where('missing', true)->count();
                $messages[] = $missing > 0
                    ? "File replaced. {$missing} slide(s) are no longer in the file; decks that use them are blocked until fixed."
                    : 'File replaced. Decks that use this template need to be generated again.';
            }
        } finally {
            if ($upload !== null) {
                $this->forget($upload);
            }
        }

        $template->refresh();

        return Response::json([...$this->steps->present($template), 'messages' => $messages]);
    }

    private function forget(UploadedFile $upload): void
    {
        @unlink($upload->getRealPath());
    }
}
