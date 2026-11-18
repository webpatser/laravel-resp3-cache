<?php declare(strict_types=1);

namespace Resp3\Laravel\Client;

/**
 * Raised on socket errors (connect failure, broken pipe, read timeout).
 * Protocol-level errors from the server come back as Resp3\RedisException
 * via the ext-resp3 parser.
 *
 * $requestSent is true when the failure came after the whole command was
 * written, while waiting for its reply: the server may have run it. A
 * failure before that point (connect, handshake, write) leaves it false.
 *
 * $sessionLost is true when a MULTI or WATCH was open on the socket that
 * failed, or when the command was refused because such a socket was lost
 * earlier. That session is gone: the command must not be retried on a new
 * socket, whatever $requestSent says.
 */
final class ConnectionException extends \RuntimeException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly bool $requestSent = false,
        public readonly bool $sessionLost = false,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /** The same failure, flagged as having happened after the request went out. */
    public static function afterRequestSent(self $e): self
    {
        return $e->requestSent
            ? $e
            : new self($e->getMessage(), $e->getCode(), $e->getPrevious(), requestSent: true, sessionLost: $e->sessionLost);
    }

    /** The same failure, flagged as having taken an open MULTI or WATCH with it. */
    public static function inLostSession(self $e): self
    {
        return $e->sessionLost
            ? $e
            : new self($e->getMessage(), $e->getCode(), $e->getPrevious(), requestSent: $e->requestSent, sessionLost: true);
    }
}
