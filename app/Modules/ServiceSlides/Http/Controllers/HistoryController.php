<?php

namespace App\Modules\ServiceSlides\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\ServiceSlides\Actions\SlideHistory;
use Inertia\Inertia;
use Inertia\Response;

class HistoryController extends Controller
{
    public function __invoke(Team $current_team, SlideHistory $history): Response
    {
        return Inertia::render('service-slides/History', [
            'items' => $history->items($current_team),
            'services' => $history->services($current_team),
        ]);
    }
}
