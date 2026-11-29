<?php

namespace App\Storage;

use App\Models\Team;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The congregation's own Cloudflare R2 bucket, where its public files (today,
 * recordings) live and its website reads them from.
 *
 * Laravel holds the congregation's key: an R2 API token with Object Read &
 * Write on that one bucket. The media worker never sees it. For each job,
 * Laravel signs a temporary credential locally that covers one folder, a short
 * list of S3 actions, and a few hours (Cloudflare's client-side signing).
 */
class CongregationStorage
{
    public const JURISDICTIONS = ['default', 'eu'];

    /**
     * What a media worker job may do: write, read back and check files, and
     * upload large ones in parts. Never delete or list.
     */
    public const JOB_ACTIONS = [
        'PutObject',
        'GetObject',
        'HeadObject',
        'CreateMultipartUpload',
        'UploadPart',
        'CompleteMultipartUpload',
        'AbortMultipartUpload',
        'ListParts',
    ];

    /** How long a passing check is trusted before the daily check runs it again. */
    public const CHECK_TTL_HOURS = 24;

    public const CHECK_FOLDER = '_cm-check';

    /** Test hook: an Aws\MockHandler (or any handler) for the S3 clients the check builds. */
    private static mixed $s3Handler = null;

    public const CORS_RULE = [[
        'AllowedOrigins' => ['*'],
        'AllowedMethods' => ['GET', 'HEAD', 'PUT'],
        'AllowedHeaders' => ['Range', 'Content-Type'],
        'ExposeHeaders' => ['Content-Length', 'Content-Range', 'ETag'],
        'MaxAgeSeconds' => 86400,
    ]];

    /** Every field filled in, including the secret. Enough for Laravel to read and write. */
    public static function configured(Team $team): bool
    {
        return filled($team->r2_account_id)
            && filled($team->r2_bucket)
            && filled($team->r2_access_key_id)
            && filled($team->r2_secret_access_key)
            && filled($team->public_media_url);
    }

    /** Why recordings cannot be processed yet, or null when they can. */
    public static function problem(Team $team): ?string
    {
        if (! self::configured($team)) {
            return 'Set up the congregation\'s recordings storage in the congregation settings.';
        }

        if ($team->storage_checked_at === null || ! is_array($team->storage_check)) {
            return 'Check the congregation\'s recordings storage in the congregation settings.';
        }

        if (! ($team->storage_check['passed'] ?? false)) {
            $reason = null;
            foreach ((array) ($team->storage_check['steps'] ?? []) as $step) {
                if (is_array($step) && ($step['passed'] ?? null) === false) {
                    $reason = is_string($step['reason'] ?? null) && $step['reason'] !== '' ? $step['reason'] : null;
                    break;
                }
            }

            return 'Recordings storage failed its last check'
                .($reason !== null ? ': '.$reason : '.')
                .' Fix it in the congregation settings and check again.';
        }

        return null;
    }

    public static function ready(Team $team): bool
    {
        return self::problem($team) === null;
    }

    public static function endpoint(Team $team): string
    {
        $jurisdiction = $team->r2_jurisdiction === 'eu' ? '.eu' : '';

        return 'https://'.strtolower((string) $team->r2_account_id).$jurisdiction.'.r2.cloudflarestorage.com';
    }

    /** The public address of a file in the bucket. */
    public static function publicUrl(Team $team, string $path): string
    {
        return rtrim((string) $team->public_media_url, '/').'/'.ltrim($path, '/');
    }

    public static function diskName(Team $team): string
    {
        return 'congregation-'.$team->id;
    }

    /**
     * A disk on the congregation's bucket with its own key, for Laravel's own
     * writes and deletes (playlists, the website list, removing a recording).
     *
     * @throws StorageNotReady when a field or the secret is missing.
     */
    public static function disk(Team $team): Filesystem
    {
        if (! self::configured($team)) {
            throw new StorageNotReady((string) self::problem($team));
        }

        $name = self::diskName($team);
        $config = self::diskConfig($team);

        // Queue workers live for hours: rebuild the disk when the key changes.
        if (config("filesystems.disks.{$name}") !== $config) {
            config(["filesystems.disks.{$name}" => $config]);
            Storage::forgetDisk($name);
        }

        return Storage::disk($name);
    }

    /**
     * Swap the congregation's disk for a local fake in tests, the way
     * Storage::fake() does for named disks.
     */
    public static function fake(Team $team): Filesystem
    {
        $name = self::diskName($team);
        config(["filesystems.disks.{$name}" => self::diskConfig($team)]);

        return Storage::fake($name);
    }

    /** Test hook for the S3 clients the check builds. Pass null to restore. */
    public static function fakeS3(mixed $handler): void
    {
        self::$s3Handler = $handler;
    }

    /**
     * @return array<string, mixed>
     */
    private static function diskConfig(Team $team): array
    {
        return [
            'driver' => 's3',
            'key' => (string) $team->r2_access_key_id,
            'secret' => (string) $team->r2_secret_access_key,
            'region' => 'auto',
            'bucket' => (string) $team->r2_bucket,
            'url' => rtrim((string) $team->public_media_url, '/'),
            'endpoint' => self::endpoint($team),
            'use_path_style_endpoint' => true,
            'throw' => true,
            'report' => false,
        ];
    }

    /**
     * A temporary credential for one folder, signed locally with the
     * congregation's secret. R2 enforces the bucket, folder, actions and
     * expiry, and refuses anything beyond what the parent key may do.
     *
     * @param  list<string>  $actions
     * @return array{endpoint: string, bucket: string, access_key_id: string, secret_access_key: string, session_token: string, expires_at: int}
     *
     * @throws StorageNotReady when a field or the secret is missing.
     */
    public static function jobCredential(Team $team, string $prefix, int $ttlSeconds, array $actions = self::JOB_ACTIONS): array
    {
        if (! self::configured($team)) {
            throw new StorageNotReady((string) self::problem($team));
        }

        $endpoint = self::endpoint($team);
        $now = time();
        $claims = [
            'bucket' => (string) $team->r2_bucket,
            'actions' => $actions,
            'paths' => ['prefixPaths' => [ltrim($prefix, '/')], 'objectPaths' => []],
            'sub' => strtolower((string) $team->r2_account_id),
            'iss' => (string) $team->r2_access_key_id,
            'aud' => (string) parse_url($endpoint, PHP_URL_HOST),
            'iat' => $now,
            'exp' => $now + $ttlSeconds,
        ];

        $unsigned = self::base64Url((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']))
            .'.'.self::base64Url((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
        $jwt = $unsigned.'.'.self::base64Url(hash_hmac('sha256', $unsigned, (string) $team->r2_secret_access_key, true));

        return [
            'endpoint' => $endpoint,
            'bucket' => (string) $team->r2_bucket,
            'access_key_id' => (string) $team->r2_access_key_id,
            'secret_access_key' => hash('sha256', $jwt),
            'session_token' => base64_encode('jwt/'.$jwt),
            'expires_at' => $now + $ttlSeconds,
        ];
    }

    /**
     * True when the congregation's bucket is the platform's old public
     * recordings bucket (the r2-public disk). Moving and cleaning up must
     * never copy onto, or delete from, the bucket the congregation now uses.
     */
    public static function isPlatformPublicBucket(Team $team): bool
    {
        $platform = config('filesystems.disks.r2-public');

        if (! is_array($platform) || blank($platform['bucket'] ?? null) || blank($platform['endpoint'] ?? null)) {
            return false;
        }

        $host = fn (string $url) => strtolower(rtrim((string) (parse_url(trim($url), PHP_URL_HOST) ?: trim($url)), '/.'));

        return $host((string) $platform['endpoint']) === $host(self::endpoint($team))
            && strtolower(trim((string) $platform['bucket'])) === strtolower(trim((string) $team->r2_bucket));
    }

    /**
     * Run the check now if the last one is older than a day (or always, with
     * $force), and store the result.
     */
    public static function check(Team $team, bool $force = false): void
    {
        if (! self::configured($team)) {
            return;
        }

        if (! $force && $team->storage_checked_at?->gt(now()->subHours(self::CHECK_TTL_HOURS))) {
            return;
        }

        $team->forceFill([
            'storage_check' => self::runCheck($team),
            'storage_checked_at' => now(),
        ])->save();
    }

    /**
     * Proves the setup works the way the media worker and the website will use
     * it: the key writes, a scoped credential is limited to its folder, the
     * public address serves the file, and CORS lets a browser read it. Stops at
     * the first failure. Test files are deleted at the end.
     *
     * The last step, uploads from this app, is optional: recordings from Zoom
     * work without it, and only uploading an MP4 from the browser needs it.
     *
     * @return array{passed: bool, steps: list<array{key: string, label: string, passed: bool|null, reason: string|null, optional: bool}>}
     */
    public static function runCheck(Team $team): array
    {
        $steps = [
            'key' => 'Key can write to the bucket',
            'scoped' => 'Job credentials are limited to one folder',
            'public' => 'Public address serves files',
            'cors' => 'Browsers may play files from other sites (CORS)',
            'uploads' => 'Recordings can be uploaded from this app',
        ];
        /** @var array<string, array{key: string, label: string, passed: bool|null, reason: string|null, optional: bool}> $results */
        $results = [];
        foreach ($steps as $key => $label) {
            $results[$key] = ['key' => $key, 'label' => $label, 'passed' => null, 'reason' => null, 'optional' => $key === 'uploads'];
        }

        $folder = self::CHECK_FOLDER.'/'.Str::lower(Str::random(12));
        $file = $folder.'/check.txt';
        $body = 'Congregation storage check '.now()->toIso8601String();
        $bucket = (string) $team->r2_bucket;
        $written = [];

        $record = function (string $key, bool $passed, ?string $reason = null) use (&$results): bool {
            $results[$key]['passed'] = $passed;
            $results[$key]['reason'] = $reason;

            return $passed;
        };

        try {
            $parent = self::client($team, [
                'key' => (string) $team->r2_access_key_id,
                'secret' => (string) $team->r2_secret_access_key,
            ]);

            // 1. The congregation's key writes and reads back.
            try {
                $parent->putObject(['Bucket' => $bucket, 'Key' => $file, 'Body' => $body, 'ContentType' => 'text/plain', 'CacheControl' => 'no-store']);
                $written[] = $file;
                $parent->headObject(['Bucket' => $bucket, 'Key' => $file]);
                $record('key', true);
            } catch (Throwable $exception) {
                $record('key', false, self::keyProblem($exception));

                return self::result($results);
            }

            // 2. A scoped credential writes inside its folder and nowhere else.
            $credential = self::jobCredential($team, $folder.'/', 300);
            $scoped = self::client($team, [
                'key' => $credential['access_key_id'],
                'secret' => $credential['secret_access_key'],
                'token' => $credential['session_token'],
            ]);
            $inside = $folder.'/scoped.txt';
            $outside = self::CHECK_FOLDER.'-outside/'.Str::lower(Str::random(12)).'.txt';

            try {
                $scoped->putObject(['Bucket' => $bucket, 'Key' => $inside, 'Body' => 'ok']);
                $written[] = $inside;
            } catch (Throwable $exception) {
                $record('scoped', false, 'R2 refused a credential signed with this key ('.self::awsDetail($exception).'). Make sure the key is an R2 API token with Object Read & Write, not an account API token.');

                return self::result($results);
            }

            try {
                $scoped->putObject(['Bucket' => $bucket, 'Key' => $outside, 'Body' => 'should be refused']);
                $written[] = $outside;
                $record('scoped', false, 'A credential for one folder could write outside it. Recordings will not be sent to this bucket until that is fixed.');

                return self::result($results);
            } catch (AwsException $exception) {
                if ($exception->getStatusCode() !== 403) {
                    $record('scoped', false, 'Unexpected answer when writing outside the folder ('.self::awsDetail($exception).').');

                    return self::result($results);
                }
            }
            $record('scoped', true);

            // 3. The public address serves the file.
            $url = self::publicUrl($team, $file);
            try {
                $response = Http::withHeaders(['Origin' => 'https://example.org'])->connectTimeout(10)->timeout(20)->get($url);
            } catch (Throwable $exception) {
                $record('public', false, 'Could not reach '.$url.' ('.$exception->getMessage().'). Check the public address.');

                return self::result($results);
            }

            if ($response->status() !== 200 || trim($response->body()) !== $body) {
                $record('public', false, 'The public address returned '.$response->status().' for a file the key just wrote. Check that public access is on for the bucket and the address points at it.');

                return self::result($results);
            }
            $record('public', true);

            // 4. CORS, on a plain request and on a range request.
            $allowOrigin = (string) $response->header('Access-Control-Allow-Origin');
            if (! in_array($allowOrigin, ['*', 'https://example.org'], true)) {
                $record('cors', false, 'The bucket does not send CORS headers, so browsers other than Safari cannot play recordings on your website. Add the CORS rule shown here to the bucket.');

                return self::result($results);
            }

            $range = Http::withHeaders(['Origin' => 'https://example.org', 'Range' => 'bytes=0-3'])->connectTimeout(10)->timeout(20)->get($url);
            if ($range->status() !== 206 || $range->header('Access-Control-Allow-Origin') === '') {
                $record('cors', false, 'Range requests do not work across sites (status '.$range->status().'). Make sure the CORS rule allows the Range header.');

                return self::result($results);
            }
            $record('cors', true);

            // 5. Optional: a browser on this app may PUT parts straight to the bucket.
            $origin = self::appOrigin();
            $upload = (string) $parent->createPresignedRequest(
                $parent->getCommand('PutObject', ['Bucket' => $bucket, 'Key' => $folder.'/upload.txt']),
                '+5 minutes',
            )->getUri();
            try {
                $preflight = Http::withHeaders([
                    'Origin' => $origin,
                    'Access-Control-Request-Method' => 'PUT',
                    'Access-Control-Request-Headers' => 'content-type',
                ])->connectTimeout(10)->timeout(20)->send('OPTIONS', $upload);
                $allowed = in_array($preflight->header('Access-Control-Allow-Origin'), ['*', $origin], true)
                    && str_contains(strtoupper($preflight->header('Access-Control-Allow-Methods')), 'PUT');
                $record('uploads', $preflight->successful() && $allowed, $preflight->successful() && $allowed
                    ? null
                    : 'The CORS rule does not allow PUT, so MP4s cannot be uploaded from this app. Recordings from Zoom still work. To allow uploads, use the CORS rule shown here, which includes PUT.');
            } catch (Throwable $exception) {
                $record('uploads', false, 'Could not check uploads ('.$exception->getMessage().'). Recordings from Zoom still work.');
            }

            return self::result($results);
        } finally {
            if ($written !== []) {
                try {
                    self::client($team, ['key' => (string) $team->r2_access_key_id, 'secret' => (string) $team->r2_secret_access_key])
                        ->deleteObjects(['Bucket' => $bucket, 'Delete' => ['Objects' => array_map(fn (string $key) => ['Key' => $key], $written)]]);
                } catch (Throwable $exception) {
                    report($exception);
                }
            }
        }
    }

    /**
     * Passed when every required step passed. Optional steps are reported
     * but never hold recordings back.
     *
     * @param  array<string, array{key: string, label: string, passed: bool|null, reason: string|null, optional: bool}>  $results
     * @return array{passed: bool, steps: list<array{key: string, label: string, passed: bool|null, reason: string|null, optional: bool}>}
     */
    private static function result(array $results): array
    {
        $steps = array_values($results);

        return [
            'passed' => array_filter($steps, fn (array $step) => ! $step['optional'] && $step['passed'] !== true) === [],
            'steps' => $steps,
        ];
    }

    /** Why an MP4 cannot be uploaded from the browser yet, or null when it can. */
    public static function uploadProblem(Team $team): ?string
    {
        if (($problem = self::problem($team)) !== null) {
            return $problem;
        }

        foreach ((array) ($team->storage_check['steps'] ?? []) as $step) {
            if (is_array($step) && ($step['key'] ?? null) === 'uploads') {
                return ($step['passed'] ?? null) === true
                    ? null
                    : 'Uploads need PUT in the bucket\'s CORS rule. Update the rule in the congregation settings, then check again.';
            }
        }

        return 'Check the recordings storage again in the congregation settings to turn on uploads.';
    }

    /**
     * An S3 client on the congregation's bucket with its own key, for the
     * multipart uploads Laravel starts, signs and completes for the browser.
     *
     * @throws StorageNotReady when a field or the secret is missing.
     */
    public static function s3(Team $team): S3Client
    {
        if (! self::configured($team)) {
            throw new StorageNotReady((string) self::problem($team));
        }

        return self::client($team, [
            'key' => (string) $team->r2_access_key_id,
            'secret' => (string) $team->r2_secret_access_key,
        ], timeout: 120);
    }

    private static function appOrigin(): string
    {
        $url = (string) config('app.url');
        $parts = parse_url($url);

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? $url).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * @param  array{key: string, secret: string, token?: string}  $credentials
     */
    private static function client(Team $team, array $credentials, int $timeout = 30): S3Client
    {
        return new S3Client(array_filter([
            'version' => 'latest',
            'region' => 'auto',
            'endpoint' => self::endpoint($team),
            'use_path_style_endpoint' => true,
            'credentials' => $credentials,
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 10, 'timeout' => $timeout],
            'retries' => 1,
            'handler' => self::$s3Handler,
        ], fn ($value) => $value !== null));
    }

    private static function keyProblem(Throwable $exception): string
    {
        if (! $exception instanceof AwsException || $exception->getStatusCode() === null) {
            return 'Could not reach R2 ('.$exception->getMessage().'). Check the account ID and jurisdiction.';
        }

        return match ($exception->getAwsErrorCode()) {
            'InvalidAccessKeyId' => 'R2 does not know this access key ID. Check it was copied in full and the token is active.',
            'SignatureDoesNotMatch' => 'The secret access key does not match the access key ID. Copy both again from the same token.',
            'NoSuchBucket' => 'There is no bucket with this name in this account. Check the bucket name, account ID and jurisdiction.',
            'AccessDenied' => 'The key may not write to this bucket. It needs Object Read & Write, applied to this bucket.',
            default => 'R2 refused the key ('.self::awsDetail($exception).').',
        };
    }

    private static function awsDetail(Throwable $exception): string
    {
        if ($exception instanceof AwsException) {
            return trim($exception->getStatusCode().' '.($exception->getAwsErrorCode() ?? ''));
        }

        return $exception->getMessage();
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
