<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use Illuminate\Contracts\Redis\Factory;
use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Cache\Resp3Store;
use Resp3\Laravel\Client\ServerCapabilities;
use Resp3\Laravel\Cluster\CRC16;
use Resp3\Laravel\Cluster\Resp3ClusterRouter;
use Resp3\Laravel\Connections\Resp3ClusterConnection;
use Resp3\Laravel\Tests\Support\FakeRespServer;
use ReflectionClass;

/**
 * many() and putMany() on a cluster connection must never send a
 * multi-key command whose keys hash to different slots. many() runs against
 * scripted fake nodes; the putMany() tests use a stub connection that
 * records commands, with no server involved.
 */
final class Resp3StoreClusterGroupingTest extends TestCase
{
    /** @var list<FakeRespServer> */
    private array $servers = [];

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            $server->stop();
        }
        $this->servers = [];
    }

    public function test_fixture_keys_hash_as_expected(): void
    {
        $this->assertNotSame(CRC16::slot('a'), CRC16::slot('b'));
        $this->assertSame(CRC16::slot('{t}x'), CRC16::slot('{t}y'));
    }

    public function test_many_sends_one_pipelined_batch_per_node(): void
    {
        $this->assertCount(4, array_unique(array_map(CRC16::slot(...), ['a', '{t}x', 'b', 'missing'])));

        // Each node answers exactly one request after HELLO, with the replies
        // to all of its slots. A further request is read but never logged, so
        // finding every MGET of a node in received() means the node got them
        // in one round trip (one MGET per slot, all in one pipeline).
        $nodeA = $this->server([[FakeRespServer::HELLO, self::mgetReply('s:1:"A";') . self::mgetReply('s:2:"TX";', 's:2:"TY";')]]);
        $nodeB = $this->server([[FakeRespServer::HELLO, self::mgetReply('s:1:"B";') . self::mgetReply(null)]]);
        $a = "127.0.0.1:{$nodeA->port}";
        $b = "127.0.0.1:{$nodeB->port}";

        $router = new Resp3ClusterRouter([['host' => '127.0.0.1', 'port' => 1]], timeout: 0.3, maxRetries: 3);
        $this->seedOwners($router, $a, ['b' => $b, 'missing' => $b]);
        $store = $this->store(new Resp3ClusterConnection($router));

        $result = $store->many(['a', '{t}x', 'b', '{t}y', 'missing']);

        $this->assertSame(['a', '{t}x', 'b', '{t}y', 'missing'], array_keys($result), 'caller order is kept');
        $this->assertSame('A', $result['a']);
        $this->assertSame('B', $result['b']);
        $this->assertSame('TX', $result['{t}x']);
        $this->assertSame('TY', $result['{t}y']);
        $this->assertNull($result['missing']);

        $this->assertSame(2, substr_count($nodeA->received(), "\r\nMGET\r\n"), 'both slots of node A in one round trip');
        $this->assertSame(2, substr_count($nodeB->received(), "\r\nMGET\r\n"), 'both slots of node B in one round trip');
        $this->assertStringContainsString("MGET\r\n\$4\r\n{t}x\r\n\$4\r\n{t}y\r\n", $nodeA->received(), 'one MGET for the {t} slot');
        $this->assertStringContainsString("MGET\r\n\$7\r\nmissing\r\n", $nodeB->received());
    }

    public function test_many_with_no_keys_sends_nothing(): void
    {
        $conn = $this->connection([]);

        $this->assertSame([], $this->store($conn)->many([]));
        $this->assertSame([], $conn->log);
    }

    public function test_put_many_same_slot_uses_a_single_msetex(): void
    {
        $conn = $this->connection([], 'valkey', '9.1.2');

        $this->assertTrue($this->store($conn)->putMany(['{t}x' => 'one', '{t}y' => 'two'], 60));

        $this->assertCount(1, $conn->log);
        [$name, $args] = $conn->log[0];
        $this->assertSame('MSETEX', $name);
        $this->assertSame('2', $args[0]);
        $this->assertSame(['{t}x', '{t}y'], [$args[1], $args[3]]);
        $this->assertSame(['EX', '60'], array_slice($args, -2));
    }

    public function test_put_many_across_slots_falls_back_to_one_setex_per_key(): void
    {
        $conn = $this->connection([], 'valkey', '9.1.2');

        $this->assertTrue($this->store($conn)->putMany(['a' => 1, 'b' => 2, 'c' => 3], 60));

        $this->assertSame([], $this->commandsNamed($conn, 'MSETEX'));
        $setex = $this->commandsNamed($conn, 'SETEX');
        $this->assertCount(3, $setex);
        $this->assertSame(['a', 'b', 'c'], array_map(fn ($a) => $a[0], $setex));
        $this->assertSame(['60', '60', '60'], array_map(fn ($a) => $a[1], $setex));
    }

    public function test_put_many_without_msetex_support_sets_each_key(): void
    {
        $conn = $this->connection([], 'redis', '8.4.3');

        $this->assertTrue($this->store($conn)->putMany(['{t}x' => 'one', '{t}y' => 'two'], 30));

        $this->assertSame([], $this->commandsNamed($conn, 'MSETEX'));
        $this->assertCount(2, $this->commandsNamed($conn, 'SETEX'));
    }

    private function store(Resp3ClusterConnection $conn): Resp3Store
    {
        $factory = new class($conn) implements Factory {
            public function __construct(private readonly Resp3ClusterConnection $conn) {}

            public function connection($name = null)
            {
                return $this->conn;
            }
        };

        return new Resp3Store($factory, '', 'default');
    }

    /** @param array<string, string> $data raw stored values by key */
    private function connection(array $data, string $server = 'valkey', string $version = '9.1.2'): Resp3ClusterConnection
    {
        $router = new Resp3ClusterRouter([['host' => '127.0.0.1', 'port' => 7100]]);
        $caps = ServerCapabilities::fromHello(['server' => $server, 'version' => $version, 'mode' => 'cluster']);

        return new class($router, $caps, $data) extends Resp3ClusterConnection {
            /** @var list<array{string, list<string>}> */
            public array $log = [];

            /** @param array<string, string> $data */
            public function __construct(Resp3ClusterRouter $router, private readonly ServerCapabilities $caps, private readonly array $data)
            {
                parent::__construct($router);
            }

            public function capabilities(): ServerCapabilities
            {
                return $this->caps;
            }

            public function command($method, array $parameters = [])
            {
                $name = strtoupper($method);
                $args = array_map('strval', array_is_list($parameters) ? $parameters : array_values($parameters));
                $this->log[] = [$name, $args];

                return match ($name) {
                    'MGET' => array_map(fn (string $key) => $this->data[$key] ?? null, $args),
                    'MSETEX' => 1,
                    default => 'OK',
                };
            }
        };
    }

    /** @param list<list<string>> $script */
    private function server(array $script): FakeRespServer
    {
        return $this->servers[] = new FakeRespServer($script);
    }

    /** @param array<string, string> $owners key => "host:port"; every other slot belongs to $default */
    private function seedOwners(Resp3ClusterRouter $router, string $default, array $owners): void
    {
        $masters = array_fill(0, 16384, $default);
        foreach ($owners as $key => $addr) {
            $masters[CRC16::slot((string) $key)] = $addr;
        }
        $reflection = new ReflectionClass($router);
        $reflection->getProperty('masters')->setValue($router, $masters);
        $reflection->getProperty('topologyLoaded')->setValue($router, true);
    }

    /** MGET reply: an array of bulk strings, RESP3 null for a missing key. */
    private static function mgetReply(?string ...$values): string
    {
        $out = '*' . count($values) . "\r\n";
        foreach ($values as $value) {
            $out .= $value === null ? "_\r\n" : '$' . strlen($value) . "\r\n{$value}\r\n";
        }
        return $out;
    }

    /** @return list<list<string>> argument lists of every recorded command with this name */
    private function commandsNamed(Resp3ClusterConnection $conn, string $name): array
    {
        return array_values(array_map(
            fn (array $entry) => $entry[1],
            array_filter($conn->log, fn (array $entry) => $entry[0] === $name),
        ));
    }
}
