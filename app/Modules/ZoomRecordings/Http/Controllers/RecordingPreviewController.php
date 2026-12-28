<?php

namespace App\Modules\ZoomRecordings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Support\Logos\CongregationLogo;
use App\Support\Modules\ModuleAccess;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The unlisted page for one recording. Anyone with the link can watch; it is
 * not linked from anywhere public, and search engines are told to skip it.
 */
class RecordingPreviewController extends Controller
{
    public function __invoke(Request $request, string $token, ModuleAccess $access): Response
    {
        $recording = ZoomRecording::query()->with('team')->where('public_token', $token)->firstOrFail();

        // A deleted congregation has no team. Archived recordings were taken down.
        abort_if($recording->team === null || $recording->isArchived() || ! $recording->isFinished(), 404);
        abort_unless($access->isEnabled($recording->team, 'zoom-recordings'), 404);

        $response = Inertia::render('zoom-recordings/Preview', [
            'congregation' => CongregationLogo::congregation($recording->team),
            'recording' => $recording->forPlayer(),
        ])->toResponse($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
