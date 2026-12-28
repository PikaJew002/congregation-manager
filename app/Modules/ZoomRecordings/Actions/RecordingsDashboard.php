<?php

namespace App\Modules\ZoomRecordings\Actions;

use App\Models\Team;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Storage\CongregationStorage;

/**
 * The Recordings card on the dashboard: the latest published recording, what
 * is waiting to be published or still processing, and anything that failed.
 */
class RecordingsDashboard
{
    private const STEP_LABELS = [
        'download' => 'downloading from Zoom',
        'transcode' => 'transcoding',
        'rendition:360p' => 'encoding the 360p video',
        'rendition:480p' => 'encoding the 480p video',
        'rendition:720p' => 'encoding the 720p video',
        'rendition:1080p' => 'encoding the 1080p video',
        'poster' => 'grabbing the poster image',
        'manifest' => 'updating the website list',
    ];

    /**
     * @return array<string, mixed> The card, shaped as ProvidesDashboard describes.
     */
    public function handle(Team $team): array
    {
        $href = route('zoom-recordings.index', $team->slug);
        $recordings = fn () => ZoomRecording::query()->forTeam($team)->with('team');

        $latest = $recordings()
            ->whereIn('status', ZoomRecording::FINISHED)
            ->whereNotNull('published_at')
            ->whereNull('archived_at')
            ->latest('recorded_at')
            ->first();

        $published = $recordings()->whereIn('status', ZoomRecording::FINISHED)->whereNotNull('published_at')->whereNull('archived_at')->count();
        $waiting = $recordings()->awaitingPublishing()->latest('recorded_at')->get();
        $failed = $recordings()->where('status', 'failed')->latest('recorded_at')->get();
        $processing = $recordings()->whereNotIn('status', [...ZoomRecording::FINISHED, 'failed'])->count();

        return [
            'headline' => $latest
                ? [
                    'title' => $latest->serviceTitle(),
                    'detail' => collect([$latest->speaker, $latest->torah_portion])->filter()->implode(' · ') ?: null,
                    'status' => ['label' => 'Latest on the website', 'tone' => 'success'],
                ]
                : [
                    'title' => 'No recordings yet',
                    'detail' => 'Recordings appear here after Zoom sends them.',
                    'status' => null,
                ],
            'stats' => [
                ['label' => 'Published', 'value' => (string) $published],
                ['label' => 'Unpublished', 'value' => (string) $waiting->count(), 'tone' => $waiting->isNotEmpty() ? 'warning' : 'muted'],
                ['label' => 'Processing', 'value' => (string) $processing, 'tone' => $processing > 0 ? 'warning' : 'muted'],
                ['label' => 'Failed', 'value' => (string) $failed->count(), 'tone' => $failed->isNotEmpty() ? 'danger' : 'muted'],
            ],
            'attention' => collect(($storageProblem = CongregationStorage::problem($team)) === null ? [] : [[
                'title' => 'Recordings storage is not ready',
                'detail' => $storageProblem.' New recordings will not be processed until it is.',
                'href' => route('teams.edit', $team->slug),
                'tone' => 'danger',
            ]])->concat($failed->take(5)->map(fn (ZoomRecording $recording) => [
                'title' => 'Recording failed: '.$recording->serviceTitle(),
                'detail' => $recording->failed_step
                    ? 'Stopped while '.(self::STEP_LABELS[$recording->failed_step] ?? $recording->failed_step).'. Retry it from Recordings.'
                    : 'Retry it from Recordings.',
                'href' => $href,
                'tone' => 'danger',
            ]))->concat($waiting->take(5)->map(fn (ZoomRecording $recording) => [
                'title' => 'Waiting to be published: '.$recording->serviceTitle(),
                'detail' => 'It is not on the website yet. Watch it and publish it.',
                'href' => route('zoom-recordings.review', [$team->slug, $recording->id]),
                'tone' => 'warning',
            ]))->values()->all(),
            'activity' => $recordings()->latest('updated_at')->limit(5)->get()->map(fn (ZoomRecording $recording) => [
                'at' => $recording->updated_at->toIso8601String(),
                'title' => match (true) {
                    in_array($recording->status, ZoomRecording::FINISHED, true) && $recording->isArchived() => 'Recording archived',
                    in_array($recording->status, ZoomRecording::FINISHED, true) && ! $recording->isPublished() => 'Recording ready to publish',
                    in_array($recording->status, ZoomRecording::FINISHED, true) => 'Recording published',
                    $recording->status === 'failed' => 'Recording failed',
                    default => 'Recording processing',
                },
                'detail' => $recording->serviceTitle(),
                'href' => $href,
            ])->values()->all(),
        ];
    }
}
