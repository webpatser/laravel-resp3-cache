<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3ClientInterface;
use Resp3\Laravel\Tests\Support\ClientStubDefaults;

/** Stand-in for a Resp3ClientInterface, never opens a socket. */
final class FakeSentinel implements Resp3ClientInterface
{
    use ClientStubDefaults;

    public function send(string $name, mixed ...$args): void {}

    public function __construct(
        public mixed $reply = null,
        public bool $throwsOnConnect = false,
    ) {}

    public function command(string $name, mixed ...$args): mixed
    {
        if ($this->throwsOnConnect) {
            throw new ConnectionException('simulated socket failure');
        }
        return $this->reply;
    }

    public function close(): void {}
    public function isConnected(): bool { return !$this->throwsOnConnect; }
    public function readNext(): mixed { return null; }
    public function pipeline(array $commands): array { return []; }
}
