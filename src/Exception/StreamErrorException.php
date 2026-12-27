<?php

declare(strict_types=1);

namespace Docker\Exception;

/**
 * Docker reported an error inside a build, pull or push progress stream.
 *
 * The HTTP response was 200, so the request succeeded and the failure arrives
 * as an error frame while the stream is read.
 */
final class StreamErrorException extends \RuntimeException
{
}
