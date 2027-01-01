<?php

namespace App\Modules\Email\Models;

use App\Models\Concerns\BelongsToTeam;
use App\Models\Concerns\HasSearchText;
use App\Models\Team;
use App\Support\Lists\ListSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $team_id
 * @property string $email
 * @property string|null $name
 * @property string $status
 * @property string|null $status_reason
 * @property int $soft_bounce_count
 * @property string $unsubscribe_token
 * @property CarbonImmutable|null $unsubscribed_at
 */
class EmailRecipient extends Model
{
    use BelongsToTeam, HasSearchText;

    protected $fillable = [
        'team_id',
        'email',
        'name',
        'status',
        'status_reason',
        'soft_bounce_count',
        'unsubscribe_token',
        'unsubscribed_at',
    ];

    protected function casts(): array
    {
        return [
            'unsubscribed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (EmailRecipient $recipient) {
            $recipient->unsubscribe_token ??= Str::random(64);
        });
    }

    protected function searchedColumns(): array
    {
        return ['email', 'name'];
    }

    /** Who a contact is, for lists of contacts and of emails sent to them. */
    public function searchableText(): string
    {
        return ListSearch::text([$this->name, $this->email]);
    }

    /**
     * Contacts a search finds: by words, or by what was typed anywhere in the
     * name or address, so "smith" finds bobsmith@example.com.
     *
     * @param  Builder<EmailRecipient>  $query
     */
    #[Scope]
    protected function matching(Builder $query, ListSearch $search): void
    {
        if ($search->value() === '') {
            return;
        }

        // "!" escapes LIKE wildcards in both MySQL and SQLite.
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search->value()).'%';

        $query->where(fn (Builder $query) => $search->apply($query)
            ->orWhereRaw("email_recipients.email like ? escape '!'", [$like])
            ->orWhereRaw("email_recipients.name like ? escape '!'", [$like]));
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return HasMany<EmailDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(EmailDelivery::class);
    }

    /**
     * Lists this contact was put on, including any they left
     * (pivot unsubscribed_at).
     *
     * @return BelongsToMany<EmailList, $this>
     */
    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(EmailList::class, 'email_list_recipient')
            ->withPivot('unsubscribed_at')
            ->withTimestamps();
    }

    /**
     * The link to stop getting mail. With a run, the page offers to leave the
     * lists that run went to; without one, only to stop all mail.
     */
    public function unsubscribeUrl(?EmailRun $run = null): string
    {
        return route('email.unsubscribe', array_filter([
            'token' => $this->unsubscribe_token,
            'run' => $run?->id,
        ]));
    }
}
