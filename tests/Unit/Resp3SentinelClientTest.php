<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3ClientInterface;
use Resp3\Laravel\Client\ServerCapabilities;
use Resp3\Laravel\Connections\Resp3Connection;
use Resp3\Laravel\Sentinel\Resp3SentinelClient;
use Resp3\Laravel\Sentinel\SentinelDiscovery;
use Resp3\Laravel\Tests\Support\ClientStubDefaults;

/**
 * Resp3SentinelClient routing + retry behaviour with stub data-plane
 * clients. Discovery is provided through the same factory pattern so
 * unit tests stay socket-free.
 */
final class Resp3SentinelClientTest extends TestCase
{
    public function test_command_routes_to_discovered_master(): void
    {
        $dataClient = new RecordingClient(replies: ['PONG']);
        $sentinel = $this->makeSentinel(
            masterAddr: ['10.0.0.5', '6500'],
            dataClient: $dataClient,
        );

        $this->assertSame('PONG', $sentinel->command('PING'));
        $this->assertSame([['PING']], $dataClient->commandsSent);
    }

    public function test_connection_exception_triggers_rediscovery_and_retry(): void
    {
        $first  = new RecordingClient(throwOnFirstCommand: true);
        $second = new RecordingClient(replies: ['after-failover']);

        $sentinel = $this->makeSentinelWithSequence(
            masterAddrs: [['10.0.0.5', '6500'], ['10.0.0.6', '6500']],
            dataClients: [$first, $second],
        );

        $this->assertSame('after-failover', $sentinel->command('GET', 'k'));
        $this->assertTrue($first->closed);
    }

    // The READONLY-on-demoted-master rediscovery path needs a real
    // Resp3\RedisException (provided by ext-resp3) and is exercised in
    // tests/Feature/SentinelTest::test_failover_picks_up_new_master.

    public function test_discovery_failure_propagates(): void
    {
        $sentinel = new Resp3SentinelClient(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: fn () => new FakeSentinel(throwsOnConnect: true),
            ),
            clientFactory: fn () => new RecordingClient(),
        );

        $this->expectException(ConnectionException::class);
        $sentinel->command('PING');
    }

    public function test_close_drops_underlying_client(): void
    {
        $client = new RecordingClient(replies: ['PONG']);
        $sentinel = $this->makeSentinel(['10.0.0.5', '6500'], $client);

        $sentinel->command('PING');
        $sentinel->close();

        $this->assertTrue($client->closed);
    }

    // --- replay rule after a failover --------------------------------------
    //
    // A command whose bytes reached the old master may have run there. Only
    // a batch that cannot change data (reads, PING, ECHO, CLIENT CACHING),
    // sent outside MULTI and WATCH, is sent again on the new master.
    // Everything else fails once with ConnectionException, as Laravel's
    // phpredis connection does; the next command goes to the new master.

    public function test_pipeline_of_reads_is_replayed_on_new_master(): void
    {
        $old = new ScriptedClient(failNext: true);
        $new = new ScriptedClient(replies: ['a', ['b', 'c']]);
        $sentinel = $this->failoverSentinel($old, $new);

        $this->assertSame(['a', ['b', 'c']], $sentinel->pipeline([['GET', 'a'], ['MGET', 'b', 'c']]));
        $this->assertSame([['pipeline', [['GET', 'a'], ['MGET', 'b', 'c']]]], $new->calls);
        $this->assertTrue($old->closed);
    }

    public function test_write_is_not_replayed_after_connection_loss(): void
    {
        $old = new ScriptedClient(failNext: true);
        $new = new ScriptedClient(replies: ['v']);
        $sentinel = $this->failoverSentinel($old, $new);

        try {
            $sentinel->command('INCR', 'counter');
            $this->fail('A write that may have run on the old master was replayed');
        } catch (ConnectionException) {
        }

        $this->assertSame([['command', ['INCR', 'counter']]], $old->calls);
        $this->assertSame([], $new->calls, 'INCR must not reach the new master');
        $this->assertTrue($old->closed);

        // The failure dropped the old master: the next command rediscovers.
        $this->assertSame('v', $sentinel->command('GET', 'counter'));
        $this->assertSame([['command', ['GET', 'counter']]], $new->calls);
    }

    public function test_mixed_pipeline_is_not_replayed(): void
    {
        $old = new ScriptedClient(failNext: true);
        $new = new ScriptedClient();
        $sentinel = $this->failoverSentinel($old, $new);

        $this->expectException(ConnectionException::class);
        try {
            $sentinel->pipeline([['GET', 'a'], ['SET', 'b', '1']]);
        } finally {
            $this->assertSame([], $new->calls);
        }
    }

    public function test_transaction_is_not_replayed_without_multi_on_new_master(): void
    {
        $old = new ScriptedClient(replies: ['OK'], failOnPipeline: true);
        $new = new ScriptedClient();
        $connection = new Resp3Connection($this->failoverSentinel($old, $new));

        $connection->multi();
        $connection->set('a', '1');
        $connection->incr('b');

        try {
            $connection->exec();
            $this->fail('EXEC body was replayed on the new master');
        } catch (ConnectionException) {
        }

        $this->assertSame(
            [['command', ['MULTI']], ['pipeline', [['SET', 'a', '1'], ['INCR', 'b'], ['EXEC']]]],
            $old->calls,
        );
        $this->assertSame([], $new->calls, 'the queued SET and INCR must not run outside MULTI');
    }

    public function test_exec_is_not_sent_on_a_new_socket_when_the_multi_socket_is_gone(): void
    {
        $old = new ScriptedClient(replies: ['OK']);
        $new = new ScriptedClient(replies: ['x']);
        $connection = new Resp3Connection($this->failoverSentinel($old, $new));

        $connection->multi();
        $connection->set('a', '1');
        $old->connected = false; // socket dropped between MULTI and EXEC

        try {
            $connection->exec();
            $this->fail('EXEC body was sent on a socket that never saw MULTI');
        } catch (ConnectionException) {
        }

        $this->assertSame([], $new->calls);
        $this->assertSame('x', $connection->get('a'), 'later commands use the new master');
    }

    public function test_read_inside_watch_is_not_replayed(): void
    {
        $old = new ScriptedClient(replies: ['OK'], failAfter: 1);
        $new = new ScriptedClient(replies: ['OK', 'QUEUED', ['OK']]);
        $sentinel = $this->failoverSentinel($old, $new);

        $sentinel->command('WATCH', 'k');
        try {
            $sentinel->command('GET', 'k');
            $this->fail('A read after WATCH was replayed on a socket without the WATCH');
        } catch (ConnectionException) {
        }
        $this->assertSame([], $new->calls);

        // The WATCH is gone with the old socket: a transaction that relies
        // on it must not commit on the new master.
        $sentinel->command('MULTI');
        try {
            $sentinel->pipeline([['SET', 'k', '2'], ['EXEC']]);
            $this->fail('EXEC ran without the WATCH it relied on');
        } catch (ConnectionException) {
        }
        $this->assertSame([['command', ['MULTI']]], $new->calls);
        $this->assertTrue($new->closed, 'the open MULTI on the new socket is dropped');
    }

    public function test_connect_failure_retries_a_write_on_rediscovered_master(): void
    {
        $old = new ScriptedClient(failConnect: true);
        $new = new ScriptedClient(replies: [2]);
        $sentinel = $this->failoverSentinel($old, $new);

        // Nothing left the client when the connect failed, so the write is safe to send.
        $this->assertSame(2, $sentinel->command('INCR', 'counter'));
        $this->assertSame([], $old->calls);
        $this->assertSame([['command', ['INCR', 'counter']]], $new->calls);
    }

    public function test_write_that_never_reached_the_server_is_sent_on_new_master(): void
    {
        $old = new ScriptedClient(failNext: true, failSent: false);
        $new = new ScriptedClient(replies: [1]);
        $sentinel = $this->failoverSentinel($old, $new);

        $this->assertSame(1, $sentinel->command('INCR', 'counter'));
        $this->assertSame([['command', ['INCR', 'counter']]], $new->calls);
    }

    public function test_unsent_command_is_not_moved_to_new_master_inside_multi(): void
    {
        $old = new ScriptedClient(replies: ['OK'], failAfter: 1, failSent: false);
        $new = new ScriptedClient();
        $sentinel = $this->failoverSentinel($old, $new);

        $sentinel->command('MULTI');
        $this->expectException(ConnectionException::class);
        try {
            $sentinel->command('SET', 'a', '1');
        } finally {
            $this->assertSame([], $new->calls);
        }
    }

    public function test_send_is_retried_because_a_failed_write_never_ran(): void
    {
        $old = new ScriptedClient(failNext: true);
        $new = new ScriptedClient();
        $sentinel = $this->failoverSentinel($old, $new);

        $sentinel->send('SUBSCRIBE', 'news');

        $this->assertSame([['send', ['SUBSCRIBE', 'news']]], $new->calls);
    }

    public function test_write_after_a_silently_lost_watch_is_refused(): void
    {
        $old = new ScriptedClient(replies: ['OK']);
        $new = new ScriptedClient(replies: ['OK']);
        $sentinel = $this->failoverSentinel($old, $new);

        $sentinel->command('WATCH', 'k');
        $old->connected = false; // socket dropped while idle

        try {
            $sentinel->command('SET', 'k', 'v');
            $this->fail('SET ran on a new socket without the WATCH');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->sessionLost);
            $this->assertFalse($e->requestSent);
        }
        $this->assertSame([], $new->calls);
    }

    public function test_lost_session_failure_from_the_data_client_is_not_retried(): void
    {
        $old = new ScriptedClient(failNext: true, failSent: false, failLost: true);
        $new = new ScriptedClient(replies: ['OK']);
        $sentinel = $this->failoverSentinel($old, $new);

        try {
            $sentinel->command('SET', 'k', 'v');
            $this->fail('A lost-session refusal was retried on the new master');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->sessionLost);
        }
        $this->assertSame([], $new->calls);
    }

    public function test_multi_that_failed_before_it_was_sent_is_replayed_and_its_exec_runs(): void
    {
        $old = new ScriptedClient(failNext: true, failSent: false);
        $new = new ScriptedClient(replies: ['OK', 'QUEUED', ['OK']]);
        $sentinel = $this->failoverSentinel($old, $new);

        $this->assertSame('OK', $sentinel->command('MULTI'));
        $this->assertSame('QUEUED', $sentinel->command('SET', 'a', '1'));
        $this->assertSame(['OK'], $sentinel->command('EXEC'));
        $this->assertSame(
            [['command', ['MULTI']], ['command', ['SET', 'a', '1']], ['command', ['EXEC']]],
            $new->calls,
        );
    }

    public function test_debug_is_not_replayed_after_connection_loss(): void
    {
        $old = new ScriptedClient(failNext: true);
        $new = new ScriptedClient(replies: ['OK']);
        $sentinel = $this->failoverSentinel($old, $new);

        try {
            $sentinel->command('DEBUG', 'SLEEP', '0');
            $this->fail('DEBUG was replayed on the new master');
        } catch (ConnectionException) {
        }
        $this->assertSame([], $new->calls);
    }

    // --- helpers ---------------------------------------------------------

    private function failoverSentinel(ScriptedClient $old, ScriptedClient $new): Resp3SentinelClient
    {
        $masters = [['10.0.0.5', '6500'], ['10.0.0.6', '6500']];
        $clients = [$old, $new];

        return new Resp3SentinelClient(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: function () use (&$masters) {
                    return new FakeSentinel(reply: array_shift($masters) ?? ['10.0.0.6', '6500']);
                },
            ),
            clientFactory: function () use (&$clients) {
                return array_shift($clients) ?? throw new \LogicException('no more data clients');
            },
        );
    }

    /** @param array{0:string,1:string|int} $masterAddr */
    private function makeSentinel(array $masterAddr, RecordingClient $dataClient): Resp3SentinelClient
    {
        return new Resp3SentinelClient(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: fn () => new FakeSentinel(reply: $masterAddr),
            ),
            clientFactory: fn () => $dataClient,
        );
    }

    /**
     * @param  list<array{0:string,1:string|int}>  $masterAddrs
     * @param  list<RecordingClient>               $dataClients
     */
    private function makeSentinelWithSequence(array $masterAddrs, array $dataClients): Resp3SentinelClient
    {
        $sentinelReplies = $masterAddrs;
        $dataSequence    = $dataClients;

        return new Resp3SentinelClient(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: function () use (&$sentinelReplies) {
                    return new FakeSentinel(reply: array_shift($sentinelReplies));
                },
            ),
            clientFactory: function () use (&$dataSequence) {
                return array_shift($dataSequence);
            },
        );
    }
}

/**
 * Data-plane double for the failover tests. Records every call that reached
 * the "socket" and can fail like Resp3Client does: a connect failure throws
 * before anything is recorded, a socket failure after the call went out
 * throws and leaves the client disconnected.
 */
final class ScriptedClient implements Resp3ClientInterface
{
    use ClientStubDefaults;

    /** @var list<array{0: string, 1: array}> */
    public array $calls = [];
    public bool $closed = false;
    public bool $connected = true;

    public function __construct(
        public array $replies = [],
        public bool $failNext = false,
        public bool $failOnPipeline = false,
        public ?int $failAfter = null,
        public bool $failConnect = false,
        public bool $failSent = true,
        public bool $failLost = false,
    ) {}

    public function command(string $name, mixed ...$args): mixed
    {
        $this->wire('command', [strtoupper($name), ...$args]);
        return array_shift($this->replies);
    }

    public function send(string $name, mixed ...$args): void
    {
        // Like Resp3Client::send(): it only writes, so a failure is a write that did not complete.
        $this->failSent = false;
        $this->wire('send', [strtoupper($name), ...$args]);
    }

    public function pipeline(array $commands): array
    {
        $this->wire('pipeline', $commands);
        if ($this->failOnPipeline) {
            $this->connected = false;
            throw new ConnectionException('simulated read failure after the pipeline went out', requestSent: true);
        }
        return array_map(fn () => array_shift($this->replies), $commands);
    }

    public function capabilities(): ServerCapabilities
    {
        $this->connect();
        return ServerCapabilities::fromHello(['server' => 'valkey', 'version' => '9.1.2', 'id' => 1, 'mode' => 'standalone']);
    }

    public function readNext(): mixed { return array_shift($this->replies); }
    public function close(): void { $this->closed = true; $this->connected = false; }
    public function isConnected(): bool { return $this->connected && !$this->failConnect; }

    private function connect(): void
    {
        if ($this->failConnect) {
            throw new ConnectionException('simulated connect failure');
        }
    }

    private function wire(string $kind, array $payload): void
    {
        $this->connect();
        $this->calls[] = [$kind, $payload];
        $fail = $this->failNext || ($this->failAfter !== null && count($this->calls) > $this->failAfter);
        if ($fail) {
            $this->failNext = false;
            $this->failAfter = null;
            $this->connected = false;
            throw new ConnectionException('simulated socket failure', requestSent: $this->failSent, sessionLost: $this->failLost);
        }
    }
}
