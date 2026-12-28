<?php

namespace App\Modules\ZoomRecordings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\ZoomRecordings\Actions\DispatchRecordingPipeline;
use App\Modules\ZoomRecordings\Jobs\LookUpRecordingDate;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Modules\ZoomRecordings\Models\ZoomRecordingSetting;
use App\Support\Modules\ModuleAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class ZoomWebhookController extends Controller
{
    public function __invoke(Request $request, Team $team, ModuleAccess $access, DispatchRecordingPipeline $pipeline): JsonResponse|Response
    {
        abort_unless($access->isEnabled($team, 'zoom-recordings'), 404);

        $settings = ZoomRecordingSetting::forTeam($team);
        $secret = (string) $settings->webhook_secret;
        if ($secret === '') {
            Log::warning('Refused a Zoom webhook: no webhook secret is saved.', ['team' => $team->uuid]);
            abort(403);
        }
        $payload = $request->json()->all();

        $event = (string) ($payload['event'] ?? '');

        if ($event === 'endpoint.url_validation') {
            $this->log($team, 'Answered Zoom URL validation.', $event);
            $plain = (string) data_get($payload, 'payload.plainToken');

            return response()->json([
                'plainToken' => $plain,
                'encryptedToken' => hash_hmac('sha256', $plain, $secret),
            ]);
        }

        $this->verifySignature($request, $secret, $team, $event);

        if ($event !== 'recording.completed') {
            $this->log($team, 'Ignored a Zoom webhook event.', $event, ['meeting_uuid' => data_get($payload, 'payload.object.uuid')]);

            return response('ignored', 200);
        }

        $object = data_get($payload, 'payload.object', []);
        $file = $this->preferredFile($object, $settings->preferred_recording_type);
        $downloadUrl = $file['download_url'] ?? null;
        $downloadToken = data_get($payload, 'download_token') ?? data_get($payload, 'payload.download_token');

        if (! $file || empty($object['uuid']) || blank($downloadUrl) || blank($downloadToken)) {
            Log::warning('Zoom recording.completed had no usable recording file.', [
                'team' => $team->uuid,
                'meeting_uuid' => $object['uuid'] ?? null,
                'topic' => $object['topic'] ?? null,
                'has_mp4' => (bool) $file,
                'has_download_url' => filled($downloadUrl),
                'has_download_token' => filled($downloadToken),
                'files' => collect(is_array($object['recording_files'] ?? null) ? $object['recording_files'] : [])
                    ->map(fn ($f) => ($f['file_type'] ?? '?').':'.($f['recording_type'] ?? '?'))
                    ->values()
                    ->all(),
            ]);

            return response('no recording file', 200);
        }

        $recording = ZoomRecording::query()->firstOrCreate(
            ['team_id' => $team->id, 'meeting_uuid' => $object['uuid']],
            [
                'meeting_id' => $object['id'] ?? null,
                'title' => $object['topic'] ?? 'Recording',
                // Zoom sends UTC ("...Z"); convert any other offset so the stored time is UTC.
                'recorded_at' => filled($object['start_time'] ?? null) ? CarbonImmutable::parse($object['start_time'])->utc() : null,
                'duration_minutes' => $object['duration'] ?? null,
                'download_url' => $downloadUrl,
                'download_token' => $downloadToken,
                'recording_file_id' => $file['id'] ?? null,
                'status' => 'received',
                'public_token' => ZoomRecording::newPublicToken(),
            ],
        );

        if (! $recording->wasRecentlyCreated && blank($recording->source_path)) {
            $recording->update([
                'download_url' => $downloadUrl,
                'download_token' => $downloadToken,
                'recording_file_id' => $file['id'] ?? null,
            ]);
        }

        $this->log(
            $team,
            $recording->wasRecentlyCreated ? 'Received a Zoom recording; starting processing.' : 'Zoom resent a recording already received.',
            $event,
            ['meeting_uuid' => $object['uuid'], 'recording_id' => $recording->id, 'status' => $recording->status, 'topic' => $object['topic'] ?? null],
        );

        if ($recording->wasRecentlyCreated) {
            LookUpRecordingDate::dispatch($recording->id)->afterResponse();
            $pipeline->handle($recording);
        }

        return response('ok', 200);
    }

    private function verifySignature(Request $request, string $secret, Team $team, string $event): void
    {
        $timestamp = (string) $request->header('x-zm-request-timestamp');
        $signature = (string) $request->header('x-zm-signature');

        $reason = match (true) {
            $timestamp === '' || abs(time() - (int) $timestamp) >= 300 => 'stale or missing timestamp',
            ! hash_equals('v0='.hash_hmac('sha256', 'v0:'.$timestamp.':'.$request->getContent(), $secret), $signature) => 'signature mismatch',
            default => null,
        };

        if ($reason !== null) {
            Log::warning('Refused a Zoom webhook: '.$reason.'.', ['team' => $team->uuid, 'event' => $event]);
            abort(401);
        }
    }

    /**
     * One line per webhook, so the logs say which path a 200 took.
     *
     * @param  array<string, mixed>  $context
     */
    private function log(Team $team, string $message, string $event, array $context = []): void
    {
        Log::info($message, ['team' => $team->uuid, 'event' => $event, ...$context]);
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>|null
     */
    private function preferredFile(array $object, string $preferred): ?array
    {
        $files = collect(is_array($object['recording_files'] ?? null) ? $object['recording_files'] : [])->filter(fn ($file) => ($file['file_type'] ?? null) === 'MP4');
        $match = $files->firstWhere('recording_type', $preferred);

        return $match ?: $files->first();
    }
}
