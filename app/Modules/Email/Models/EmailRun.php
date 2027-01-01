<?php

namespace App\Modules\Email\Models;

use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasSearchText;
use App\Models\Team;
use App\Support\Lists\ListSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $team_id
 * @property int|null $email_id
 * @property Carbon $scheduled_for
 * @property string $status
 * @property string|null $pause_reason
 * @property Carbon|null $paused_at
 * @property string $subject
 * @property string $body
 * @property list<int>|null $list_ids The lists it went to; null on runs from before lists.
 * @property list<int>|null $recipient_ids Contacts it went to one by one.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Email|null $email
 * @property-read int|null $deliveries_count
 * @property-read int|null $sent_count
 * @property-read int|null $failed_count
 * @property-read int|null $retryable_count
 */
class EmailRun extends Model
{
    use BelongsToTeam, HasSearchText;

    protected $fillable = [
        'team_id',
        'email_id',
        'scheduled_for',
        'status',
        'pause_reason',
        'paused_at',
        'subject',
        'body',
        'list_ids',
        'recipient_ids',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_for' => 'datetime',
            'paused_at' => 'datetime',
            'list_ids' => 'array',
            'recipient_ids' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * The email this run sent. Null once that email has been deleted.
     *
     * @return BelongsTo<Email, $this>
     */
    public function email(): BelongsTo
    {
        return $this->belongsTo(Email::class);
    }

    /**
     * @return HasMany<EmailDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(EmailDelivery::class);
    }

    protected function searchedColumns(): array
    {
        return ['team_id', 'email_id', 'subject', 'scheduled_for'];
    }

    /** What the Sent page searches: the email, subject and send date shown there. */
    public function searchableText(): string
    {
        return ListSearch::text(
            [$this->email->name ?? 'Deleted email', $this->subject],
            CarbonImmutable::parse($this->scheduled_for)->setTimezone($this->team->localTimezone()),
        );
    }

    /**
     * Whether this run still means to reach the contact: they were chosen one
     * by one, or are still on one of its lists. Runs from before lists went
     * to everyone.
     */
    public function stillReaches(EmailRecipient $recipient): bool
    {
        if ($this->list_ids === null) {
            return true;
        }

        if (in_array($recipient->id, $this->recipient_ids ?? [], true)) {
            return true;
        }

        return $recipient->lists()
            ->whereIn('email_lists.id', $this->list_ids)
            ->wherePivotNull('unsubscribed_at')
            ->exists();
    }

    /**
     * Lists this run went to that the contact is still on.
     *
     * @return Collection<int, EmailList>
     */
    public function listsFor(EmailRecipient $recipient): Collection
    {
        return $recipient->lists()
            ->whereIn('email_lists.id', $this->list_ids ?? [])
            ->wherePivotNull('unsubscribed_at')
            ->orderBy('name')
            ->get();
    }
}
