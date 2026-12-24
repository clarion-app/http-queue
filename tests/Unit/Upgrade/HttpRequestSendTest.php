<?php

namespace ClarionApp\HttpQueue\Tests\Unit\Upgrade;

use ClarionApp\HttpQueue\HandleHttpResponse;
use ClarionApp\HttpQueue\HttpRequest;
use ClarionApp\HttpQueue\Jobs\SendHttpRequest;
use ClarionApp\HttpQueue\Tests\TestCase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** Records what SendHttpRequest hands its callback. */
class RecordingResponseCallback extends HandleHttpResponse
{
    /** @var list<array{status: int, body: string, data: mixed, seconds: mixed}> */
    public static array $seen = [];

    public function handle(Response $response, $data, $seconds)
    {
        self::$seen[] = ['status' => $response->status(), 'body' => $response->body(), 'data' => $data, 'seconds' => $seconds];
    }
}

/** A class that is not a HandleHttpResponse. */
class NotAResponseCallback
{
}

/**
 * The requests the real SendHttpRequest::handle() sends, for every method
 * and for array, null and string bodies, and what its callback receives.
 */
class HttpRequestSendTest extends TestCase
{
    private const URL = 'https://api.example.test/v1/items?x=1';

    /** @var list<array<string, mixed>> */
    private array $options = [];

    protected function setUp(): void
    {
        parent::setUp();

        RecordingResponseCallback::$seen = [];
        $this->options = [];
        Http::fake(function (Request $request, array $options) {
            $this->options[] = $options;

            return Http::response('{"created":true}', 201, ['X-Stand-In' => 'yes']);
        });
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: string, 3: string|null}>
     *   method, body, the body sent, the Content-Type sent (null: none)
     */
    public static function requests(): array
    {
        return [
            'POST with an array body' => ['POST', ['a' => 1], '{"a":1}', 'application/json'],
            'PUT with a null body' => ['PUT', null, '', null],
            'PATCH with a string body' => ['PATCH', 'raw-string', '"raw-string"', 'application/json'],
            'DELETE with an array body' => ['DELETE', ['z' => 2], '{"z":2}', 'application/json'],
            'GET ignores the body' => ['GET', ['ignored' => 1], '', null],
            'lower-case post' => ['post', ['a' => 1], '{"a":1}', 'application/json'],
            'an unknown method is sent as GET' => ['OPTIONS', ['a' => 1], '', null],
        ];
    }

    #[Test]
    #[DataProvider('requests')]
    public function the_request_is_sent_with_its_method_url_headers_body_and_timeout(string $method, mixed $body, string $sentBody, ?string $contentType): void
    {
        $request = new HttpRequest();
        $request->setUrl(self::URL);
        $request->method = $method;
        $request->headers = ['Authorization' => 'Bearer t', 'X-Custom' => 'custom value'];
        $request->body = $body;
        $request->http_timeout = 7;

        (new SendHttpRequest($request, RecordingResponseCallback::class, ['caller' => $method]))->handle();

        $expectedMethod = in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true) ? strtoupper($method) : 'GET';
        Http::assertSentCount(1);
        Http::assertSent(function (Request $sent) use ($expectedMethod, $sentBody, $contentType) {
            $this->assertSame($expectedMethod, $sent->method());
            $this->assertSame(self::URL, $sent->url());
            $this->assertSame(['Bearer t'], $sent->header('Authorization'));
            $this->assertSame(['custom value'], $sent->header('X-Custom'));
            $this->assertSame($sentBody, $sent->body());
            if ($contentType === null) {
                $this->assertFalse($sent->hasHeader('Content-Type'), 'no Content-Type without a body');
            } else {
                $this->assertSame([$contentType], $sent->header('Content-Type'));
            }

            return true;
        });

        $this->assertCount(1, $this->options);
        $this->assertSame(7, $this->options[0]['timeout'] ?? null, 'the request\'s own timeout is used');

        $this->assertCount(1, RecordingResponseCallback::$seen);
        $seen = RecordingResponseCallback::$seen[0];
        $this->assertSame(201, $seen['status']);
        $this->assertSame('{"created":true}', $seen['body']);
        $this->assertSame(['caller' => $method], $seen['data']);
        $this->assertIsInt($seen['seconds']);
        $this->assertGreaterThanOrEqual(0, $seen['seconds']);
    }

    #[Test]
    public function with_no_headers_the_request_carries_none_of_its_own_and_the_default_timeout(): void
    {
        $request = new HttpRequest();
        $request->setUrl(self::URL);

        (new SendHttpRequest($request, RecordingResponseCallback::class, 'plain'))->handle();

        Http::assertSent(function (Request $sent) {
            $this->assertSame('GET', $sent->method());
            $this->assertFalse($sent->hasHeader('Authorization'));

            return true;
        });
        $this->assertSame(120, $this->options[0]['timeout'] ?? null);
        $this->assertSame('plain', RecordingResponseCallback::$seen[0]['data']);
    }

    #[Test]
    public function the_job_taken_from_the_sync_queue_sends_the_request_and_reaches_the_callback(): void
    {
        $this->app['config']->set('queue.default', 'sync');

        $request = new HttpRequest();
        $request->setUrl(self::URL);
        $request->method = 'POST';
        $request->body = ['a' => 1];

        SendHttpRequest::dispatch($request, RecordingResponseCallback::class, ['via' => 'sync']);

        Http::assertSent(fn (Request $sent) => $sent->method() === 'POST' && $sent->body() === '{"a":1}');
        $this->assertSame(['via' => 'sync'], RecordingResponseCallback::$seen[0]['data'] ?? null);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function badCallbacks(): array
    {
        return [
            'a class that does not exist' => ['NoSuch\\Callback\\ClassName', "Callback class 'NoSuch\\Callback\\ClassName' does not exist."],
            'a class that is not a HandleHttpResponse' => [NotAResponseCallback::class, "Callback class '".NotAResponseCallback::class."' must be a subclass of HandleHttpResponse."],
        ];
    }

    #[Test]
    #[DataProvider('badCallbacks')]
    public function a_bad_callback_is_refused_after_the_request_was_sent(string $callback, string $message): void
    {
        $request = new HttpRequest();
        $request->setUrl(self::URL);
        $request->method = 'POST';
        $request->body = ['a' => 1];

        $thrown = null;
        try {
            (new SendHttpRequest($request, $callback))->handle();
        } catch (\InvalidArgumentException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'the callback is refused');
        $this->assertSame($message, $thrown->getMessage());
        Http::assertSentCount(1);
    }
}
