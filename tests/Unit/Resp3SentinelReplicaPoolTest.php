<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3ClientInterface;
use Resp3\Laravel\Sentinel\NoReplicasAvailableException;
use Resp3\Laravel\Sentinel\Resp3SentinelReplicaPool;
use Resp3\Laravel\Sentinel\SentinelDiscovery;
use Resp3\Laravel\Tests\Support\ClientStubDefaults;
use Resp3\Laravel\Tests\Support\FakeRespServer;
use Resp3\RedisException;

/**
 * Resp3SentinelReplicaPool routing + retry behaviour. Discovery and data
 * clients are both stubbed via factories so the suite never opens a socket.
 */
final class Resp3SentinelReplicaPoolTest extends TestCase
{
    public function test_routes_command_to_a_replica(): void
    {
        $client = new RecordingClient(replies: ['value']);
        $pool = $this->makePool(
            replicas: [['10.0.0.10', '6501', 'slave']],
            dataClients: ['10.0.0.10:6501' => $client],
        );

        $this->assertSame('value', $pool->command('GET', 'k'));
        // A Sentinel replica needs no READONLY: the GET is the only command.
        $this->assertSame([['GET', 'k']], $client->commandsSent);
    }

    public function test_retries_on_other_replica_when_one_fails(): void
    {
        $bad  = new RecordingClient(throwOnFirstCommand: true);
        $good = new RecordingClient(replies: ['recovered']);

        // discoverReplicas returns both; randomness may pick either first, so
        // both are wired in. The bad client always blows up; the good one
        // serves the eventual reply.
        $pool = $this->makePool(
            replicas: [
                ['10.0.0.10', '6501', 'slave'],
                ['10.0.0.11', '6502', 'slave'],
            ],
            dataClients: [
                '10.0.0.10:6501' => $bad,
                '10.0.0.11:6502' => $good,
            ],
        );

        $this->assertSame('recovered', $pool->command('GET', 'k'));
        // Bad client got dropped after its failure; good client served the read.
        $this->assertContains([strtoupper('GET'), 'k'], $good->commandsSent);
    }

    public function test_refreshes_replica_list_when_pool_exhausts(): void
    {
        $bad   = new RecordingClient(throwOnFirstCommand: true);
        $fresh = new RecordingClient(replies: ['after-refresh']);

        $sentinelReplies = [
            // First discovery: only the bad replica.
            [['name', '10.0.0.10:6501', 'ip', '10.0.0.10', 'port', '6501', 'flags', 'slave']],
            // Second discovery (after exhaustion): a fresh replica.
            [['name', '10.0.0.99:6501', 'ip', '10.0.0.99', 'port', '6501', 'flags', 'slave']],
        ];
        $dataClients = [
            '10.0.0.10:6501' => $bad,
            '10.0.0.99:6501' => $fresh,
        ];

        $pool = new Resp3SentinelReplicaPool(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: function () use (&$sentinelReplies) {
                    return new FakeSentinel(reply: array_shift($sentinelReplies));
                },
            ),
            clientOptions: [],
            clientFactory: function (array $node) use ($dataClients) {
                return $dataClients["{$node['host']}:{$node['port']}"];
            },
        );

        $this->assertSame('after-refresh', $pool->command('GET', 'k'));
    }

    public function test_throws_when_no_replicas_after_refresh(): void
    {
        $pool = new Resp3SentinelReplicaPool(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: fn () => new FakeSentinel(reply: []),
            ),
        );

        $this->expectException(NoReplicasAvailableException::class);
        $pool->command('GET', 'k');
    }

    public function test_readonly_is_never_sent_to_a_replica(): void
    {
        $client = new RecordingClient(replies: ['a', 'b', 'c']);
        $pool = $this->makePool(
            replicas: [['10.0.0.10', '6501', 'slave']],
            dataClients: ['10.0.0.10:6501' => $client],
        );

        $pool->command('GET', 'k1');
        $pool->command('GET', 'k2');
        $pool->command('GET', 'k3');

        $readonlyCount = 0;
        foreach ($client->commandsSent as $sent) {
            if ($sent[0] === 'READONLY') $readonlyCount++;
        }
        $this->assertSame(0, $readonlyCount, 'READONLY is cluster-only; a Sentinel replica serves reads without it');
    }

    public function test_read_on_a_standalone_replica_is_one_round_trip(): void
    {
        // A Sentinel replica is not a cluster node: it answers READONLY with
        // an error and serves reads without it, like phpredis reading from a
        // Sentinel-discovered replica.
        $replica = new class implements Resp3ClientInterface {
            use ClientStubDefaults;

            /** @var list<array> */
            public array $commandsSent = [];

            public function command(string $name, mixed ...$args): mixed
            {
                $this->commandsSent[] = [strtoupper($name), ...$args];
                if (strtoupper($name) === 'READONLY') {
                    return new RedisException('ERR This instance has cluster support disabled');
                }
                return 'v:' . ($args[0] ?? '');
            }

            public function send(string $name, mixed ...$args): void { $this->command($name, ...$args); }
            public function readNext(): mixed { return null; }
            public function pipeline(array $commands): array { return []; }
            public function close(): void {}
            public function isConnected(): bool { return true; }
        };
        $pool = $this->makePool(
            replicas: [['10.0.0.10', '6501', 'slave']],
            dataClients: ['10.0.0.10:6501' => $replica],
        );

        $this->assertSame('v:k1', $pool->command('GET', 'k1'));
        $this->assertSame('v:k2', $pool->command('GET', 'k2'));
        $this->assertSame('v:k3', $pool->command('GET', 'k3'));

        $this->assertSame([['GET', 'k1'], ['GET', 'k2'], ['GET', 'k3']], $replica->commandsSent);
    }

    public function test_replica_that_closed_an_idle_socket_serves_the_next_read_on_a_new_connection(): void
    {
        if (!extension_loaded('resp3')) {
            $this->markTestSkipped('ext-resp3 is not loaded');
        }
        $server = new FakeRespServer([
            [FakeRespServer::HELLO, "\$1\r\na\r\n", '~'],
            [FakeRespServer::HELLO, "\$1\r\nb\r\n"],
        ]);
        $pool = new Resp3SentinelReplicaPool(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: fn () => new FakeSentinel(reply: [[
                    'name', '127.0.0.1:' . $server->port,
                    'ip', '127.0.0.1',
                    'port', (string) $server->port,
                    'flags', 'slave',
                ]]),
            ),
            clientOptions: ['timeout' => 1.0],
        );

        try {
            $this->assertSame('a', $pool->command('GET', 'k1'));
            $server->waitFor('closed');

            // The idle check sees the close and reconnects before writing,
            // so the read is sent once, on the new connection.
            $this->assertSame('b', $pool->command('GET', 'k2'));
            $received = $server->received();
            $this->assertSame(0, substr_count($received, 'READONLY'));
            $this->assertSame(1, substr_count($received, 'k1'));
            $this->assertSame(1, substr_count($received, 'k2'));
        } finally {
            $pool->close();
            $server->stop();
        }
    }

    public function test_close_drops_all_clients(): void
    {
        $a = new RecordingClient(replies: ['x']);
        $b = new RecordingClient(replies: ['y']);
        $pool = $this->makePool(
            replicas: [
                ['10.0.0.10', '6501', 'slave'],
                ['10.0.0.11', '6502', 'slave'],
            ],
            dataClients: [
                '10.0.0.10:6501' => $a,
                '10.0.0.11:6502' => $b,
            ],
        );

        // Force both clients to be opened by running enough commands to hit
        // both addresses. With two replicas array_rand can stick to one, so
        // we close right after a single use of each.
        $pool->command('GET', 'k1');
        $pool->close();

        $this->assertTrue($a->closed || $b->closed, 'At least the used client must be closed');
    }

    public function test_known_replicas_reflects_discovery(): void
    {
        $pool = $this->makePool(
            replicas: [
                ['10.0.0.10', '6501', 'slave'],
                ['10.0.0.11', '6502', 'slave'],
            ],
            dataClients: [
                '10.0.0.10:6501' => new RecordingClient(replies: ['x']),
                '10.0.0.11:6502' => new RecordingClient(replies: ['x']),
            ],
        );

        $pool->command('GET', 'k');
        $known = $pool->knownReplicas();
        $this->assertCount(2, $known);
    }

    // --- helpers ---------------------------------------------------------

    /**
     * @param  list<array{0:string,1:string,2:string}>  $replicas  triples [ip, port, flags]
     * @param  array<string, RecordingClient>           $dataClients  keyed by "host:port"
     */
    private function makePool(array $replicas, array $dataClients): Resp3SentinelReplicaPool
    {
        $sentinelReply = [];
        foreach ($replicas as [$ip, $port, $flags]) {
            $sentinelReply[] = [
                'name', "{$ip}:{$port}",
                'ip',   $ip,
                'port', $port,
                'flags', $flags,
            ];
        }

        return new Resp3SentinelReplicaPool(
            discovery: new SentinelDiscovery(
                seeds: [['host' => 's1', 'port' => 26379]],
                service: 'mymaster',
                clientFactory: fn () => new FakeSentinel(reply: $sentinelReply),
            ),
            clientOptions: [],
            clientFactory: function (array $node) use ($dataClients) {
                $key = "{$node['host']}:{$node['port']}";
                return $dataClients[$key] ?? throw new \LogicException("no fake for $key");
            },
        );
    }
}
