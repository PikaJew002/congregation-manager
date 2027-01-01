<?php

namespace App\Modules\ZoomRecordings\Models;

use App\Models\Concerns\BelongsToTeam;
use App\Storage\CongregationStorage;
use App\Support\HebrewCalendar;
use App\Support\Lists\ListSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $team_id
 * @property string $meeting_uuid
 * @property string|null $meeting_id
 * @property string $title
 * @property string|null $service
 * @property string|null $speaker
 * @property string|null $torah_portion
 * @property string|null $search_text
 * @property array<string, mixed>|null $hebcal
 * @property Carbon|null $recorded_at
 * @property int|null $duration_minutes
 * @property string|null $download_url
 * @property string|null $download_token
 * @property string|null $recording_file_id
 * @property string $status
 * @property string|null $failed_step
 * @property string|null $media_step
 * @property string|null $error
 * @property string|null $source_path
 * @property int|null $source_height
 * @property array{id: string, key: string, bytes: int, part_size: int, parts: int}|null $upload
 * @property string|null $hls_path
 * @property Carbon|null $published_at
 * @property string|null $public_token
 * @property Carbon|null $archived_at
 * @property list<array{at: string, message: string}>|null $log
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class ZoomRecording extends Model
{
    use BelongsToTeam;

    protected $fillable = [
        'team_id',
        'meeting_uuid',
        'meeting_id',
        'title',
        'service',
        'speaker',
        'torah_portion',
        'hebcal',
        'recorded_at',
        'duration_minutes',
        'download_url',
        'download_token',
        'recording_file_id',
        'status',
        'failed_step',
        'error',
        'source_path',
        'source_height',
        'upload',
        'media_step',
        'hls_path',
        'published_at',
        'public_token',
        'archived_at',
        'log',
    ];

    protected $hidden = [
        'download_url',
        'download_token',
        'hebcal',
        'upload',
        'public_token',
        'search_text',
    ];

    /** What searchableText() is made of. */
    private const SEARCHED = ['team_id', 'title', 'service', 'speaker', 'torah_portion', 'recorded_at'];

    protected static function booted(): void
    {
        static::saving(function (ZoomRecording $recording) {
            if ($recording->search_text === null || $recording->isDirty(self::SEARCHED)) {
                $recording->search_text = $recording->searchableText();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'recorded_at' => 'datetime',
            'download_token' => 'encrypted',
            'published_at' => 'datetime',
            'archived_at' => 'datetime',
            'log' => 'array',
            'hebcal' => 'array',
            'upload' => 'array',
        ];
    }

    public function note(string $message): void
    {
        $log = $this->log ?? [];
        $log[] = ['at' => now()->toIso8601String(), 'message' => $message];
        $this->update(['log' => $log]);
    }

    /** Archived recordings keep their files but are left out of the public feed. */
    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** Statuses where processing is done. Older recordings ended as "manifested". */
    public const FINISHED = ['completed', 'manifested'];

    /** Processing is done and there is something to watch. */
    public function isFinished(): bool
    {
        return in_array($this->status, self::FINISHED, true) && filled($this->hls_path);
    }

    /** Someone put it on the website. An archived recording keeps this, so restoring puts it back. */
    public function isPublished(): bool
    {
        return $this->published_at !== null;
    }

    /**
     * Finished recordings nobody has published or archived yet.
     *
     * @param  Builder<ZoomRecording>  $query
     */
    #[Scope]
    protected function awaitingPublishing(Builder $query): void
    {
        $query->whereIn('status', self::FINISHED)
            ->whereNotNull('hls_path')
            ->whereNull('published_at')
            ->whereNull('archived_at');
    }

    /** Names a new recording's folder and its preview link, so neither can be guessed. */
    public static function newPublicToken(): string
    {
        return Str::random(40);
    }

    /** The unlisted page anyone with the link can watch, while there is one. */
    public function previewUrl(): ?string
    {
        return $this->public_token !== null && $this->isFinished() && ! $this->isArchived()
            ? route('zoom-recordings.preview', $this->public_token)
            : null;
    }

    /**
     * What a page needs to play the recording.
     *
     * @return array{title: string, service_title: string, speaker: string|null, torah_portion: string|null, hls: string|null, mp4: string|null, poster: string|null}
     */
    public function forPlayer(): array
    {
        $url = fn (string $path) => $this->isFinished() ? CongregationStorage::publicUrl($this->team, $path) : null;

        return [
            'title' => $this->title,
            'service_title' => $this->serviceTitle(),
            'speaker' => $this->speaker ?: null,
            'torah_portion' => $this->torah_portion ?: null,
            'hls' => $url((string) $this->hls_path),
            'mp4' => $url($this->directory().'/source.mp4'),
            'poster' => $url($this->directory().'/poster.jpg'),
        ];
    }

    public const DEFAULT_SERVICE = HebrewCalendar::DEFAULT_SERVICE;

    /**
     * The recording's date where the congregation meets. Zoom reports UTC, so
     * an evening service in the Americas would otherwise land on the next day.
     */
    public function localDate(): ?CarbonImmutable
    {
        if ($this->recorded_at === null) {
            return null;
        }

        return CarbonImmutable::parse($this->recorded_at)->setTimezone($this->team->localTimezone());
    }

    public function serviceLabel(): string
    {
        return filled($this->service) ? (string) $this->service : self::DEFAULT_SERVICE;
    }

    /** "Shabbat Morning Service - Nov 21, 2026"; the date is always appended. */
    public function serviceTitle(): string
    {
        $date = $this->localDate();

        return $this->serviceLabel().($date ? ' - '.$date->format('M j, Y') : '');
    }

    /** What the Recordings page searches, with the service date as it is shown there. */
    public function searchableText(): string
    {
        return ListSearch::text([$this->title, $this->serviceLabel(), $this->speaker, $this->torah_portion], $this->localDate());
    }

    public function directory(): string
    {
        $prefix = trim(ZoomRecordingSetting::forTeam($this->team)->r2_prefix, '/');

        return $prefix.'/'.$this->folder();
    }

    /** Recordings from before public_token are in a folder named by id alone. */
    public function folder(): string
    {
        return $this->public_token === null ? (string) $this->id : $this->id.'-'.$this->public_token;
    }
}
