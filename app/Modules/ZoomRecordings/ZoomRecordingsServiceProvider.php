<?php

namespace App\Modules\ZoomRecordings;

use App\Http\Middleware\EnsureTeamMembership;
use App\Models\Team;
use App\Modules\ZoomRecordings\Console\CheckStorageCommand;
use App\Modules\ZoomRecordings\Console\CleanupPlatformStorageCommand;
use App\Modules\ZoomRecordings\Console\LookUpHebcalCommand;
use App\Modules\ZoomRecordings\Console\MoveToCongregationStorageCommand;
use App\Modules\ZoomRecordings\Http\Controllers\MediaWorkerCallbackController;
use App\Modules\ZoomRecordings\Http\Controllers\RecordingPreviewController;
use App\Modules\ZoomRecordings\Http\Controllers\ZoomWebhookController;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Support\Modules\ModuleRegistry;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ZoomRecordingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->make(ModuleRegistry::class)->register(new ZoomRecordingsModule);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([
                LookUpHebcalCommand::class,
                CheckStorageCommand::class,
                MoveToCongregationStorageCommand::class,
                CleanupPlatformStorageCommand::class,
            ]);
        }

        // A service can be on another date in the new time zone.
        Team::updated(function (Team $team) {
            if ($team->wasChanged('timezone')) {
                ZoomRecording::indexSearch(ZoomRecording::query()->forTeam($team));
            }
        });

        Route::middleware(['web', 'auth', 'verified', EnsureTeamMembership::class, 'module:zoom-recordings'])
            ->prefix('{current_team}/recordings')
            ->name('zoom-recordings.')
            ->group(__DIR__.'/routes/web.php');

        Route::middleware('web')
            ->get('watch/{token}', RecordingPreviewController::class)
            ->where('token', '[A-Za-z0-9]{40}')
            ->name('zoom-recordings.preview');

        Route::middleware('web')
            ->post('webhooks/zoom/{team:uuid}', ZoomWebhookController::class)
            ->name('zoom-recordings.webhook');

        Route::middleware('web')
            ->post('webhooks/media-worker', MediaWorkerCallbackController::class)
            ->name('zoom-recordings.media-worker');
    }
}
