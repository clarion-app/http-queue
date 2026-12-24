<?php

namespace ClarionApp\HttpQueue\Tests\Unit\Upgrade;

use ClarionApp\HttpQueue\HandleHttpResponse;
use ClarionApp\HttpQueue\HttpRequest;
use ClarionApp\HttpQueue\Jobs\SendHttpRequest;
use ClarionApp\HttpQueue\Jobs\SendHttpStreamRequest;
use ClarionApp\HttpQueue\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** Records what a job run by the worker hands its callback. */
class WorkerRecordingCallback extends HandleHttpResponse
{
    /** @var list<array{status: int, body: string, data: mixed, seconds: mixed}> */
    public static array $seen = [];

    public function handle(Response $response, $data, $seconds)
    {
        self::$seen[] = ['status' => $response->status(), 'body' => $response->body(), 'data' => $data, 'seconds' => $seconds];
    }
}

/**
 * The two jobs as the real dispatcher writes them to a database queue, and a
 * SendHttpRequest taken off that queue by a real worker.
 *
 * Only the fields this package owns are asserted: the queue name, the
 * envelope's displayName, maxTries, timeout and backoff, and the command's
 * request, callback class and caller data. The envelope keys and Queueable
 * properties the framework adds or renames between lines are not.
 *
 * The jobs table is declared here on the in-memory SQLite connection; no
 * migration is run.
 */
class QueuedPayloadTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database',
            'connection' => 'testing',
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ]);
        $app['config']->set('queue.failed.driver', 'null');
        $app['config']->set('cache.default', 'array');
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        WorkerRecordingCallback::$seen = [];
    }

    /**
     * @return array<string, array{0: class-string, 1: string|null, 2: string|null, 3: mixed}>
     *   job class, the callback class, the queue given (null: the default), the caller data
     */
    public static function jobs(): array
    {
        return [
            'request, default queue, array data' => [SendHttpRequest::class, WorkerRecordingCallback::class, null, ['conversation' => 'c-1', 'n' => 2]],
            'request, named queue, string data' => [SendHttpRequest::class, null, 'reports', 'ref-1'],
            'request, default queue, no data' => [SendHttpRequest::class, null, null, null],
            'stream, default queue, array data' => [SendHttpStreamRequest::class, 'App\\Callbacks\\StreamToConversation', null, ['conversation' => 'c-2']],
            'stream, named queue, string data' => [SendHttpStreamRequest::class, null, 'llm-stream', 'ref-2'],
            'stream, default queue, no data' => [SendHttpStreamRequest::class, null, null, null],
        ];
    }

    #[Test]
    #[DataProvider('jobs')]
    public function the_queued_row_carries_the_queue_the_request_the_callback_and_the_data(string $class, ?string $callback, ?string $queue, mixed $data): void
    {
        $request = new HttpRequest();
        $request->setUrl('https://api.example.test/v1/x');
        $request->method = 'POST';
        $request->headers = ['Authorization' => 'Bearer t', 'X-A' => '1'];
        $request->body = ['a' => 1, 'b' => ['c' => 'd']];
        $request->http_timeout = 7;
        $request->retries = 2;

        dispatch($queue === null ? new $class($request, $callback, $data) : new $class($request, $callback, $data, $queue));

        $rows = DB::table('jobs')->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame($queue ?? 'http', $row->queue);

        $payload = json_decode($row->payload, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($class, $payload['displayName']);
        $this->assertSame($class, $payload['data']['commandName']);
        $this->assertArrayHasKey('maxTries', $payload);
        $this->assertNull($payload['maxTries']);
        $this->assertArrayHasKey('timeout', $payload);
        $this->assertNull($payload['timeout']);
        $this->assertArrayHasKey('backoff', $payload);
        $this->assertNull($payload['backoff']);

        $command = unserialize($payload['data']['command']);
        $this->assertInstanceOf($class, $command);
        $this->assertSame($queue ?? 'http', $command->queue);

        $sent = $this->property($command, 'request');
        $this->assertInstanceOf(HttpRequest::class, $sent);
        $this->assertSame([
            'url' => 'https://api.example.test/v1/x',
            'method' => 'POST',
            'headers' => ['Authorization' => 'Bearer t', 'X-A' => '1'],
            'body' => ['a' => 1, 'b' => ['c' => 'd']],
            'http_timeout' => 7,
            'retries' => 2,
        ], get_object_vars($sent));

        $callbackProperty = $class === SendHttpRequest::class ? 'callback' : 'callback_name';
        $this->assertSame($callback, $this->property($command, $callbackProperty));
        $this->assertSame($data, $this->property($command, 'data'));
    }

    #[Test]
    public function a_worker_takes_the_request_off_the_http_queue_sends_it_and_calls_the_callback(): void
    {
        Http::fake(['*' => Http::response('{"worked":true}', 201)]);

        $request = new HttpRequest();
        $request->setUrl('https://api.example.test/v1/worker');
        $request->method = 'POST';
        $request->headers = ['Authorization' => 'Bearer w', 'X-Worker' => 'yes'];
        $request->body = ['job' => 'one'];
        $request->http_timeout = 9;

        dispatch(new SendHttpRequest($request, WorkerRecordingCallback::class, ['caller' => 'worker']));
        $this->assertSame(1, DB::table('jobs')->where('queue', 'http')->count(), 'the job waits on http');
        Http::assertNothingSent();

        $exit = Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => 'http',
            '--once' => true,
            '--stop-when-empty' => true,
        ]);

        $this->assertSame(0, $exit);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $sent) {
            $this->assertSame('POST', $sent->method());
            $this->assertSame('https://api.example.test/v1/worker', $sent->url());
            $this->assertSame(['Bearer w'], $sent->header('Authorization'));
            $this->assertSame(['yes'], $sent->header('X-Worker'));
            $this->assertSame('{"job":"one"}', $sent->body());

            return true;
        });

        $this->assertCount(1, WorkerRecordingCallback::$seen, 'the worker reached the callback once');
        $seen = WorkerRecordingCallback::$seen[0];
        $this->assertSame(201, $seen['status']);
        $this->assertSame('{"worked":true}', $seen['body']);
        $this->assertSame(['caller' => 'worker'], $seen['data']);
        $this->assertIsInt($seen['seconds']);
        $this->assertGreaterThanOrEqual(0, $seen['seconds']);

        $this->assertSame(0, DB::table('jobs')->count(), 'the job is gone from the queue');
    }

    private function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }
}
