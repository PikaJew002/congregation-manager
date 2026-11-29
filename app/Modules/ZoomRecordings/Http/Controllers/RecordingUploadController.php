<?php

namespace App\Modules\ZoomRecordings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\ZoomRecordings\Actions\RecordingUpload;
use App\Modules\ZoomRecordings\Jobs\LookUpRecordingDate;
use App\Modules\ZoomRecordings\Models\ZoomRecording;
use App\Storage\CongregationStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * JSON endpoints the Recordings page uses to upload an MP4 straight to the
 * congregation's bucket: start, sign parts, complete, cancel.
 */
class RecordingUploadController extends Controller
{
    public function store(Request $request, Team $current_team, RecordingUpload $uploads): JsonResponse
    {
        if (($problem = CongregationStorage::uploadProblem($current_team)) !== null) {
            return response()->json(['message' => $problem], 422);
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'service' => ['nullable', 'string', 'max:255'],
            'recorded_at' => ['required', 'date'],
            'filename' => ['required', 'string', 'max:255', 'regex:/\.mp4$/i'],
            'bytes' => ['required', 'integer', 'min:1', 'max:'.RecordingUpload::MAX_BYTES],
        ], [
            'filename.regex' => 'Upload an MP4 file.',
            'bytes.max' => 'The file is larger than 20 GB.',
        ]);

        try {
            $recording = $uploads->start($current_team, $data);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        LookUpRecordingDate::dispatch($recording->id)->afterResponse();

        return response()->json([
            'recording_id' => $recording->id,
            'part_size' => $recording->upload['part_size'] ?? 0,
            'parts' => $recording->upload['parts'] ?? 0,
        ], 201);
    }

    public function parts(Request $request, Team $current_team, ZoomRecording $recording, RecordingUpload $uploads): JsonResponse
    {
        abort_unless($recording->team_id === $current_team->id, 404);
        $data = $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:50'],
            'parts.*' => ['integer', 'min:1', 'max:'.RecordingUpload::MAX_PARTS],
        ]);

        try {
            return response()->json(['urls' => $uploads->partUrls($recording, array_values(array_map('intval', $data['parts'])))]);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function complete(Request $request, Team $current_team, ZoomRecording $recording, RecordingUpload $uploads): JsonResponse
    {
        abort_unless($recording->team_id === $current_team->id, 404);
        $data = $request->validate([
            'parts' => ['required', 'array', 'min:1', 'max:'.RecordingUpload::MAX_PARTS],
            'parts.*.number' => ['required', 'integer', 'min:1'],
            'parts.*.etag' => ['required', 'string', 'max:255'],
        ]);

        try {
            $uploads->complete($recording, array_values($data['parts']));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function destroy(Team $current_team, ZoomRecording $recording, RecordingUpload $uploads): JsonResponse
    {
        abort_unless($recording->team_id === $current_team->id, 404);
        abort_unless($recording->status === RecordingUpload::STATUS, 422);

        $uploads->cancel($recording);

        return response()->json(['ok' => true]);
    }
}
