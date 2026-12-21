<?php

namespace App\Modules\Email\Actions;

use App\Modules\Email\Models\Email;
use App\Modules\Email\Models\EmailRecipient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Who an email reaches when it goes out: everyone still on one of its lists
 * and every contact chosen for it one by one, once each, leaving out anyone
 * who has stopped all mail. Worked out at each send, so a recurring email
 * reaches whoever is on its lists that day.
 */
class EmailAudience
{
    /**
     * @return Collection<int, EmailRecipient>
     */
    public function recipients(Email $email): Collection
    {
        return $this->forEmail($email)->get();
    }

    public function count(Email $email): int
    {
        return $this->forEmail($email)->count();
    }

    /**
     * @return Builder<EmailRecipient>
     */
    private function forEmail(Email $email): Builder
    {
        return $this->query($email->team_id, $this->listIds($email), $this->recipientIds($email));
    }

    /** @return list<int> */
    public function listIds(Email $email): array
    {
        return array_values($email->lists()->orderBy('email_lists.id')->pluck('email_lists.id')->map(fn ($id) => (int) $id)->all());
    }

    /** @return list<int> */
    public function recipientIds(Email $email): array
    {
        return array_values($email->recipients()->orderBy('email_recipients.id')->pluck('email_recipients.id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * @param  list<int>  $listIds
     * @param  list<int>  $recipientIds
     * @return Builder<EmailRecipient>
     */
    public function query(int $teamId, array $listIds, array $recipientIds): Builder
    {
        return EmailRecipient::query()
            ->forTeam($teamId)
            ->where('status', 'subscribed')
            ->where(function (Builder $query) use ($listIds, $recipientIds) {
                $query->whereIn('id', $recipientIds === [] ? [0] : $recipientIds)
                    ->orWhereHas('lists', fn (Builder $lists) => $lists
                        ->whereIn('email_lists.id', $listIds === [] ? [0] : $listIds)
                        ->whereNull('email_list_recipient.unsubscribed_at'));
            })
            ->orderBy('id');
    }
}
