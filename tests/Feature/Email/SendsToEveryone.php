<?php

namespace Tests\Feature\Email;

use App\Models\Team;
use App\Modules\Email\Models\Email;
use App\Modules\Email\Models\EmailList;
use App\Modules\Email\Models\EmailRecipient;

/**
 * For tests about sending rather than lists: one list per congregation that
 * every contact is on and every email goes to, as the migration sets up.
 */
trait SendsToEveryone
{
    protected function everyone(Team|int $team): EmailList
    {
        return EmailList::query()->firstOrCreate([
            'team_id' => $team instanceof Team ? $team->id : $team,
            'name' => 'Everyone',
        ]);
    }

    protected function onEveryone(EmailRecipient $recipient): EmailRecipient
    {
        $this->everyone($recipient->team_id)->recipients()->syncWithoutDetaching([$recipient->id]);

        return $recipient;
    }

    protected function toEveryone(Email $email): Email
    {
        $email->lists()->syncWithoutDetaching([$this->everyone($email->team_id)->id]);

        return $email;
    }
}
