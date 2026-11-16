<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3ClientInterface;
use Resp3\Laravel\Tests\Support\ClientStubDefaults;

/** Records every command and can be primed with a queue of replies. */
final class RecordingClient implements Resp3ClientInterface
{
    use ClientStubDefaults;

    public function send(string $name, mixed ...$args): void
    {
        $this->command($name, ...$args);
    }

    /** @var list<array> */
    public array $commandsSent = [];
    public bool $closed = false;

    public function __construct(
        public array $replies = [],
        public bool $throwOnFirstCommand = false,
    ) {}

    public function command(string $name, mixed ...$args): mixed
    {
        $this->commandsSent[] = [strtoupper($name), ...$args];
        if ($this->throwOnFirstCommand) {
            $this->throwOnFirstCommand = false;
            throw new ConnectionException('simulated socket failure');
        }
        return array_shift($this->replies);
    }

    public function readNext(): mixed { return array_shift($this->replies); }
    public function pipeline(array $commands): array
    {
        $out = [];
        foreach ($commands as $_) {
            $out[] = array_shift($this->replies);
        }
        return $out;
    }
    public function close(): void { $this->closed = true; }
    public function isConnected(): bool { return !$this->closed; }
}
