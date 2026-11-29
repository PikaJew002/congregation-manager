<?php

namespace App\Modules\ZoomRecordings\Console;

use App\Models\Team;
use App\Storage\CongregationStorage;
use App\Support\Modules\ModuleAccess;
use Illuminate\Console\Command;
use Throwable;

/**
 * Re-checks the recordings storage of every congregation with Recordings on,
 * so a revoked key or a broken domain shows on the dashboard before the next
 * service rather than when a recording fails. A result younger than a day is
 * kept, so each congregation is checked about once a day.
 */
class CheckStorageCommand extends Command
{
    protected $signature = 'zoom-recordings:check-storage';

    protected $description = 'Re-check the recordings storage of congregations with Recordings on';

    public function handle(ModuleAccess $access): int
    {
        $checked = 0;

        Team::query()->each(function (Team $team) use ($access, &$checked) {
            if (! $access->isEnabled($team, 'zoom-recordings') || ! CongregationStorage::configured($team)) {
                return;
            }

            try {
                CongregationStorage::check($team);
                $checked++;
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        $this->components->info("Checked recordings storage for {$checked} congregation(s).");

        return self::SUCCESS;
    }
}
