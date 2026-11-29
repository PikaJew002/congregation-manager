<?php

namespace App\Modules\ZoomRecordings\Console\Concerns;

use App\Models\Team;

trait FindsTeam
{
    /** The congregation named by the team argument: its slug or id. */
    protected function team(): ?Team
    {
        $value = (string) $this->argument('team');

        $team = Team::query()->where('slug', $value)->first()
            ?? (ctype_digit($value) ? Team::query()->find((int) $value) : null);

        if ($team === null) {
            $this->components->error("No congregation with slug or id \"{$value}\".");
        }

        return $team;
    }
}
