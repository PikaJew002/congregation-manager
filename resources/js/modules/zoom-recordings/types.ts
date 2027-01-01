export type RecordingStatus =
    | 'receiving'
    | 'received'
    | 'downloading'
    | 'downloaded'
    | 'transcoding'
    | 'uploading'
    | 'uploaded'
    | 'manifested'
    | 'completed'
    | 'failed';

export type RecordingStep =
    | 'upload'
    | 'download'
    | 'transcode'
    | 'rendition:360p'
    | 'rendition:480p'
    | 'rendition:720p'
    | 'rendition:1080p'
    | 'poster'
    | 'manifest';

export type ZoomRecording = {
    id: number;
    meeting_id: string | null;
    title: string;
    service: string | null;
    speaker: string | null;
    torah_portion: string | null;
    recorded_at: string | null;
    duration_minutes: number | null;
    status: RecordingStatus;
    failed_step: RecordingStep | null;
    error: string | null;
    hls_path: string | null;
    published_at: string | null;
    /** The unlisted page anyone with the link can watch. */
    preview_url: string | null;
    archived_at: string | null;
    log: Array<{ at: string; message: string }> | null;
    created_at: string;
};

/** What a page needs to play a recording. */
export type PlayerRecording = {
    title: string;
    service_title: string;
    speaker: string | null;
    torah_portion: string | null;
    hls: string | null;
    mp4: string | null;
    poster: string | null;
};

export type ZoomRecordingSettings = {
    r2_prefix: string;
    public_media_url: string | null;
    storage_problem: string | null;
    storage_settings_url: string;
    preferred_recording_type: string;
    has_webhook_secret: boolean;
    webhook_url: string;
};

/** The page props that change as recordings are added and processed. */
export const recordingListProps = ['recordings', 'counts', 'anyProcessing'];
