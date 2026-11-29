<?php

namespace Tests\Feature\Storage;

use App\Models\Team;
use App\Storage\CongregationStorage;
use App\Storage\StorageNotReady;
use Aws\Command;
use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CongregationStorageTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $commands = [];

    private string $written = '';

    protected function tearDown(): void
    {
        CongregationStorage::fakeS3(null);
        parent::tearDown();
    }

    public function test_a_job_credential_is_a_jwt_signed_with_the_parent_secret_for_one_folder(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create();

        $credential = CongregationStorage::jobCredential($team, 'recordings/12/', 3600);

        $this->assertSame('https://'.str_repeat('a1', 16).'.r2.cloudflarestorage.com', $credential['endpoint']);
        $this->assertSame('shul-media', $credential['bucket']);
        $this->assertSame('parentkey123', $credential['access_key_id']);

        $decoded = base64_decode($credential['session_token'], true);
        $this->assertStringStartsWith('jwt/', $decoded);
        $jwt = substr($decoded, 4);
        $this->assertSame(hash('sha256', $jwt), $credential['secret_access_key']);

        [$header, $payload, $signature] = explode('.', $jwt);
        $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], $this->decode($header));
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$payload, 'parent-secret', true)), '+/', '-_'), '=');
        $this->assertSame($expected, $signature);

        $claims = $this->decode($payload);
        $this->assertSame('shul-media', $claims['bucket']);
        $this->assertSame(CongregationStorage::JOB_ACTIONS, $claims['actions']);
        $this->assertNotContains('DeleteObject', $claims['actions']);
        $this->assertSame(['prefixPaths' => ['recordings/12/'], 'objectPaths' => []], $claims['paths']);
        $this->assertSame(str_repeat('a1', 16), $claims['sub']);
        $this->assertSame('parentkey123', $claims['iss']);
        $this->assertSame(str_repeat('a1', 16).'.r2.cloudflarestorage.com', $claims['aud']);
        $this->assertSame(3600, $claims['exp'] - $claims['iat']);
        $this->assertSame($claims['exp'], $credential['expires_at']);
    }

    public function test_an_eu_bucket_uses_the_eu_endpoint(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create(['r2_jurisdiction' => 'eu']);

        $this->assertSame('https://'.str_repeat('a1', 16).'.eu.r2.cloudflarestorage.com', CongregationStorage::endpoint($team));
    }

    public function test_nothing_is_reachable_before_every_field_is_filled_in(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create(['r2_secret_access_key' => null]);

        $this->assertFalse(CongregationStorage::configured($team));
        $this->assertStringContainsString('Set up', (string) CongregationStorage::problem($team));

        $this->expectException(StorageNotReady::class);
        CongregationStorage::disk($team);
    }

    public function test_storage_is_not_ready_until_a_check_passes(): void
    {
        $team = Team::factory()->withRecordingsStorage()->create(['storage_check' => null, 'storage_checked_at' => null]);
        $this->assertStringContainsString('Check the', (string) CongregationStorage::problem($team));

        $team->forceFill(['storage_checked_at' => now(), 'storage_check' => ['passed' => false, 'steps' => [
            ['key' => 'cors', 'label' => 'CORS', 'passed' => false, 'reason' => 'No CORS headers.'],
        ]]])->save();
        $this->assertSame('Recordings storage failed its last check: No CORS headers. Fix it in the congregation settings and check again.', CongregationStorage::problem($team));

        $this->assertNull(CongregationStorage::problem(Team::factory()->withRecordingsStorage()->create()));
    }

    public function test_it_recognises_the_platforms_old_public_bucket(): void
    {
        $account = str_repeat('a1', 16);
        config(['filesystems.disks.r2-public' => ['driver' => 's3', 'bucket' => 'shul-media', 'endpoint' => "https://{$account}.r2.cloudflarestorage.com/"]]);

        $this->assertTrue(CongregationStorage::isPlatformPublicBucket(Team::factory()->withRecordingsStorage('shul-media')->create()));
        $this->assertTrue(CongregationStorage::isPlatformPublicBucket(Team::factory()->withRecordingsStorage()->create(['r2_bucket' => 'Shul-Media', 'r2_account_id' => strtoupper($account)])));
        $this->assertFalse(CongregationStorage::isPlatformPublicBucket(Team::factory()->withRecordingsStorage('other-bucket')->create()));
        $this->assertFalse(CongregationStorage::isPlatformPublicBucket(Team::factory()->withRecordingsStorage()->create(['r2_account_id' => str_repeat('b2', 16)])));
        $this->assertFalse(CongregationStorage::isPlatformPublicBucket(Team::factory()->withRecordingsStorage()->create(['r2_jurisdiction' => 'eu'])));

        config(['filesystems.disks.r2-public.bucket' => null]);
        $this->assertFalse(CongregationStorage::isPlatformPublicBucket(Team::factory()->withRecordingsStorage('shul-media')->create()));
    }

    public function test_a_passing_check_writes_tests_scoping_reads_publicly_and_cleans_up(): void
    {
        $team = $this->unchecked();
        $this->s3([
            $this->ok(),                     // parent PUT
            $this->ok(),                     // parent HEAD
            $this->ok(),                     // scoped PUT inside
            $this->denied('PutObject'),      // scoped PUT outside
            $this->ok(),                     // cleanup
        ]);
        $this->publicFiles(cors: true);

        CongregationStorage::check($team, force: true);

        $team->refresh();
        $this->assertTrue($team->storage_check['passed']);
        $this->assertSame(['key', 'scoped', 'public', 'cors', 'uploads'], array_column($team->storage_check['steps'], 'key'));
        $this->assertTrue($team->storage_check['steps'][4]['passed']);
        Http::assertSent(fn ($request) => $request->method() === 'OPTIONS'
            && str_contains($request->url(), 'X-Amz-Signature')
            && $request->hasHeader('Access-Control-Request-Method', 'PUT'));
        $this->assertNotNull($team->storage_checked_at);
        $this->assertSame(['PutObject', 'HeadObject', 'PutObject', 'PutObject', 'DeleteObjects'], $this->commands);
        $this->assertTrue(CongregationStorage::ready($team));
        Http::assertSent(fn ($request) => $request->hasHeader('Range', 'bytes=0-3') && $request->hasHeader('Origin'));
    }

    public function test_a_wrong_key_stops_the_check_with_a_reason(): void
    {
        $team = $this->unchecked();
        $this->s3([$this->denied('PutObject', 'InvalidAccessKeyId')]);
        Http::fake();

        $result = CongregationStorage::runCheck($team);

        $this->assertFalse($result['passed']);
        $this->assertFalse($result['steps'][0]['passed']);
        $this->assertStringContainsString('does not know this access key ID', $result['steps'][0]['reason']);
        $this->assertNull($result['steps'][1]['passed']);
        Http::assertNothingSent();
    }

    public function test_a_credential_that_can_write_outside_its_folder_fails(): void
    {
        $team = $this->unchecked();
        $this->s3([$this->ok(), $this->ok(), $this->ok(), $this->ok(), $this->ok()]);
        Http::fake();

        $result = CongregationStorage::runCheck($team);

        $this->assertFalse($result['passed']);
        $this->assertFalse($result['steps'][1]['passed']);
        $this->assertSame('DeleteObjects', end($this->commands));
    }

    public function test_missing_cors_headers_fail_the_check(): void
    {
        $team = $this->unchecked();
        $this->s3([$this->ok(), $this->ok(), $this->ok(), $this->denied('PutObject'), $this->ok()]);
        $this->publicFiles(cors: false);

        $result = CongregationStorage::runCheck($team);

        $this->assertTrue($result['steps'][2]['passed']);
        $this->assertFalse($result['steps'][3]['passed']);
        $this->assertStringContainsString('CORS rule', $result['steps'][3]['reason']);
    }

    public function test_a_cors_rule_without_put_only_fails_the_optional_upload_step(): void
    {
        $team = $this->unchecked();
        $this->s3([$this->ok(), $this->ok(), $this->ok(), $this->denied('PutObject'), $this->ok()]);
        $this->publicFiles(cors: true, uploads: false);

        CongregationStorage::check($team, force: true);

        $team->refresh();
        $this->assertTrue($team->storage_check['passed']);
        $this->assertFalse($team->storage_check['steps'][4]['passed']);
        $this->assertTrue(CongregationStorage::ready($team));
        $this->assertStringContainsString('PUT', (string) CongregationStorage::uploadProblem($team));
    }

    public function test_a_public_address_that_does_not_serve_the_file_fails(): void
    {
        $team = $this->unchecked();
        $this->s3([$this->ok(), $this->ok(), $this->ok(), $this->denied('PutObject'), $this->ok()]);
        Http::fake(['media.shul.example/*' => Http::response('Not found', 404)]);

        $result = CongregationStorage::runCheck($team);

        $this->assertFalse($result['steps'][2]['passed']);
        $this->assertStringContainsString('returned 404', $result['steps'][2]['reason']);
    }

    private function unchecked(): Team
    {
        return Team::factory()->withRecordingsStorage()->create(['storage_check' => null, 'storage_checked_at' => null]);
    }

    /**
     * @param  list<callable>  $responses
     */
    private function s3(array $responses): void
    {
        $handler = new MockHandler;
        foreach ($responses as $response) {
            $handler->append(function (CommandInterface $command) use ($response) {
                $this->commands[] = $command->getName();
                if ($command->getName() === 'PutObject' && str_ends_with((string) $command['Key'], '/check.txt')) {
                    $this->written = (string) $command['Body'];
                }

                return $response($command);
            });
        }
        CongregationStorage::fakeS3($handler);
    }

    private function ok(): callable
    {
        return fn () => new Result([]);
    }

    private function denied(string $name, string $code = 'AccessDenied'): callable
    {
        return fn () => new S3Exception('Denied', new Command($name), ['code' => $code, 'response' => new Response(403)]);
    }

    private function publicFiles(bool $cors, bool $uploads = true): void
    {
        Http::fake(['*.r2.cloudflarestorage.com/*' => Http::response('', 200, [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => $uploads ? 'GET, HEAD, PUT' : 'GET, HEAD',
        ]), 'media.shul.example/*' => function ($request) use ($cors) {
            $headers = $cors ? ['Access-Control-Allow-Origin' => '*'] : [];

            return $request->hasHeader('Range')
                ? Http::response(substr($this->written, 0, 4), 206, $headers + ['Content-Range' => 'bytes 0-3/'.strlen($this->written)])
                : Http::response($this->written, 200, $headers);
        }]);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $segment): array
    {
        return json_decode((string) base64_decode(strtr($segment, '-_', '+/')), true);
    }
}
