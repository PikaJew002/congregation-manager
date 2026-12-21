<?php

namespace App\Modules\Email\Models;

use App\Models\Concerns\BelongsToTeam;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A named group of contacts an email can go to, such as "Board" or
 * "Newsletter". A contact on a list gets its emails until they unsubscribe
 * from it (unsubscribed_at on the membership) or stop all mail (the
 * contact's own status).
 *
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string|null $description
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read int|null $members_count
 */
class EmailList extends Model
{
    use BelongsToTeam;

    protected $fillable = [
        'team_id',
        'name',
        'description',
    ];

    /**
     * Everyone ever put on the list, including those who left it.
     *
     * @return BelongsToMany<EmailRecipient, $this>
     */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(EmailRecipient::class, 'email_list_recipient')
            ->withPivot('unsubscribed_at')
            ->withTimestamps();
    }

    /**
     * Members who would get an email sent to this list now.
     *
     * @return BelongsToMany<EmailRecipient, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->recipients()
            ->wherePivotNull('unsubscribed_at')
            ->where('email_recipients.status', 'subscribed');
    }

    /**
     * @return BelongsToMany<Email, $this>
     */
    public function emails(): BelongsToMany
    {
        return $this->belongsToMany(Email::class, 'email_email_list');
    }
}
