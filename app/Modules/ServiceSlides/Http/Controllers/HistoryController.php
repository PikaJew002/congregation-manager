<?php

namespace App\Modules\ServiceSlides\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\ServiceSlides\Actions\SlideHistory;
use App\Support\Lists\ListPage;
use App\Support\Lists\ListSearch;
use App\Support\Lists\ListSort;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class HistoryController extends Controller
{
    public function __invoke(Request $request, Team $current_team, SlideHistory $history): Response
    {
        $search = ListSearch::fromRequest($request);
        $byDate = $request->query('view') === 'dates';
        $sort = $byDate
            ? ListSort::fromRequest($request, ['service_date' => 'last', 'title' => 'last'], '-service_date')
            : ListSort::fromRequest($request, ['count' => 'last', 'last_used' => 'last', 'first_used' => 'last', 'title' => 'last'], '-count');

        return Inertia::render('service-slides/History', [
            'view' => $byDate ? 'dates' : 'items',
            'items' => $byDate ? null : ListPage::of($sort->apply($history->itemsQuery($current_team)->titled($search->value()), then: 'title'))
                ->through($history->presentItem(...)),
            'services' => $byDate ? ListPage::of($sort->apply($history->servicesQuery($current_team, $search)))
                ->through($history->presentService(...)) : null,
            'sort' => $sort->value(),
            'search' => $search->value(),
        ]);
    }
}
