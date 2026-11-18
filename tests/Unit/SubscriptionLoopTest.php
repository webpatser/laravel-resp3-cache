<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Client\Resp3ClientInterface;
use Resp3\Laravel\Tests\Support\ClientStubDefaults;
use Resp3\Laravel\PubSub\SubscriptionLoop;

/**
 * Drives SubscriptionLoop with a stub client that returns canned replies
 * for command() and a queue of pre-built frames for readNext().
 *
 * Frames are plain arrays (the loop accepts both Resp3\PushMessage and raw
 * arrays); using arrays here keeps unit tests free of the ext-resp3 load.
 */
final class SubscriptionLoopTest extends TestCase
{
    public function test_message_dispatch(): void
    {
        $client = new StubClient(replies: [
            ['subscribe', 'ch1', 1],
            ['message', 'ch1', 'hello'],
            ['message', 'ch1', 'world'],
        ]);
        $messages = [];
        $loop = new SubscriptionLoop($client, ['ch1'], function ($msg, $ch) use (&$messages) {
            $messages[] = [$msg, $ch];
            if (count($messages) === 2) return false;
            return null;
        }, 'subscribe');

        $loop->run();

        $this->assertSame([['hello', 'ch1'], ['world', 'ch1']], $messages);
        $this->assertSame(['SUBSCRIBE', 'UNSUBSCRIBE'], $client->commandsSent);
    }

    public function test_pmessage_dispatch_includes_pattern(): void
    {
        $client = new StubClient(replies: [
            ['psubscribe', 'user.*', 1],
            ['pmessage', 'user.*', 'user.42', 'payload'],
        ]);
        $captured = null;
        $loop = new SubscriptionLoop($client, ['user.*'], function ($msg, $ch, $pattern) use (&$captured) {
            $captured = [$msg, $ch, $pattern];
            return false;
        }, 'psubscribe');

        $loop->run();

        $this->assertSame(['payload', 'user.42', 'user.*'], $captured);
        $this->assertSame(['PSUBSCRIBE', 'PUNSUBSCRIBE'], $client->commandsSent);
    }

    public function test_subscribe_acks_are_ignored(): void
    {
        $client = new StubClient(replies: [
            ['subscribe', 'a', 1],
            ['subscribe', 'b', 2],
            ['message', 'a', 'first'],
        ]);
        $count = 0;
        $loop = new SubscriptionLoop($client, ['a', 'b'], function () use (&$count) {
            $count++;
            return false;
        }, 'subscribe');

        $loop->run();

        $this->assertSame(1, $count, 'callback only fires for message frames, not for subscribe acks');
    }

    public function test_callback_returning_false_exits_with_unsubscribe(): void
    {
        $client = new StubClient(replies: [
            ['subscribe', 'ch1', 1],
            ['message', 'ch1', 'hi'],
        ]);
        $loop = new SubscriptionLoop($client, ['ch1'], fn () => false, 'subscribe');

        $loop->run();

        $this->assertContains('UNSUBSCRIBE', $client->commandsSent);
        $this->assertTrue($client->closed);
    }

    public function test_previous_signal_handlers_are_restored_after_run(): void
    {
        $this->requirePcntl();

        $term = static function (): void {};
        $int = static function (): void {};
        pcntl_signal(SIGTERM, $term);
        pcntl_signal(SIGINT, $int);
        pcntl_async_signals(false);

        $seen = null;
        $client = new StubClient(replies: [['message', 'ch1', 'hi']]);
        $loop = new SubscriptionLoop($client, ['ch1'], function () use (&$seen) {
            // While the loop runs, its own handlers are in place.
            $seen = pcntl_signal_get_handler(SIGTERM);
            return false;
        }, 'subscribe');

        $loop->run();

        $this->assertNotSame($term, $seen);
        $this->assertSame($term, pcntl_signal_get_handler(SIGTERM));
        $this->assertSame($int, pcntl_signal_get_handler(SIGINT));
        $this->assertFalse(pcntl_async_signals());
    }

    public function test_previous_signal_handlers_are_restored_when_run_throws(): void
    {
        $this->requirePcntl();

        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_IGN);
        pcntl_async_signals(false);

        $client = new StubClient(replies: [new \Resp3\RedisException('NOPERM no permissions')]);
        $loop = new SubscriptionLoop($client, ['ch1'], fn () => false, 'subscribe');

        try {
            $loop->run();
            $this->fail('expected ServerException');
        } catch (\Resp3\Laravel\Client\ServerException) {
        }

        $this->assertSame(SIG_DFL, pcntl_signal_get_handler(SIGTERM));
        $this->assertSame(SIG_IGN, pcntl_signal_get_handler(SIGINT));
        $this->assertFalse(pcntl_async_signals());
        $this->assertTrue($client->closed);
    }

    public function test_sigterm_during_loop_reaches_previous_handler_once_after_cleanup(): void
    {
        $this->requirePosixKill();

        $calls = [];
        $client = new StubClient(replies: [
            ['message', 'ch1', 'first'],
            ['message', 'ch1', 'second'],
        ]);
        $previous = function (int $signo) use (&$calls, $client): void {
            $calls[] = [$signo, $client->closed, $client->commandsSent];
        };
        pcntl_signal(SIGTERM, $previous);
        pcntl_async_signals(false);

        $messages = [];
        $loop = new SubscriptionLoop($client, ['ch1'], function ($msg) use (&$messages) {
            $messages[] = $msg;
            posix_kill(getmypid(), SIGTERM);
            return null;
        }, 'subscribe');

        $loop->run();

        $this->assertSame(['first'], $messages, 'the loop stops after the signal');
        $this->assertSame([[SIGTERM, true, ['SUBSCRIBE', 'UNSUBSCRIBE']]], $calls,
            'previous handler runs exactly once, after unsubscribe and close');
        $this->assertSame($previous, pcntl_signal_get_handler(SIGTERM));
        $this->assertFalse(pcntl_async_signals());
    }

    public function test_signal_before_first_read_stops_loop_and_reaches_previous_handler_once(): void
    {
        $this->requirePosixKill();

        $calls = [];
        $previous = function (int $signo) use (&$calls): void {
            $calls[] = $signo;
        };
        pcntl_signal(SIGTERM, $previous);
        pcntl_async_signals(false);

        $client = new StubClient(replies: [['message', 'ch1', 'never']]);
        // Arrives after the handlers are installed, before the first readNext().
        $client->onSend = static function (string $name): void {
            if ($name === 'SUBSCRIBE') posix_kill(getmypid(), SIGTERM);
        };

        $messages = 0;
        $loop = new SubscriptionLoop($client, ['ch1'], function () use (&$messages) {
            $messages++;
            return false;
        }, 'subscribe');

        $loop->run();

        $this->assertSame(0, $messages, 'no frame is read once the signal is in');
        $this->assertSame(0, $client->reads);
        $this->assertSame([SIGTERM], $calls);
        $this->assertTrue($client->closed);
        $this->assertSame($previous, pcntl_signal_get_handler(SIGTERM));
    }

    private function requirePosixKill(): void
    {
        $this->requirePcntl();
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix extension not loaded');
        }
    }

    protected function tearDown(): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
        }
        parent::tearDown();
    }

    private function requirePcntl(): void
    {
        if (!function_exists('pcntl_signal_get_handler') || !function_exists('pcntl_async_signals')) {
            $this->markTestSkipped('pcntl extension not loaded');
        }
    }

    public function test_invalid_method_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SubscriptionLoop(new StubClient([]), ['ch'], fn () => null, 'sniffsniff');
    }

    public function test_empty_channel_list_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SubscriptionLoop(new StubClient([]), [], fn () => null, 'subscribe');
    }
}

/** Test double implementing Resp3ClientInterface. */
final class StubClient implements Resp3ClientInterface
{
    use ClientStubDefaults;

    public function send(string $name, mixed ...$args): void
    {
        $this->command($name, ...$args);
        if ($this->onSend !== null) ($this->onSend)(strtoupper($name));
    }

    /** @var list<string> */
    public array $commandsSent = [];
    public bool $closed = false;
    public int $reads = 0;
    public ?\Closure $onSend = null;

    /** @param  list<mixed>  $replies */
    public function __construct(public array $replies) {}

    public function command(string $name, mixed ...$args): mixed
    {
        $this->commandsSent[] = strtoupper($name);
        return 'OK';
    }

    public function readNext(): mixed
    {
        $this->reads++;
        return array_shift($this->replies);
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function isConnected(): bool
    {
        return !$this->closed;
    }

    public function pipeline(array $commands): array
    {
        return [];
    }
}
