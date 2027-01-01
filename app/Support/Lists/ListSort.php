<?php

namespace App\Support\Lists;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The order of a list page, from its "sort" query parameter: a field name for
 * ascending, or the name after a minus sign for descending ("-recorded_at").
 */
final readonly class ListSort
{
    /**
     * @param  literal-string  $field
     */
    private function __construct(private string $field, private bool $descending, private bool $emptyFirst) {}

    /**
     * Anything but one of the page's own fields falls back to the default, so
     * an old or mistyped link still opens.
     *
     * @param  non-empty-array<literal-string, 'first'|'last'>  $fields  Columns the page can be sorted by, and where rows without a value go in either direction
     * @param  literal-string  $default
     */
    public static function fromRequest(Request $request, array $fields, string $default): self
    {
        foreach ([$request->query('sort'), $default] as $sort) {
            foreach ($fields as $field => $empty) {
                if ($sort === $field || $sort === '-'.$field) {
                    return new self($field, $sort !== $field, $empty === 'first');
                }
            }
        }

        throw new InvalidArgumentException("The default sort [{$default}] is not one of the page's fields.");
    }

    /**
     * Ties go by another column from its start, when one is given, and then by
     * id, so no row is repeated or skipped between pages.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function apply(Builder $query, ?string $then = null): Builder
    {
        $direction = $this->descending ? 'desc' : 'asc';

        return $query
            ->orderByRaw("case when {$this->field} is null then 0 else 1 end ".($this->emptyFirst ? 'asc' : 'desc'))
            ->orderBy($query->qualifyColumn($this->field), $direction)
            ->when($then !== null && $then !== $this->field, fn (Builder $query) => $query->orderBy($query->qualifyColumn((string) $then)))
            ->orderBy($query->qualifyColumn($query->getModel()->getKeyName()), $direction);
    }

    public function value(): string
    {
        return ($this->descending ? '-' : '').$this->field;
    }
}
