<?php

namespace ClarionApp\HttpQueue\Tests\Unit\Upgrade;

use ClarionApp\HttpQueue\HandleHttpStreamResponse;
use ClarionApp\HttpQueue\HttpRequest;
use ClarionApp\HttpQueue\Jobs\SendHttpStreamRequest;
use ClarionApp\HttpQueue\Tests\Support\StandInServer;
use ClarionApp\HttpQueue\Tests\TestCase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;

/** Records every call the job makes on its callback. */
class RecordingStreamCallback extends HandleHttpStreamResponse
{
    /** @var list<array{0: string, 1: mixed, 2: mixed}> */
    public static array $chunks = [];

    /** @var list<array{0: mixed, 1: mixed}> */
    public static array $finished = [];

    public static function reset(): void
    {
        self::$chunks = [];
        self::$finished = [];
    }

    public function handle($content, $reference, $seconds)
    {
        self::$chunks[] = [$content, $reference, $seconds];
    }

    public function finish($reference, $seconds)
    {
        self::$finished[] = [$reference, $seconds];
    }
}

/** A callback that fails on the first chunk it is given. */
class ThrowingStreamCallback extends RecordingStreamCallback
{
    public function handle($content, $reference, $seconds)
    {
        parent::handle($content, $reference, $seconds);
        throw new \RuntimeException('stand-in callback failure');
    }
}

/**
 * The real SendHttpStreamRequest::handle() against local stand-in servers:
 * the chunks and finish() a callback receives, the request that reaches the
 * server, what a 500 answer, a failing callback and a connection reset in
 * the middle of the body lead to, and when the job queues itself again.
 *
 * These cover for real what four tests of SendHttpStreamRequestTest cover
 * with their own copies of handle(): the read failure being logged
 * (test_runtime_exception_in_stream_read_is_caught_and_logged), the job
 * queued again while retries remain and not at 0
 * (test_retry_dispatches_when_retries_remain,
 * test_no_retry_when_retries_exhausted), and a RuntimeException around the
 * call being caught and logged (test_outer_runtime_exception_is_caught_and_logged).
 *
 * Every job run has a hard time limit (JOB_SECONDS, an alarm that throws),
 * so a read loop that never ends fails its test instead of the suite. The
 * stand-ins have their own (StandInServer).
 */
class StreamedRequestTest extends TestCase
{
    private const JOB_SECONDS = 8;

    private ?StandInServer $server = null;

    /** @var list<MessageLogged> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        RecordingStreamCallback::reset();
        $this->logged = [];
        $this->app['log']->listen(function (MessageLogged $message) {
            $this->logged[] = $message;
        });
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->server = null;

        parent::tearDown();
    }

    #[Test]
    public function the_body_reaches_the_callback_in_order_and_finish_is_called_once(): void
    {
        Queue::fake();
        $this->server = StandInServer::router();

        $data = ['conversation' => 'c-1', 'step' => 2];
        $this->runJob(new SendHttpStreamRequest($this->request($this->server->url('/ok')), RecordingStreamCallback::class, $data));

        $contents = array_column(RecordingStreamCallback::$chunks, 0);
        $this->assertSame(StandInServer::okBody(), implode('', $contents), 'the chunks, in order, are the body');
        $this->assertGreaterThan(1, count(array_filter($contents, fn ($c) => $c !== '')), 'the body arrives in more than one chunk');
        foreach (RecordingStreamCallback::$chunks as [$content, $reference, $seconds]) {
            $this->assertLessThanOrEqual(512, strlen($content), 'each chunk is one read of at most 512 bytes');
            $this->assertSame($data, $reference, 'each chunk comes with the caller data');
            $this->assertIsInt($seconds);
            $this->assertGreaterThanOrEqual(0, $seconds);
        }

        $this->assertCount(1, RecordingStreamCallback::$finished, 'finish() is called exactly once');
        [$reference, $seconds] = RecordingStreamCallback::$finished[0];
        $this->assertSame($data, $reference);
        $this->assertIsInt($seconds);
        $this->assertGreaterThanOrEqual(0, $seconds);

        Queue::assertNothingPushed();
    }

    #[Test]
    public function the_request_reaches_the_server_with_its_method_headers_and_json_encoded_body(): void
    {
        Queue::fake();
        $this->server = StandInServer::router();

        $request = $this->request($this->server->url('/echo'));
        $request->method = 'POST';
        $request->headers = ['Authorization' => 'Bearer stand-in', 'X-Clarion-Test' => 'yes'];
        $request->body = ['model' => 'm', 'messages' => [['role' => 'user', 'content' => 'hi']]];
        $this->runJob(new SendHttpStreamRequest($request, RecordingStreamCallback::class, 'ref'));

        $echo = json_decode(implode('', array_column(RecordingStreamCallback::$chunks, 0)), true);
        $this->assertIsArray($echo, 'the stand-in echoed the request');
        $this->assertSame('POST', $echo['method']);
        $this->assertSame('Bearer stand-in', $echo['headers']['Authorization'] ?? null);
        $this->assertSame('yes', $echo['headers']['X-Clarion-Test'] ?? null);
        $this->assertSame('{"model":"m","messages":[{"role":"user","content":"hi"}]}', $echo['body']);
        $this->assertCount(1, RecordingStreamCallback::$finished);
    }

    #[Test]
    public function a_500_answer_logs_its_status_and_body_queues_nothing_and_still_finishes(): void
    {
        Queue::fake();
        $this->server = StandInServer::router();

        $this->runJob(new SendHttpStreamRequest($this->request($this->server->url('/error')), RecordingStreamCallback::class, 'ref-500'));

        $bodyLogged = array_filter($this->logged, fn (MessageLogged $m) => $m->level === 'error'
            && ($m->context['status'] ?? null) === 500
            && ($m->context['body'] ?? null) === StandInServer::errorBody());
        $this->assertNotEmpty($bodyLogged, 'an error is logged with the status and the whole body');

        $this->assertSame([], RecordingStreamCallback::$chunks, 'no chunk reaches the callback');
        $this->assertSame([['ref-500', RecordingStreamCallback::$finished[0][1] ?? null]], RecordingStreamCallback::$finished, 'finish() is still called once');
        Queue::assertNothingPushed();
    }

    #[Test]
    public function a_callback_that_throws_queues_the_job_once_more_on_http_with_one_retry_less(): void
    {
        Queue::fake();
        $this->server = StandInServer::router();

        $request = $this->request($this->server->url('/ok'));
        $request->method = 'POST';
        $request->headers = ['Authorization' => 'Bearer stand-in'];
        $request->body = ['a' => 1];
        $request->retries = 3;
        $data = ['conversation' => 'c-9'];
        $this->runJob(new SendHttpStreamRequest($request, ThrowingStreamCallback::class, $data, 'custom-stream'));

        $this->assertCount(1, RecordingStreamCallback::$chunks, 'the callback failed on its first chunk');
        $this->assertSame([], RecordingStreamCallback::$finished, 'finish() is not called');
        $this->assertTrue($this->wasLogged('error', 'stand-in callback failure'), 'the failure is logged');

        $pushed = Queue::pushed(SendHttpStreamRequest::class);
        $this->assertCount(1, $pushed, 'exactly one job is queued again');
        $job = $pushed->first();
        $this->assertSame('http', $job->queue, 'it goes to http, not to the queue the first job used');
        $again = $this->property($job, 'request');
        $this->assertSame(2, $again->retries);
        $this->assertSame($this->server->url('/ok'), $again->url);
        $this->assertSame('POST', $again->method);
        $this->assertSame(['Authorization' => 'Bearer stand-in'], $again->headers);
        $this->assertSame(['a' => 1], $again->body);
        $this->assertSame(30, $again->http_timeout);
        $this->assertSame(ThrowingStreamCallback::class, $this->property($job, 'callback_name'));
        $this->assertSame($data, $this->property($job, 'data'));
    }

    #[Test]
    public function a_callback_that_throws_with_no_retries_left_queues_nothing(): void
    {
        Queue::fake();
        $this->server = StandInServer::router();

        $request = $this->request($this->server->url('/ok'));
        $request->retries = 0;
        $this->runJob(new SendHttpStreamRequest($request, ThrowingStreamCallback::class, 'ref'));

        $this->assertCount(1, RecordingStreamCallback::$chunks);
        $this->assertSame([], RecordingStreamCallback::$finished);
        $this->assertTrue($this->wasLogged('error', 'stand-in callback failure'));
        Queue::assertNothingPushed();
    }

    /**
     * Today's outcome, not a decision: the read failure is logged and the
     * job queued again, but the loop then hands the callback a $content that
     * was never set, so the job ends in an ErrorException that the
     * RuntimeException catch does not take, and finish() is not called.
     */
    #[Test]
    public function a_reset_before_the_first_chunk_queues_the_job_again_and_then_fails_on_the_unset_chunk(): void
    {
        Queue::fake();
        $this->server = StandInServer::rawSocket('reset-before-body');

        $request = $this->request($this->server->url('/reset'));
        $request->retries = 2;
        $job = new SendHttpStreamRequest($request, RecordingStreamCallback::class, 'ref-reset');

        $thrown = null;
        try {
            $this->runJob($job);
        } catch (\ErrorException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the job ends in an ErrorException');
        $this->assertStringContainsString('Undefined variable $content', $thrown->getMessage());
        $this->assertTrue($this->wasLogged('error', 'Unable to read from stream'), 'the read failure is logged');
        $this->assertSame([], RecordingStreamCallback::$chunks, 'no chunk reaches the callback');
        $this->assertSame([], RecordingStreamCallback::$finished, 'finish() is not called');

        $pushed = Queue::pushed(SendHttpStreamRequest::class);
        $this->assertCount(1, $pushed, 'the job was queued again once before it failed');
        $this->assertSame('http', $pushed->first()->queue);
        $this->assertSame(1, $this->property($pushed->first(), 'request')->retries);
    }

    /**
     * Today's outcome, not a decision: after a reset following part of the
     * body, the failed read hands the callback the previous chunk again; the
     * reset also ends the stream, so the loop stops and finish() is called.
     */
    #[Test]
    public function a_reset_after_part_of_the_body_repeats_the_last_chunk_queues_the_job_again_and_finishes(): void
    {
        Queue::fake();
        $this->server = StandInServer::rawSocket('reset-after-part');

        $request = $this->request($this->server->url('/reset'));
        $request->retries = 2;
        $this->runJob(new SendHttpStreamRequest($request, RecordingStreamCallback::class, 'ref-part'));

        $contents = array_column(RecordingStreamCallback::$chunks, 0);
        $this->assertGreaterThanOrEqual(2, count($contents));
        $last = array_pop($contents);
        $this->assertSame(StandInServer::partBody(), implode('', $contents), 'the part sent arrives in order');
        $this->assertSame(end($contents), $last, 'the chunk before the failed read is handed over again');
        $this->assertTrue($this->wasLogged('error', 'Unable to read from stream'), 'the read failure is logged');
        $this->assertSame([['ref-part', RecordingStreamCallback::$finished[0][1] ?? null]], RecordingStreamCallback::$finished, 'finish() is called once');

        $pushed = Queue::pushed(SendHttpStreamRequest::class);
        $this->assertCount(1, $pushed, 'the job is queued again once');
        $this->assertSame('http', $pushed->first()->queue);
        $this->assertSame(1, $this->property($pushed->first(), 'request')->retries);
    }

    private function request(string $url): HttpRequest
    {
        $request = new HttpRequest();
        $request->setUrl($url);
        $request->method = 'GET';
        $request->http_timeout = 30;

        return $request;
    }

    /** Runs the job's real handle() under a hard time limit. */
    private function runJob(SendHttpStreamRequest $job): void
    {
        if (!function_exists('pcntl_alarm')) {
            $this->fail('The streamed-request pins need the pcntl extension for their time limit.');
        }

        $async = pcntl_async_signals(true);
        $previous = pcntl_signal_get_handler(SIGALRM);
        pcntl_signal(SIGALRM, function () {
            // Armed again in case a catch on the way swallows this one.
            pcntl_alarm(1);
            throw new JobRunTimedOut('The job ran longer than '.self::JOB_SECONDS.' s.');
        });
        pcntl_alarm(self::JOB_SECONDS);

        try {
            $job->handle();
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
            pcntl_async_signals($async);
        }
    }

    private function wasLogged(string $level, string $needle): bool
    {
        foreach ($this->logged as $message) {
            if ($message->level === $level && str_contains($message->message, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function property(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }
}

/**
 * Thrown by the time limit. An Error, not an Exception: neither the job's
 * RuntimeException catches nor the stream's own catch of Exception around
 * its read can take it.
 */
final class JobRunTimedOut extends \Error
{
}
