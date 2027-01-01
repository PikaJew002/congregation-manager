<?php

namespace App\Modules\Email\Models;

use App\Models\Concerns\BelongsToTeam;
use App\Models\Team;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One email a congregation sends: either recurring (on some weekdays at a
 * time) or one-time (at send_at). Each send becomes an EmailRun holding the
 * finished text.
 *
 * @property int $id
 * @property int $team_id
 * @property string $name
 * @property string $status draft, scheduled or sent
 * @property string $send_mode recurring or once
 * @property string $subject
 * @property string $body
 * @property list<array{key: string, value: string}>|null $variables
 * @property list<int>|null $send_days
 * @property string|null $send_time
 * @property CarbonImmutable|null $send_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Team|null $team
 * @property-read Collection<int, EmailList> $lists
 * @property-read Collection<int, EmailRecipient> $recipients
 */
class Email extends Model
{
    use BelongsToTeam;

    public const RECURRING = 'recurring';

    public const ONCE = 'once';

    protected $fillable = [
        'team_id',
        'name',
        'status',
        'send_mode',
        'subject',
        'body',
        'variables',
        'send_days',
        'send_time',
        'send_at',
    ];

    /** The Sent page finds runs by their email's name as it is now. */
    protected static function booted(): void
    {
        static::updated(function (Email $email) {
            if ($email->wasChanged('name')) {
                EmailRun::indexSearch(EmailRun::query()->where('email_id', $email->id)->with('email'));
            }
        });

        // Before the delete, while the runs still say which email they are of.
        static::deleting(function (Email $email) {
            EmailRun::withoutTimestamps(fn () => EmailRun::query()->where('email_id', $email->id)->with('team')
                ->eachById(fn (EmailRun $run) => $run->update(['email_id' => null])));
        });
    }

    protected function casts(): array
    {
        return [
            'variables' => 'array',
            'send_days' => 'array',
            'send_at' => 'immutable_datetime',
        ];
    }

    /**
     * Emails with every word typed somewhere in their name or subject.
     *
     * @param  Builder<Email>  $query
     */
    #[Scope]
    protected function matching(Builder $query, string $typed): void
    {
        foreach (preg_split('/\s+/', trim($typed), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            // "!" escapes LIKE wildcards in both MySQL and SQLite.
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%';

            $query->where(fn (Builder $query) => $query
                ->whereRaw("emails.name like ? escape '!'", [$like])
                ->orWhereRaw("emails.subject like ? escape '!'", [$like]));
        }
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    /**
     * @return HasMany<EmailRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(EmailRun::class);
    }

    /**
     * The lists this email goes to.
     *
     * @return BelongsToMany<EmailList, $this>
     */
    public function lists(): BelongsToMany
    {
        return $this->belongsToMany(EmailList::class, 'email_email_list');
    }

    /**
     * Contacts this email goes to one by one, whatever lists they are on.
     *
     * @return BelongsToMany<EmailRecipient, $this>
     */
    public function recipients(): BelongsToMany
    {
        return $this->belongsToMany(EmailRecipient::class, 'email_email_recipient');
    }

    public function isRecurring(): bool
    {
        return $this->send_mode === self::RECURRING;
    }

    /**
     * Weekdays it goes out on, 0 (Sunday) to 6, in order.
     *
     * @return list<int>
     */
    public function sendDays(): array
    {
        $days = array_values(array_unique(array_map('intval', $this->send_days ?? [])));
        sort($days);

        return $days;
    }

    /**
     * The next time this email goes out by its own settings, in the
     * congregation's time zone, whether or not it is switched on. Null when it
     * has no day or time to go by.
     */
    public function nextSendAt(Team $team, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $localNow = ($now ?? CarbonImmutable::now())->setTimezone($team->localTimezone());

        if (! $this->isRecurring()) {
            return $this->send_at?->setTimezone($team->localTimezone());
        }

        $days = $this->sendDays();

        if ($days === [] || blank($this->send_time)) {
            return null;
        }

        for ($ahead = 0; $ahead <= 7; $ahead++) {
            $candidate = $localNow->addDays($ahead)->setTimeFromTimeString($this->send_time);

            if (in_array($candidate->dayOfWeek, $days, true) && $candidate->gte($localNow)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * This email's own variables as key => value.
     *
     * @return array<string, string>
     */
    public function variableMap(): array
    {
        return self::mapVariables($this->variables);
    }

    /**
     * A stored list of {key, value} as key => value. The list comes from a
     * JSON column, so rows without a usable name are skipped.
     *
     * @param  array<array-key, mixed>|null  $variables
     * @return array<string, string>
     */
    public static function mapVariables(?array $variables): array
    {
        $map = [];

        foreach ($variables ?? [] as $variable) {
            $key = is_array($variable) ? ($variable['key'] ?? null) : null;

            if (is_string($key) && $key !== '') {
                $value = $variable['value'] ?? '';
                $map[$key] = is_scalar($value) ? (string) $value : '';
            }
        }

        return $map;
    }
}
