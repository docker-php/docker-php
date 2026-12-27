<?php

declare(strict_types=1);

namespace Docker\Tests\Stream;

use Docker\API\Model\CreateImageInfo;
use Docker\Docker;
use Docker\Exception\StreamErrorException;
use Docker\Stream\BuildStream;
use Docker\Stream\CreateImageStream;
use Docker\Stream\PushStream;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class StreamErrorExceptionTest extends TestCase
{
    private const JSON = ['Content-Type' => 'application/json'];

    public function testPullThrowsOnErrorFrameAfterDeliveringItToCallbacks(): void
    {
        $docker = $this->docker("{\"status\":\"Pulling\"}\n{\"errorDetail\":{\"message\":\"pull denied\"},\"error\":\"pull denied\"}\n");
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
    }

    public function testBuildThrowsOnErrorFrame(): void
    {
        $docker = $this->docker("{\"stream\":\"Step 1\\n\"}\n{\"errorDetail\":{\"message\":\"build failed\"},\"error\":\"build failed\"}\n");
        $stream = $docker->imageBuild(null, ['t' => 'example:latest']);
        self::assertInstanceOf(BuildStream::class, $stream);

        $this->expectException(StreamErrorException::class);
        $this->expectExceptionMessage('build failed');

        $stream->wait();
    }

    public function testPushThrowsOnErrorFrame(): void
    {
        $docker = $this->docker("{\"status\":\"Pushing\"}\n{\"errorDetail\":{\"message\":\"push denied\"},\"error\":\"push denied\"}\n");
        $stream = $docker->imagePush('registry.example.com/team/app', ['tag' => 'latest'], ['X-Registry-Auth' => '']);
        self::assertInstanceOf(PushStream::class, $stream);

        $this->expectException(StreamErrorException::class);
        $this->expectExceptionMessage('push denied');

        $stream->wait();
    }

    public function testWaitReturnsWhenNoFrameHasAnError(): void
    {
        $docker = $this->docker("{\"status\":\"Pulling\"}\n{\"status\":\"Done\"}\n");
        $stream = $docker->imageCreate(null, ['fromImage' => 'busybox', 'tag' => 'latest']);
        self::assertInstanceOf(CreateImageStream::class, $stream);

        $statuses = [];
        $stream->onFrame(static function (CreateImageInfo $frame) use (&$statuses): void {
            $statuses[] = $frame->getStatus();
        });
        $stream->wait();

        self::assertSame(['Pulling', 'Done'], $statuses);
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
