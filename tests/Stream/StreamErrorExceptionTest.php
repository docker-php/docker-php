<?php

declare(strict_types=1);

namespace Docker\Tests\Stream;

use Docker\API\Model\CreateImageInfo;
use Docker\Docker;
use Docker\Exception\StreamErrorException;
use Docker\Stream\BuildStream;
use Docker\Stream\CreateImageStream;
use Docker\Stream\EventStream;
use Docker\Stream\FrameError;
use Docker\Stream\PushStream;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class StreamErrorExceptionTest extends TestCase
{
    private const JSON = ['Content-Type' => 'application/json'];
    private const DENIED = "{\"status\":\"Pulling\"}\n{\"errorDetail\":{\"message\":\"pull denied\"},\"error\":\"pull denied\"}\n";

    private array $deprecations = [];

    protected function setUp(): void
    {
        set_error_handler(function (int $level, string $message): bool {
            $this->deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public function testPullThrowsOnErrorFrameAfterDeliveringItToCallbacks(): void
    {
        $docker = $this->docker(self::DENIED)->throwOnStreamError();
        $stream = $docker->imageCreate(null, ['fromImage' => 'registry.example.com/team/app', 'tag' => 'latest']);
        self::assertInstanceOf(CreateImageStream::class, $stream);

        $statuses = [];
        $stream->onFrame(static function (CreateImageInfo $frame) use (&$statuses): void {
            $statuses[] = $frame->getStatus();
        });

        try {
            $stream->wait();
            self::fail('An error frame must make wait() throw.');
        } catch (StreamErrorException $error) {
            self::assertSame('pull denied', $error->getMessage());
        }

        self::assertSame(['Pulling', null], $statuses);
        self::assertSame([], $this->deprecations);
    }

    public function testBuildThrowsOnErrorFrame(): void
    {
        $docker = $this->docker("{\"stream\":\"Step 1\\n\"}\n{\"errorDetail\":{\"message\":\"build failed\"},\"error\":\"build failed\"}\n")->throwOnStreamError();
        $stream = $docker->imageBuild(null, ['t' => 'example:latest']);
        self::assertInstanceOf(BuildStream::class, $stream);

        $this->expectException(StreamErrorException::class);
        $this->expectExceptionMessage('build failed');

        $stream->wait();
    }

    public function testPushThrowsOnErrorFrame(): void
    {
        $docker = $this->docker("{\"status\":\"Pushing\"}\n{\"errorDetail\":{\"message\":\"push denied\"},\"error\":\"push denied\"}\n")->throwOnStreamError();
        $stream = $docker->imagePush('registry.example.com/team/app', ['tag' => 'latest'], ['X-Registry-Auth' => '']);
        self::assertInstanceOf(PushStream::class, $stream);

        $this->expectException(StreamErrorException::class);
        $this->expectExceptionMessage('push denied');

        $stream->wait();
    }

    public function testWaitReturnsWhenNoFrameHasAnError(): void
    {
        $docker = $this->docker("{\"status\":\"Pulling\"}\n{\"status\":\"Done\"}\n")->throwOnStreamError();
        $stream = $docker->imageCreate(null, ['fromImage' => 'busybox', 'tag' => 'latest']);
        self::assertInstanceOf(CreateImageStream::class, $stream);

        $statuses = [];
        $stream->onFrame(static function (CreateImageInfo $frame) use (&$statuses): void {
            $statuses[] = $frame->getStatus();
        });
        $stream->wait();

        self::assertSame(['Pulling', 'Done'], $statuses);
    }

    public function testWaitReturnsWithADeprecationByDefault(): void
    {
        $stream = $this->pull($this->docker(self::DENIED));
        $errors = [];
        $stream->onFrame(static function (CreateImageInfo $frame) use (&$errors): void {
            $errors[] = FrameError::message($frame);
        });

        $stream->wait();

        self::assertSame([null, 'pull denied'], $errors);
        self::assertCount(1, $this->deprecations);
        self::assertStringContainsString('"pull denied"', $this->deprecations[0]);
        self::assertStringContainsString('Docker::throwOnStreamError()', $this->deprecations[0]);
    }

    public function testNoDeprecationWithoutAnError(): void
    {
        $this->pull($this->docker("{\"status\":\"Done\"}\n"))->wait();

        self::assertSame([], $this->deprecations);
    }

    public function testOptOutReturnsWithoutADeprecation(): void
    {
        $this->pull($this->docker(self::DENIED)->throwOnStreamError(false))->wait();

        self::assertSame([], $this->deprecations);
    }

    public function testCallbackExceptionsAreNotReplaced(): void
    {
        $stream = $this->pull($this->docker(self::DENIED)->throwOnStreamError());
        $stream->onFrame(static function (CreateImageInfo $frame): void {
            if (null !== FrameError::message($frame)) {
                throw new \DomainException('from the callback');
            }
        });

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('from the callback');
        $stream->wait();
    }

    public function testEventStreamsHaveNoErrorFrames(): void
    {
        $events = 0;
        $stream = $this->docker("{\"Type\":\"container\",\"Action\":\"die\"}\n")->throwOnStreamError()->systemEvents();
        self::assertInstanceOf(EventStream::class, $stream);
        $stream->onFrame(static function () use (&$events): void {
            ++$events;
        });

        $stream->wait();

        self::assertSame(1, $events);
    }

    private function pull(Docker $docker): CreateImageStream
    {
        $stream = $docker->imageCreate(null, ['fromImage' => 'registry.example.com/team/app', 'tag' => 'latest']);
        self::assertInstanceOf(CreateImageStream::class, $stream);

        return $stream;
    }

    private function docker(string $body): Docker
    {
        $responses = [
            new Response(200, self::JSON, '{}'),
            new Response(200, self::JSON, $body),
        ];
        $httpClient = new class($responses) implements ClientInterface {
            public function __construct(private array $responses)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return array_shift($this->responses) ?? throw new \LogicException('Unexpected request '.$request->getUri());
            }
        };

        return Docker::create($httpClient, [], [], false);
    }
}
