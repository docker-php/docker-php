<?php

declare(strict_types=1);

namespace Docker\Stream;

use Docker\Exception\StreamErrorException;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Represent a stream that decode a stream with multiple json in it.
 */
abstract class MultiJsonStream extends CallbackStream
{
    use ReadsJsonDocuments;

    /** @var SerializerInterface Serializer to decode incoming json object */
    private $serializer;

    private ?bool $throwOnError = null;

    public function __construct(StreamInterface $stream, SerializerInterface $serializer)
    {
        parent::__construct($stream);

        $this->serializer = $serializer;
    }

    protected function readFrame()
    {
        $jsonFrame = $this->readJsonDocument();
        if (null === $jsonFrame) {
            return null;
        }

        return $this->serializer->deserialize($jsonFrame, 'Docker\\API\\Model\\'.$this->getDecodeClass(), 'json');
    }

    /**
     * Get the decode class to pass to serializer.
     *
     * @return string
     */
    abstract protected function getDecodeClass();

    /**
     * Whether wait() throws a StreamErrorException when Docker reports an error
     * in a frame. Docker::throwOnStreamError() sets this for a client's streams.
     */
    public function throwOnError(bool $enabled = true): static
    {
        $this->throwOnError = $enabled;

        return $this;
    }

    /**
     * Read the stream to its end, then report the first error Docker sent in a
     * frame: as an exception with throwOnError(), or as a deprecation notice when
     * the option is not set.
     */
    public function wait(): void
    {
        $error = null;
        $this->onFrame(static function (object $frame) use (&$error): void {
            $error ??= FrameError::message($frame);
        });

        parent::wait();

        if (null === $error || false === $this->throwOnError) {
            return;
        }

        if ($this->throwOnError) {
            throw new StreamErrorException($error);
        }

        trigger_deprecation(
            'docker-php/docker-php',
            '4.2',
            'Docker reported an error in a progress stream: "%s". wait() returned; from 5.0 it will throw %s. Call Docker::throwOnStreamError() to opt in now, or pass false to keep returning.',
            $error,
            StreamErrorException::class
        );
    }
}
