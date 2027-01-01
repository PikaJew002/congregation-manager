<?php

namespace App\Support\Lists;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

/** One page of a list. Its links keep the page's other query parameters. */
final class ListPage
{
    public const PER_PAGE = 25;

    /**
     * A page past the end shows the last one instead, such as after archiving
     * the only item on it.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return LengthAwarePaginator<int, TModel>
     */
    public static function of(Builder $query, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $page = $query->paginate($perPage);

        if ($page->currentPage() > $page->lastPage()) {
            $page = $query->paginate($perPage, page: $page->lastPage());
        }

        return $page->withQueryString();
    }
}
