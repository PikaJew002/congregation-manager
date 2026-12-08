<?php

namespace App\Modules\ServiceSlides\Mcp\Tools;

use App\Mcp\CongregationContext;
use App\Mcp\ModuleTool;
use App\Modules\ServiceSlides\Actions\SlideFiles;
use App\Modules\ServiceSlides\Models\SlideSource;
use App\Modules\ServiceSlides\Support\EncodedUpload;
use App\Modules\ServiceSlides\Support\SlideFormats;
use App\Modules\ServiceSlides\Support\SlideLinkDownloader;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Everything the library page can change about one item: its details, its aliases, whether it is archived, and
 * its file.
 */
class UpdateLibraryItem extends Tool
{
    use ModuleTool;

    protected string $description = 'Change a library item. Find its id with search-library (pass archived true to find archived items). Send only what changes. title, kind, author, ccli, and notes replace the current values; an empty string clears author, ccli, or notes. archived false restores an archived item and true archives it: an archived item is left out of new decks and search, and decks that use it must be fixed before they are generated again. add_aliases and remove_aliases change alternate titles. file (base64) or url (Dropbox or Google Drive link) replaces the slides; the replacement must be the same format (ODP or PPTX), and decks that use the item need to be generated again. Songs must be ODP; liturgy must be PPTX. A second active item of the same kind cannot reuse a title.';

    public function __construct(
        private CongregationContext $context,
        private SlideFiles $files,
        private SlideFormats $formats,
        private SlideLinkDownloader $links,
        private EncodedUpload $uploads,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->description('Library item id from search-library.')->required(),
            'title' => $schema->string()->description('New title.'),
            'kind' => $schema->string()->description('song, liturgy, or other.'),
            'author' => $schema->string()->description('Song artist. Empty string clears it.'),
            'ccli' => $schema->string()->description('CCLI number. Empty string clears it.'),
            'notes' => $schema->string()->description('Notes. Empty string clears them.'),
            'archived' => $schema->boolean()->description('true archives the item; false restores it.'),
            'add_aliases' => $schema->array()->items($schema->string())->description('Alternate titles to add.'),
            'remove_aliases' => $schema->array()->items($schema->string())->description('Alternate titles to remove.'),
            'file' => $schema->string()->description('Replacement file, base64-encoded, optionally as a data URL. Send this or url.'),
            'url' => $schema->string()->description('Replacement file as an https Dropbox or Google Drive share, view, edit, or file link.'),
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
            'id' => ['required', 'integer'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'kind' => ['sometimes', 'required', Rule::in(array_keys(config('modules.slide_kinds')))],
            'author' => ['sometimes', 'nullable', 'string', 'max:255'],
            'ccli' => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'archived' => ['sometimes', 'boolean'],
            'add_aliases' => ['sometimes', 'array'],
            'add_aliases.*' => ['string', 'max:255'],
            'remove_aliases' => ['sometimes', 'array'],
            'remove_aliases.*' => ['string'],
            'file' => ['sometimes', 'nullable', 'string'],
            'url' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $source = SlideSource::query()->forTeam($team)->find($data['id']);
        if (! $source instanceof SlideSource) {
            return Response::error('No library item with that id in this congregation.');
        }

        $details = array_intersect_key($data, array_flip(['title', 'kind', 'author', 'ccli', 'notes']));
        $details = array_map(fn ($value) => is_string($value) ? (trim($value) !== '' ? trim($value) : null) : $value, $details);
        $replacing = filled($data['file'] ?? null) || filled($data['url'] ?? null);

        if ($details === [] && ! array_key_exists('archived', $data) && empty($data['add_aliases']) && empty($data['remove_aliases']) && ! $replacing) {
            return Response::error('Send at least one change: title, kind, author, ccli, notes, archived, add_aliases, remove_aliases, file, or url.');
        }

        $title = $details['title'] ?? $source->title;
        $kind = $details['kind'] ?? $source->kind;
        $archived = (bool) ($data['archived'] ?? $source->archived);

        if (! $archived && SlideSource::activeDuplicate($team, $title, $kind, $source->id)) {
            return Response::error(SlideSource::duplicateMessage($title, $kind).' Nothing was changed.');
        }

        if ($mismatch = $this->formats->kindRequiresFormat($kind, $source->original_format)) {
            return Response::error($mismatch.' Nothing was changed.');
        }

        $upload = null;
        if ($replacing) {
            $upload = filled($data['file'] ?? null) ? $this->uploads->decode($data['file']) : $this->links->download($data['url']);

            if (is_string($upload)) {
                return Response::error($upload.' Nothing was changed.');
            }

            $rejection = $this->formats->rejection($upload->getRealPath(), $source->original_format, $kind);
            if ($rejection !== null) {
                $this->forget($upload);

                return Response::error($rejection.' Nothing was changed.');
            }
        }

        $notes = [];

        try {
            if ($details !== []) {
                $source->update($details);
            }

            if ($upload !== null) {
                $this->files->replaceSource($source, $upload);
                $notes[] = 'File replaced. Decks that use it need to be generated again.';
            } elseif ($source->wasChanged('kind')) {
                array_push($notes, ...$this->files->reformatSource($source));
            }
        } finally {
            if ($upload !== null) {
                $this->forget($upload);
            }
        }

        foreach ($data['add_aliases'] ?? [] as $alias) {
            if (trim($alias) !== '') {
                $source->aliases()->firstOrCreate(['alias' => trim($alias)]);
            }
        }

        foreach ($data['remove_aliases'] ?? [] as $alias) {
            $source->aliases()->where('alias', trim($alias))->delete();
        }

        if (array_key_exists('archived', $data) && $source->archived !== $archived) {
            $this->files->setArchived($source, $archived);
        }

        $source->refresh()->load('aliases');

        return Response::json([
            'id' => $source->id,
            'title' => $source->title,
            'kind' => $source->kind,
            'format' => $source->original_format,
            'author' => $source->author,
            'ccli' => $source->ccli,
            'notes' => $source->notes,
            'archived' => $source->archived,
            'slide_count' => $source->slide_count,
            'aliases' => $source->aliases->pluck('alias')->all(),
            'messages' => $notes,
        ]);
    }

    private function forget(UploadedFile $upload): void
    {
        @unlink($upload->getRealPath());
    }
}
