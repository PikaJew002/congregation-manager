# Congregation recordings bucket

Each congregation keeps its recordings in its own Cloudflare R2 bucket. The platform still does the work: the media worker downloads from Zoom, encodes HLS and makes the poster. It writes the results into the congregation's bucket with a short-lived credential that covers one recording's folder and nothing else. The congregation's website plays from its own bucket and domain, and the congregation pays for storing its own recordings.

## What we have today

- Two platform buckets in one Cloudflare account, reached with one key from `.env` (`R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_ENDPOINT`):
    - `files` disk (`R2_FILES_BUCKET`, `congregation-manager-files`): private. Slides, templates, generated decks, and the private copy of each recording's `source.mp4`.
    - `r2-public` disk (`R2_BUCKET`, `R2_PUBLIC_URL`, `congregation-manager-recordings`): public. Every congregation's HLS streams, public `source.mp4`, `poster.jpg` and `recordings.json`, separated by `zoom_recording_settings.r2_prefix`.
- The media worker (`media-worker/`) holds the same key and both bucket names as Worker variables and secrets, and passes them to every container through `envVars`. `job.php` downloads from Zoom into the private bucket, then copies the MP4 to the public bucket. Each rendition and the poster read the private copy and write to the public bucket.
- Laravel writes the master playlist (`MediaWorker::finish`) and `recordings.json` (`UpdateManifest`) to `r2-public`, and `DeleteRecording` deletes from both buckets. Without `MEDIA_WORKER_URL`, `DownloadRecording` and `TranscodeAndUpload` do the same work on the queue, against the same two disks.
- `zoom_recording_settings.public_base_url` is per congregation already. It defaults to `R2_PUBLIC_URL` and is used to build manifest and MCP links.
- The private copy of every MP4 stays in the private bucket until the recording is deleted.

## Decisions

- **Bring your own R2 bucket, R2 only.** The bucket, its key and its public URL belong to the congregation and live on `teams`, like the MailChannels account, so any module that publishes public files can use them. Zoom recordings is the first. There is no fallback to a platform bucket: a congregation without working storage gets no recordings processed, just as a congregation without a checked domain sends no email.
- **The congregation gives us one narrow key.** An R2 API token with **Object Read & Write** on **their one bucket**: the access key ID and secret access key. No Admin token and no Cloudflare API token. Tested against R2 on 2026-11-28: a key that narrow can mint scoped temporary credentials, and R2 enforces the prefix, the action list, expiry and the parent's bucket.
- **The worker never sees the congregation's key.** Laravel signs a temporary credential locally (an HS256 JWT signed with the parent secret, following Cloudflare's "client-side signing"). It is bound to the bucket and the recording's folder, lists only the S3 actions the step needs, and expires. It travels in the signed job body. We do not call the Temporary Credentials REST endpoint: it needs a Cloudflare API token whose required permission is not documented, and it does not support action lists yet.
- **No delete or list from the worker.** Job credentials allow `PutObject`, `GetObject`, `HeadObject` and the multipart actions. A leaked job body can add files to one recording's folder until it expires. Deleting stays in Laravel, which uses the congregation's key directly.
- **Recordings no longer touch the private bucket.** The download step writes `source.mp4` to the congregation's bucket only, and renditions and the poster read it back from there. The private bucket goes back to holding only app files (slides, templates, decks). This removes the second copy of every MP4. A retry still does not need a live Zoom token, because the MP4 is already in their bucket.
- **The congregation sets CORS; we check it.** Their key cannot change bucket settings, so we show the CORS rule with a copy button, and the check proves it works from the browser's side (see below). The rule allows every origin, `GET` and `HEAD` only, so cached responses never lack the header.

## Storage settings

A new **Recordings storage** section on the congregation settings page (`teams/Edit`), below Email sending, for people who can update the congregation. Like Email sending, it is shown whether or not Zoom recordings is on.

New columns on `teams`:

| Column                                | Notes                                                                                                                                       |
| ------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------- |
| `r2_account_id`                       | 32 hex characters. With `r2_jurisdiction` it gives the S3 endpoint and the JWT audience.                                                    |
| `r2_jurisdiction`                     | `default` or `eu`. Endpoint is `https://{account}.r2.cloudflarestorage.com` or `https://{account}.eu.r2.cloudflarestorage.com`.             |
| `r2_bucket`                           | The bucket name.                                                                                                                            |
| `r2_access_key_id`                    | The token's access key ID. Also the JWT issuer and the temporary access key ID.                                                             |
| `r2_secret_access_key`                | `text`, cast `encrypted`, in `$hidden`. The page gets `has_r2_secret_access_key`. Same save/clear handling as the MailChannels key.         |
| `public_media_url`                    | The bucket's public address: their custom domain (recommended) or the `r2.dev` address. Replaces `zoom_recording_settings.public_base_url`. |
| `storage_checked_at`, `storage_check` | `json` of the last check (one entry per step below, passed or failed with a reason).                                                        |

The columns are saved through `UpdateTeamStorageRequest` and `TeamStorageController`, not `SaveTeamRequest`, and are not fillable, so the general team update cannot touch them. Changing the account, bucket, key or URL clears `storage_check`.

Routes, next to the email-sending ones:

- `PATCH settings/teams/{team}/storage` (save)
- `POST settings/teams/{team}/storage/check` (`throttle:6,1`)

The section walks through setup in order. Each step links to the right Cloudflare page and says exactly what to pick:

1. **Bucket.** Create an R2 bucket. Turning on R2 needs a card on file even on the free tier, and we say so up front.
2. **Public access.** Connect a custom domain (for example `media.example.org`; the domain's DNS must be on Cloudflare), or turn on the `r2.dev` address, which Cloudflare rate-limits and does not recommend for production. Paste the address.
3. **CORS.** Paste this rule in the bucket's **Settings → CORS policy**:

    ```json
    [
        {
            "AllowedOrigins": ["*"],
            "AllowedMethods": ["GET", "HEAD"],
            "AllowedHeaders": ["Range"],
            "ExposeHeaders": ["Content-Length", "Content-Range", "ETag"],
            "MaxAgeSeconds": 86400
        }
    ]
    ```

4. **Key.** R2 → Manage API tokens → Create API token, **Object Read & Write**, **Apply to specific buckets only**, this bucket. Paste the access key ID and secret access key, plus the account ID.
5. **Check.** Runs the check below and shows each result.

## The check

`CongregationStorage::check(Team $team)` runs these in order, stops at the first failure, and stores the result. Every test object goes under `_cm-check/{random}/` and is deleted at the end.

1. **Key.** `PUT` and `HEAD` a small object with the congregation's key. A 403 means a wrong key, a key for another bucket, or a read-only key, and we say which is most likely.
2. **Scoped credential.** Mint a 5-minute credential for `_cm-check/{random}/` with the job action list. `PUT` inside the folder must succeed, and `PUT` just outside it must be refused. This catches an Admin or account-wide key being used in a way we did not expect, and any change in how R2 treats signed credentials.
3. **Public URL.** `GET {public_media_url}/_cm-check/{random}/check.txt` with an `Origin: https://example.org` header. It must return 200 with the right body, or the URL or public access is wrong.
4. **CORS.** That same response must carry `Access-Control-Allow-Origin: *` (or the origin we sent). Then a `Range: bytes=0-3` request must return 206 with `Content-Range` exposed.
5. **Cleanup.** Delete the test objects with the congregation's key.

`ZoomRecordingsModule`'s dashboard shows an attention item while Zoom recordings is on and storage has not passed. `zoom-recordings:check-storage` runs daily for congregations with the module on, so a revoked key or a broken domain shows before the next service, not when it fails.

## Building access per congregation

New `App\Storage\CongregationStorage`, outside the module so later modules can use it:

- `disk(Team $team): Filesystem` builds a named `s3` disk (`congregation-{id}`) from the team's columns, rebuilt when they change. It throws `StorageNotReady` when a field or the secret is missing. It does not require a passing check, so deleting or editing a recording still works if a later check fails. Starting a recording does require one (`DispatchRecordingPipeline`). Laravel uses it for the master playlist, `recordings.json`, deletes and the queue fallback. Tests swap it with `CongregationStorage::fake($team)`.
- `jobCredential(Team $team, string $prefix, int $ttl): array` returns `endpoint`, `bucket`, `access_key_id`, `secret_access_key` and `session_token`, signed locally:
    - Claims: `bucket`, `actions`, `paths.prefixPaths = [$prefix]`, `sub` = account ID, `iss` = access key ID, `aud` = endpoint host, `iat`, `exp`.
    - Header `{"alg":"HS256","typ":"JWT"}`, signed with the parent secret.
    - Temporary secret = SHA-256 hex of the JWT. Session token = `base64("jwt/" . jwt)`. Access key ID = the parent's.
- `publicUrl(Team $team, string $path): string` joins `public_media_url` and a path. Used for manifest entries and MCP links.

The job actions are one constant: `PutObject`, `GetObject`, `HeadObject`, `CreateMultipartUpload`, `UploadPart`, `CompleteMultipartUpload`, `AbortMultipartUpload`, `ListParts`.

## Media worker changes

**Laravel (`MediaWorker::run`).** Each job body gains `storage`, from `CongregationStorage::jobCredential($team, $recording->directory().'/', ttl)`.

- The TTL is `STALL_HOURS + 1` hours, so the Durable Object's automatic restarts of a lost step can still upload. A step that outlives it fails with a 403, and the retry button mints a fresh credential.
- If storage is not ready, the step fails at once with "Recordings storage is not set up or failed its last check", and the retry button works once it is fixed.

**Worker (`media-worker/src/index.ts`).**

- Validate that `storage` is present and has every field. Pass it to the container in the job body, not through `envVars`.
- Remove `R2_PUBLIC_BUCKET` from `wrangler.jsonc` and `Env`. Remove the R2 variables from `MediaContainer.envVars`: with recordings off the private bucket, the container needs no platform key at all.
- `R2_ENDPOINT`, `R2_FILES_BUCKET`, `R2_ACCESS_KEY_ID` and `R2_SECRET_ACCESS_KEY` come out of `wrangler.jsonc` and the Worker secrets. Delete those secrets after deploying.
- The stored `running` job now holds a live credential until it expires. It is already deleted when the step finishes. Never log the job body.

**Container (`job.php`).**

- `s3()` takes the job's `storage` and passes `credentials: ['key', 'secret', 'token']`. The SDK sends `X-Amz-Security-Token`.
- One bucket: `download` writes `source.mp4` to `storage.bucket` (reusing it if `HEAD` shows it is already there), and `rendition` and `poster` read it from there.
- Delete the `R2_FILES_BUCKET` and `R2_PUBLIC_BUCKET` paths.

**Callback.** `source_path` now names a key in the congregation's bucket. No other change.

## Laravel changes

- `UpdateManifest`, `MediaWorker::finish`, `TranscodeAndUpload`, `DownloadRecording` and `DeleteRecording` use `CongregationStorage::disk($team)` in place of `r2-public`.
    - `DownloadRecording` writes to the congregation's disk in place of `files`.
    - `TranscodeAndUpload` reads from it. (The queue path has the real key in Laravel, so it does not need a job credential.)
- `DeleteRecording` deletes the recording folder from the congregation's disk. It still deletes `files/{directory}` for recordings processed before the move, and that line goes once the cleanup command below has run.
- Manifest entries and `RecordingTools` build URLs with `CongregationStorage::publicUrl`.
- `zoom_recording_settings.public_base_url` is dropped, along with the field on the module's Settings page. `r2_prefix` stays, renamed to **Storage folder** in the UI as it is today, so a congregation can keep other files in the same bucket. Its default stays `recordings`.
- `ZoomRecordingSetting::forTeam` stops reading `filesystems.disks.r2-public.url`.

## Moving existing recordings

Today there is one congregation, and the platform's owner runs it, so the expected move is to **adopt** the current public bucket: enter `congregation-manager-recordings` as the congregation's bucket, with a new Object Read & Write key limited to that bucket and the existing public URL. No files need to move. Paths stay `{r2_prefix}/{id}/…`, so `recordings.json` and the website keep working. The commands still handle a real move to a different bucket, for a later congregation that starts on the platform bucket.

**Same-bucket check.** `CongregationStorage::isPlatformPublicBucket(Team $team)` is true when the team's endpoint and bucket match the `r2-public` disk's endpoint and bucket (`R2_ENDPOINT` and `R2_BUCKET`). Account ID, jurisdiction and bucket name are compared case-insensitively, ignoring a trailing slash on the endpoint. The two commands and the settings page use it.

`zoom-recordings:move-to-congregation-storage {team} {--dry-run}`:

1. Refuses unless the team's storage check has passed.
2. **Same bucket:** copies nothing. If `public_media_url` differs from the URLs in `recordings.json`, it rewrites the manifest with the new URL. Then it prints "This congregation already uses the platform's public bucket; nothing to copy" and stops.
3. **Different bucket:** for each recording that is not archived, copies its folder from `r2-public` to the congregation's disk. Objects are streamed through Laravel, because `CopyObject` cannot cross accounts or keys. It keeps `ContentType` and `CacheControl` and skips objects already there with the same size. Then it rewrites `recordings.json` in the congregation's bucket with the new public URL.
4. Prints what was copied. It deletes nothing.

`zoom-recordings:cleanup-platform-storage {team}`, run once the congregation's website plays from the new `recordings.json`:

- Deletes the private copies of the team's recordings from `files` in both cases. Nothing reads them after the worker change.
- **Same bucket:** refuses to touch `r2-public`, because those files are now the congregation's live recordings. It says so and deletes only the private copies.
- **Different bucket:** before deleting the team's prefix from `r2-public`, it checks that every object is in the congregation's bucket with the same size, and refuses if any are missing.

While a congregation is on the platform's bucket, the storage section on the settings page notes it ("This is the platform's public bucket"), so it is never mistaken for a leftover.

## What the platform keeps

After this, recordings need no platform storage or keys. The platform still has:

- **The private `files` bucket** (`congregation-manager-files`) for slides, templates and generated decks. It is the app's own storage, like the database: congregations never link to it, and ServiceSlides reads and writes it constantly. Laravel keeps `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_ENDPOINT` and `R2_FILES_BUCKET` for it. Narrow that key in Cloudflare to Object Read & Write on `congregation-manager-files` only.
- **The media worker**, which holds only `MEDIA_WORKER_SECRET` and `CALLBACK_URL`. It needs no R2 bucket, variables or secrets.

Once no congregation's recordings are only in the platform's public bucket:

- Remove the `r2-public` disk, `R2_BUCKET` and `R2_PUBLIC_URL` from `config/filesystems.php`, `.env.example` and the Laravel Cloud environment. `files` no longer falls back to `R2_BUCKET` (done already). `isPlatformPublicBucket` compares against the `r2-public` disk, and the move and cleanup commands only touch that disk while it is configured, so removing it leaves nothing for the guard to protect.
- In the adopted case, `congregation-manager-recordings` stays in the same Cloudflare account but is the congregation's bucket from then on. The platform key must not be able to reach it, so narrowing the key is required here, not just tidy.

## Tests

- `CongregationStorageTest`:
    - A minted credential's JWT has the expected claims and verifies with the parent secret.
    - The temporary secret is the SHA-256 of the JWT, and the session token decodes to `jwt/{jwt}`.
    - `disk()` throws `StorageNotReady` before a passed check.
- `TeamStorageTest`, modeled on `TeamEmailSendingTest`:
    - Save, clear and hide the secret. Only people who can update the congregation can save or check.
    - Changing fields clears the check.
    - The check stores each step's result, using `Http::fake` for the public URL and a fake S3 client for the key steps.
- `MediaWorkerTest`:
    - The job body has a `storage` credential scoped to the recording's folder with the job actions and the expected TTL.
    - A team without passed storage fails the step without calling the worker.
- `UpdateManifestTest`, `DeleteAndArchiveTest`: write and delete through a faked congregation disk (`Storage::fake` keyed per team), and build URLs from `public_media_url`.
- Move and cleanup commands:
    - With two faked disks: copy, skip what is already there, rewrite the manifest. Cleanup refuses while objects are missing.
    - Same bucket: the move copies nothing. Cleanup deletes the private copies but never calls delete on the public disk, including when the bucket name differs only in case or the endpoint has a trailing slash.

Before the worker change ships, run the container once against a real congregation bucket with a minted credential (the 2026-11-28 test script did this for plain and multipart uploads).

## Order of work

1. Columns, `CongregationStorage`, the settings section and the check. Nothing reads them yet.
2. Laravel writes (manifest, master playlist, deletes, queue fallback) and URLs through `CongregationStorage`.
3. The worker and container use the job credential and one bucket. Deploy the worker and Laravel together: an old worker ignores `storage` and keeps writing to the platform bucket, and a new worker refuses a job without it.
4. The move and cleanup commands. Adopt `congregation-manager-recordings` for the existing congregation, run the move (it should copy nothing), check the website, then run the cleanup to delete the private MP4 copies.
5. Remove the platform public bucket config, delete the worker's R2 secrets, and narrow the platform key to the files bucket.

## Uploading an MP4 from the browser

For when Zoom's webhook does not send a recording. **Upload recording** on the Recordings page takes an MP4 downloaded from Zoom.

- The browser sends the file straight to the congregation's bucket as a multipart upload, in parts of at least 16 MiB, three at a time. Laravel Cloud does not document a request size limit or timeout, and it rate-limits per IP, so the file never passes through the app.
- `RecordingUpload` starts the multipart upload with the congregation's key, presigns each `UploadPart` URL (valid two hours, signed again on a 403), completes it, and checks the object's size against what the browser said. The recording then joins the pipeline at `transcode`. The media worker's download step finds the MP4 already in the bucket and skips Zoom.
- While parts are uploading, the recording's status is `receiving` and `upload` holds the multipart id, key, size and part size. Cancelling, a failed upload, or deleting the recording aborts the multipart upload. An upload with no progress for 24 hours is aborted and marked failed.
- The browser has to `PUT` to the bucket's S3 endpoint and read each part's `ETag`, so the CORS rule allows `PUT` and the `Content-Type` header and exposes `ETag`. The storage check has an optional fifth step: a CORS preflight for `PUT` from the app's origin. Only uploads need it, so it never holds recordings back.
- A Zoom file name such as `GMT20261121-153000_Recording.mp4` fills in the recording time in the congregation's time zone.
