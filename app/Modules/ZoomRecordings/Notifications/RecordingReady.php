<?php

namespace App\Modules\ZoomRecordings\Notifications;

use App\Modules\ZoomRecordings\Models\ZoomRecording;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells a congregation's admins that a recording is waiting to be published.
 * Sent with the platform's mailer, not the congregation's own account.
 */
class RecordingReady extends Notification implements ShouldQueue
{
    use Queueable;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public ZoomRecording $recording) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $recording = $this->recording;

        return (new MailMessage)
            ->subject(__('Ready to publish: :title', ['title' => $recording->serviceTitle()]))
            ->markdown('mail.recording-ready', [
                'recording' => $recording,
                'congregation' => $recording->team->name,
                'previewUrl' => $recording->previewUrl(),
                // Opens a page with a Publish button. Mail scanners follow
                // links, so the link itself must not publish.
                'publishUrl' => route('zoom-recordings.review', [$recording->team->slug, $recording->id]),
            ]);
    }
}
