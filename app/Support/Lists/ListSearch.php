<?php

namespace App\Support\Lists;

use App\Support\SearchText;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * The search of a list page, from its "q" query parameter. Rows keep what can
 * be searched in one column, written by text(); every word typed has to be in
 * it, in any order. Dates are in there as words, so "nov 21" and "levi 2026"
 * work like any other search.
 */
final readonly class ListSearch
{
    private const MAX_LENGTH = 200;

    private function __construct(private string $typed) {}

    public static function fromRequest(Request $request): self
    {
        $typed = $request->query('q');

        return new self(is_string($typed) ? trim(mb_substr($typed, 0, self::MAX_LENGTH)) : '');
    }

    /**
     * What to keep in a row's search column. The spaces around it let a
     * search tell where each word starts and ends.
     *
     * @param  list<string|null>  $parts
     */
    public static function text(array $parts, ?CarbonImmutable $date = null): string
    {
        return ' '.SearchText::normalize(implode(' ', [...$parts, $date?->format('l F j Y')])).' ';
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function apply(Builder $query, string $column = 'search_text'): Builder
    {
        if ($this->typed === '') {
            return $query;
        }

        // As typed, so a title with "1/2" in it is found, or read as a date.
        $readings = array_filter([SearchText::words($this->typed), SearchText::words($this->withDatesAsWords())]);

        if ($readings === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $query) use ($readings, $column) {
            foreach ($readings as $words) {
                $query->orWhere(function (Builder $query) use ($words, $column) {
                    foreach ($words as $word) {
                        $query->where($query->qualifyColumn($column), 'like', $this->pattern($word));
                    }
                });
            }
        });
    }

    public function value(): string
    {
        return $this->typed;
    }

    /**
     * Words match from their start. A day number has to match whole, or "2"
     * would find the 21st and every date in 2026. Normalized words have no
     * LIKE wildcards in them.
     */
    private function pattern(string $word): string
    {
        return preg_match('/^\d{1,2}$/', $word) === 1 ? "% {$word} %" : "% {$word}%";
    }

    /** "11/21/2026", "11/21", "2026-11-21" and "21st", in the words text() uses. */
    private function withDatesAsWords(): string
    {
        $text = preg_replace('/\b(\d{1,2})(?:st|nd|rd|th)\b/i', '$1', $this->typed) ?? $this->typed;
        $text = preg_replace_callback(
            '#(?<![\d/-])(\d{4})-(\d{1,2})-(\d{1,2})(?![\d/-])#',
            fn (array $match) => $this->dateWords($match[2], $match[3], $match[1]) ?? $match[0],
            $text,
        ) ?? $text;

        return preg_replace_callback(
            '#(?<![\d/-])(\d{1,2})[/-](\d{1,2})(?:[/-](\d{4}|\d{2}))?(?![\d/-])#',
            fn (array $match) => $this->dateWords($match[1], $match[2], $match[3] ?? null) ?? $match[0],
            $text,
        ) ?? $text;
    }

    private function dateWords(string $month, string $day, ?string $year): ?string
    {
        $year = $year !== null && strlen($year) === 2 ? '20'.$year : $year;

        // Without a year, any leap year will do: February 29 is a date.
        if (! checkdate((int) $month, (int) $day, (int) ($year ?? 2000))) {
            return null;
        }

        return CarbonImmutable::createFromDate(2000, (int) $month, 1)->format('F').' '.(int) $day.' '.$year;
    }
}
