<?php

namespace App\Models\Concerns;

use App\Support\Lists\ListSearch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Keeps a search_text column with what the model's list page can search, in
 * the form ListSearch reads. Use together with BelongsToTeam.
 *
 * Text that comes from somewhere else, such as the congregation's time zone,
 * does not change when the model is saved: call indexSearch() when it does.
 *
 * @property string|null $search_text
 */
trait HasSearchText
{
    /**
     * @see ListSearch::text()
     */
    abstract public function searchableText(): string;

    /**
     * The model's own columns that searchableText() is made of.
     *
     * @return list<string>
     */
    abstract protected function searchedColumns(): array;

    public static function bootHasSearchText(): void
    {
        static::saving(function (self $model) {
            // Loaded without its text, as opposed to loaded with only some columns.
            $missing = array_key_exists('search_text', $model->getAttributes()) && $model->search_text === null;

            if (! $model->exists || $missing || $model->isDirty($model->searchedColumns())) {
                $model->search_text = $model->searchableText();
            }
        });
    }

    public function initializeHasSearchText(): void
    {
        $this->mergeHidden(['search_text']);
    }

    /**
     * Write the text again for models that are not being saved themselves.
     *
     * @param  Builder<static>  $query
     */
    public static function indexSearch(Builder $query): void
    {
        $query
            ->with(['team' => fn ($team) => $team->withoutGlobalScopes()])
            ->eachById(function (self $model) {
                // Nothing about the model changed, so it is not "updated".
                $model->timestamps = false;
                $model->search_text = $model->searchableText();
                $model->saveQuietly();
            });
    }
}
