<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3Client;
use Resp3\Laravel\Cluster\CRC16;
use Resp3\Laravel\Cluster\Resp3ClusterRouter;
use Resp3\Laravel\Tests\Support\FakeRespServer;
use Resp3\RedisException;
use ReflectionClass;

/**
 * Cluster router behaviour on a lost connection, driven through scripted
 * fake servers. The slot map is seeded via reflection; topology reloads go
 * to a fake seed that answers CLUSTER SHARDS.
 */
final class Resp3ClusterRouterTest extends TestCase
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

    /** @return array<string, array{list<string>}> */
    public static function postWriteFailures(): array
    {
        return [
            'read timeout' => [[FakeRespServer::HELLO, ':']],
            'connection dropped mid reply' => [[FakeRespServer::HELLO, ':', '~']],
        ];
    }

    /** @param list<string> $nodeScript */
    #[DataProvider('postWriteFailures')]
    public function test_write_command_is_not_resent_after_the_request_went_out(array $nodeScript): void
    {
        $owner = $this->server([[FakeRespServer::HELLO, ":7\r\n"]]);
        $seed  = $this->server([[FakeRespServer::HELLO, self::shards("127.0.0.1:{$owner->port}")]]);
        $node  = $this->server([$nodeScript]);

        $router = $this->router($seed);
        $this->seedMasters($router, "127.0.0.1:{$node->port}");

        try {
            $router->command('INCR', 'counter');
            $this->fail('Expected a ConnectionException');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->requestSent);
        }

        $this->assertSame(1, substr_count($node->received(), "\r\nINCR\r\n"));
        $this->assertSame('', $owner->received(), 'INCR must not be resent to another node');
        $this->assertArrayNotHasKey("127.0.0.1:{$node->port}", $this->prop($router, 'nodes'));
    }

    public function test_read_only_command_is_retried_after_a_read_timeout(): void
    {
        $owner = $this->server([[FakeRespServer::HELLO, "\$1\r\nv\r\n"]]);
        $seed  = $this->server([[FakeRespServer::HELLO, self::shards("127.0.0.1:{$owner->port}")]]);
        $node  = $this->server([[FakeRespServer::HELLO, ':']]);

        $router = $this->router($seed);
        $this->seedMasters($router, "127.0.0.1:{$node->port}");

        $this->assertSame('v', $router->command('GET', 'k'));
    }

    public function test_write_command_is_retried_when_the_connect_failed(): void
    {
        $owner = $this->server([[FakeRespServer::HELLO, ":7\r\n"]]);
        $seed  = $this->server([[FakeRespServer::HELLO, self::shards("127.0.0.1:{$owner->port}")]]);
        $dead  = $this->server([]);
        $dead->stop();

        $router = $this->router($seed);
        $this->seedMasters($router, "127.0.0.1:{$dead->port}");

        $this->assertSame(7, $router->command('INCR', 'counter'));
    }

    public function test_readonly_is_sent_again_after_a_replica_node_was_dropped(): void
    {
        $replica = $this->server([
            [FakeRespServer::HELLO, "+OK\r\n", '~'],
            [FakeRespServer::HELLO, "+OK\r\n", "\$1\r\nw\r\n"],
        ]);
        $replicaAddr = "127.0.0.1:{$replica->port}";
        $master = $this->server([[FakeRespServer::HELLO, "\$1\r\nv\r\n"]]);
        $masterAddr = "127.0.0.1:{$master->port}";
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($masterAddr, [$replicaAddr])]]);

        $router = $this->router($seed, readReplicas: true);
        $this->seedMasters($router, $masterAddr, [$replicaAddr]);

        // The retry of the failed read goes to the master; the next read
        // reconnects to the replica.
        $this->assertSame('v', $router->command('GET', 'k'));
        $this->assertSame('w', $router->command('GET', 'k'));
        $this->assertSame(2, substr_count($replica->received(), "\r\nREADONLY\r\n"));
    }

    public function test_read_is_retried_on_the_master_when_the_replica_connect_fails(): void
    {
        $dead = $this->server([]);
        $dead->stop();
        $deadAddr = "127.0.0.1:{$dead->port}";
        $master = $this->server([[FakeRespServer::HELLO, "\$1\r\nv\r\n"]]);
        $masterAddr = "127.0.0.1:{$master->port}";
        // A stale topology still lists the dead replica as online.
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($masterAddr, [$deadAddr])]]);

        $router = $this->router($seed, readReplicas: true);
        $this->seedMasters($router, $masterAddr, [$deadAddr]);

        $this->assertSame('v', $router->command('GET', 'k'));
        $this->assertStringNotContainsString('READONLY', $master->received());
    }

    public function test_read_is_retried_on_the_master_when_a_dropped_replica_does_not_reconnect(): void
    {
        $replica = $this->server([[FakeRespServer::HELLO, "+OK\r\n", "\$1\r\na\r\n"]]);
        $replicaAddr = "127.0.0.1:{$replica->port}";
        $master = $this->server([[FakeRespServer::HELLO, "\$1\r\nb\r\n"]]);
        $masterAddr = "127.0.0.1:{$master->port}";
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($masterAddr, [$replicaAddr])]]);

        $router = $this->router($seed, readReplicas: true);
        $this->seedMasters($router, $masterAddr, [$replicaAddr]);

        $this->assertSame('a', $router->command('GET', 'k'));

        // The replica goes down; the client reconnects lazily, so the next
        // read resends READONLY on a connect that fails.
        $replica->stop();
        $this->prop($router, 'nodes')[$replicaAddr]->close();

        $this->assertSame('b', $router->command('GET', 'k'));
    }

    public function test_read_moves_to_another_replica_when_one_replica_is_down(): void
    {
        $dead = $this->server([]);
        $dead->stop();
        $deadAddr = "127.0.0.1:{$dead->port}";
        $live = $this->server([[FakeRespServer::HELLO, "+OK\r\n", "\$1\r\nv\r\n"]]);
        $liveAddr = "127.0.0.1:{$live->port}";
        $master = $this->server([]);
        $masterAddr = "127.0.0.1:{$master->port}";
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($masterAddr, [$deadAddr, $liveAddr])]]);

        $router = $this->router($seed, readReplicas: true);
        $this->seedMasters($router, $masterAddr, [$deadAddr, $liveAddr]);

        $this->assertSame('v', $router->command('GET', 'k'));
        $this->assertSame('', $master->received(), 'the live replica serves the read');
    }

    public function test_readonly_is_sent_again_after_a_replica_socket_reconnects(): void
    {
        $replica = $this->server([
            [FakeRespServer::HELLO, "+OK\r\n", "\$1\r\na\r\n"],
            [FakeRespServer::HELLO, "+OK\r\n", "\$1\r\nb\r\n"],
        ]);
        $replicaAddr = "127.0.0.1:{$replica->port}";
        $seed = $this->server([]);

        $router = $this->router($seed, readReplicas: true);
        $this->seedMasters($router, '127.0.0.1:1', [$replicaAddr]);

        $this->assertSame('a', $router->command('GET', 'k'));

        // The client lost its socket on its own; it reconnects lazily.
        $this->prop($router, 'nodes')[$replicaAddr]->close();

        $this->assertSame('b', $router->command('GET', 'k'));
        $this->assertSame(2, substr_count($replica->received(), "\r\nREADONLY\r\n"));
    }

    public function test_moved_sends_the_retry_to_the_new_owner_for_a_command_without_known_keys(): void
    {
        $owner = $this->server([[FakeRespServer::HELLO, ":1\r\n"]]);
        $moved = "-MOVED 866 127.0.0.1:{$owner->port}\r\n";
        $stale = $this->server([[FakeRespServer::HELLO, $moved, $moved, $moved]]);
        $seed  = $this->server([]);

        $router = $this->router($seed);
        $this->seedMasters($router, "127.0.0.1:{$stale->port}");

        // HSETNX is not in the key whitelist, so it is first routed as keyless.
        $this->assertSame(1, $router->command('HSETNX', 'h', 'f', 'v'));
        $this->assertSame(1, substr_count($stale->received(), "\r\nHSETNX\r\n"));
        $this->assertSame(1, substr_count($owner->received(), "\r\nHSETNX\r\n"));
    }

    public function test_moved_from_a_replica_sends_the_retry_to_the_new_master(): void
    {
        $owner   = $this->server([[FakeRespServer::HELLO, "\$1\r\nv\r\n"]]);
        $moved   = '-MOVED ' . CRC16::slot('k') . " 127.0.0.1:{$owner->port}\r\n";
        $replica = $this->server([[FakeRespServer::HELLO, "+OK\r\n", $moved, $moved, $moved]]);
        $seed    = $this->server([]);

        $router = $this->router($seed, readReplicas: true);
        $this->seedMasters($router, '127.0.0.1:1', ["127.0.0.1:{$replica->port}"]);

        $this->assertSame('v', $router->command('GET', 'k'));
        $this->assertSame(1, substr_count($replica->received(), "\r\nGET\r\n"));
        $this->assertStringNotContainsString('READONLY', $owner->received());
    }

    public function test_lost_watch_refusal_is_not_swallowed_by_a_retry(): void
    {
        $node = $this->server([
            [FakeRespServer::HELLO, "+OK\r\n", '~'],
            [FakeRespServer::HELLO, "+OK\r\n"],
        ]);
        $addr = "127.0.0.1:{$node->port}";
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($addr)]]);

        $router = $this->router($seed);
        $this->seedMasters($router, $addr);

        $this->assertSame('OK', $router->command('WATCH', 'k'));
        $node->waitFor('closed');
        // A push drain (client-side caching does one) sees the close.
        $this->prop($router, 'nodes')[$addr]->drainPushes();

        try {
            $router->command('SET', 'k', 'v');
            $this->fail('SET ran on a new socket without the WATCH');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->sessionLost);
            $this->assertFalse($e->requestSent);
        }
        $this->assertStringNotContainsString('SET', $node->received());
    }

    public function test_read_that_failed_inside_watch_is_not_retried(): void
    {
        $node = $this->server([
            [FakeRespServer::HELLO, "+OK\r\n"],
            [FakeRespServer::HELLO, "\$1\r\nv\r\n"],
        ]);
        $addr = "127.0.0.1:{$node->port}";
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($addr)]]);

        $router = $this->router($seed);
        $this->seedMasters($router, $addr);

        $this->assertSame('OK', $router->command('WATCH', 'k'));
        try {
            $router->command('GET', 'k'); // read timeout
            $this->fail('GET was retried on a socket without the WATCH');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->sessionLost);
        }
        // The unanswered GET is not logged; a retry would show a second HELLO.
        $this->assertSame(1, substr_count($node->received(), "\r\nHELLO\r\n"), 'no second connection for a retry');
    }

    public function test_connect_hook_failure_on_reconnect_lets_a_write_be_retried(): void
    {
        $node = $this->server([
            [FakeRespServer::HELLO],             // CLIENT TRACKING times out
            [FakeRespServer::HELLO, ":1\r\n"],
        ]);
        $addr = "127.0.0.1:{$node->port}";
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($addr)]]);

        $router = $this->router($seed);
        $this->seedMasters($router, $addr);
        $hooked = new Resp3Client(host: '127.0.0.1', port: $node->port, timeout: 0.3);
        $hooked->onConnect(static function (Resp3Client $connected): void {
            $connected->command('CLIENT', 'TRACKING', 'ON');
        });
        (new ReflectionClass($router))->getProperty('nodes')->setValue($router, [$addr => $hooked]);

        $this->assertSame(1, $router->command('INCR', 'counter'));
        $this->assertSame(1, substr_count($node->received(), "\r\nINCR\r\n"));
    }

    public function test_cluster_shards_skips_failed_nodes_and_prefers_the_online_master(): void
    {
        $router = $this->router($this->server([]));
        $this->ingestShards($router, [[
            'slots' => [0, 16383],
            'nodes' => [
                self::shardNode('10.0.0.1', 7000, 'master', 'online'),
                self::shardNode('10.0.0.2', 7000, 'master', 'failed'),
                self::shardNode('10.0.0.3', 7000, 'replica', 'failed'),
                self::shardNode('10.0.0.4', 7000, 'replica', 'loading'),
                self::shardNode('10.0.0.5', 7000, 'replica', 'online'),
            ],
        ]]);

        $this->assertSame('10.0.0.1:7000', $this->prop($router, 'masters')[100]);
        $this->assertSame(['10.0.0.5:7000'], $this->prop($router, 'replicas')[100]);
    }

    public function test_cluster_shards_falls_back_to_a_master_that_is_not_online(): void
    {
        $router = $this->router($this->server([]));
        $this->ingestShards($router, [[
            'slots' => [0, 16383],
            'nodes' => [
                self::shardNode('10.0.0.3', 7000, 'replica', 'failed'),
                self::shardNode('10.0.0.1', 7000, 'master', 'loading'),
            ],
        ]]);

        $this->assertSame('10.0.0.1:7000', $this->prop($router, 'masters')[100]);
        $this->assertArrayNotHasKey(100, $this->prop($router, 'replicas'));
    }

    public function test_cluster_shards_uses_the_tls_port_when_tls_is_on(): void
    {
        $shards = [[
            'slots' => [0, 16383],
            'nodes' => [
                self::shardNode('10.0.0.1', 7000, 'master', 'online', tlsPort: 7100),
                self::shardNode('10.0.0.2', null, 'replica', 'online', tlsPort: 7200),
                self::shardNode('10.0.0.3', 7000, 'replica', 'online'),
            ],
        ]];

        $tls = new Resp3ClusterRouter(seedNodes: [['host' => '127.0.0.1', 'port' => 1]], tls: true);
        $this->ingestShards($tls, $shards);
        $this->assertSame('10.0.0.1:7100', $this->prop($tls, 'masters')[100]);
        $this->assertSame(['10.0.0.2:7200', '10.0.0.3:7000'], $this->prop($tls, 'replicas')[100]);

        $plain = new Resp3ClusterRouter(seedNodes: [['host' => '127.0.0.1', 'port' => 1]]);
        $this->ingestShards($plain, $shards);
        $this->assertSame('10.0.0.1:7000', $this->prop($plain, 'masters')[100]);
    }

    // ------------------------------------------------------------------ MGET across slots

    public function test_mget_across_slots_sends_one_pipeline_per_node(): void
    {
        $this->assertCount(4, array_unique(array_map(CRC16::slot(...), ['a', 'b', 'c', 'd'])));

        // Each node answers exactly one request after HELLO, with the replies
        // to both of its slots. A further request is read but never logged,
        // so both MGETs in received() means one round trip per node.
        $nodeA = $this->server([[FakeRespServer::HELLO, self::mget('va') . self::mget(null)]]);
        $nodeB = $this->server([[FakeRespServer::HELLO, self::mget('vb') . self::mget('vd')]]);
        $a = "127.0.0.1:{$nodeA->port}";
        $b = "127.0.0.1:{$nodeB->port}";

        $router = $this->router($this->server([]));
        $this->seedOwners($router, $a, ['b' => $b, 'd' => $b]);

        $this->assertSame(['va', 'vb', null, 'vd'], $router->mgetAcrossSlots(['a', 'b', 'c', 'd']));
        $this->assertSame(2, substr_count($nodeA->received(), "\r\nMGET\r\n"));
        $this->assertSame(2, substr_count($nodeB->received(), "\r\nMGET\r\n"));
        $this->assertStringContainsString("MGET\r\n\$1\r\na\r\n", $nodeA->received());
        $this->assertStringContainsString("MGET\r\n\$1\r\nc\r\n", $nodeA->received());
    }

    public function test_mget_across_slots_with_no_keys_sends_nothing(): void
    {
        $router = $this->router($this->server([]));

        $this->assertSame([], $router->mgetAcrossSlots([]));
        $this->assertSame([], $this->prop($router, 'nodes'));
    }

    public function test_mget_across_slots_follows_moved_for_that_slot_only(): void
    {
        $owner = $this->server([[FakeRespServer::HELLO, self::mget('vc')]]);
        $moved = '-MOVED ' . CRC16::slot('c') . " 127.0.0.1:{$owner->port}\r\n";
        $stale = $this->server([[FakeRespServer::HELLO, self::mget('va') . $moved]]);

        $router = $this->router($this->server([]));
        $this->seedMasters($router, "127.0.0.1:{$stale->port}");

        $this->assertSame(['va', 'vc'], $router->mgetAcrossSlots(['a', 'c']));
        $this->assertSame(2, substr_count($stale->received(), "\r\nMGET\r\n"), 'the slot of a is not resent');
        $this->assertSame(1, substr_count($owner->received(), "\r\nMGET\r\n"));
        $this->assertStringContainsString("MGET\r\n\$1\r\nc\r\n", $owner->received());
        $this->assertSame("127.0.0.1:{$owner->port}", $this->prop($router, 'masters')[CRC16::slot('c')]);
    }

    public function test_mget_across_slots_follows_ask_without_touching_the_slot_map(): void
    {
        $target = $this->server([[FakeRespServer::HELLO, "+OK\r\n", self::mget('vc')]]);
        $ask    = '-ASK ' . CRC16::slot('c') . " 127.0.0.1:{$target->port}\r\n";
        $node   = $this->server([[FakeRespServer::HELLO, self::mget('va') . $ask]]);
        $addr   = "127.0.0.1:{$node->port}";

        $router = $this->router($this->server([]));
        $this->seedMasters($router, $addr);

        $this->assertSame(['va', 'vc'], $router->mgetAcrossSlots(['a', 'c']));
        $this->assertSame(2, substr_count($node->received(), "\r\nMGET\r\n"));
        $this->assertSame(1, substr_count($target->received(), "\r\nASKING\r\n"));
        $this->assertSame(1, substr_count($target->received(), "\r\nMGET\r\n"));
        $this->assertSame($addr, $this->prop($router, 'masters')[CRC16::slot('c')]);
    }

    public function test_mget_across_slots_retries_the_slots_of_a_node_that_timed_out(): void
    {
        $owner = $this->server([[FakeRespServer::HELLO, self::mget('va'), self::mget('vc')]]);
        $seed  = $this->server([[FakeRespServer::HELLO, self::shards("127.0.0.1:{$owner->port}")]]);
        $node  = $this->server([[FakeRespServer::HELLO, ':']]);

        $router = $this->router($seed);
        $this->seedMasters($router, "127.0.0.1:{$node->port}");

        $this->assertSame(['va', 'vc'], $router->mgetAcrossSlots(['a', 'c']));
        $this->assertSame(2, substr_count($node->received(), "\r\nMGET\r\n"));
        $this->assertSame(1, substr_count($node->received(), "\r\nHELLO\r\n"), 'the timed out node is not asked again');
        $this->assertSame(2, substr_count($owner->received(), "\r\nMGET\r\n"));
    }

    public function test_mget_across_slots_is_not_retried_after_a_lost_watch(): void
    {
        $node = $this->server([
            [FakeRespServer::HELLO, "+OK\r\n"],
            [FakeRespServer::HELLO, self::mget('va') . self::mget('vc')],
        ]);
        $addr = "127.0.0.1:{$node->port}";
        $seed = $this->server([[FakeRespServer::HELLO, self::shards($addr)]]);

        $router = $this->router($seed);
        $this->seedMasters($router, $addr);

        $this->assertSame('OK', $router->command('WATCH', 'k'));
        try {
            $router->mgetAcrossSlots(['a', 'c']); // read timeout
            $this->fail('MGET was retried on a socket without the WATCH');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->sessionLost);
        }
        $this->assertSame(1, substr_count($node->received(), "\r\nHELLO\r\n"), 'no second connection for a retry');
    }

    public function test_mget_across_slots_returns_a_final_error_reply_without_resending(): void
    {
        $node = $this->server([[FakeRespServer::HELLO, self::mget('va') . "-ERR boom\r\n"]]);

        $router = $this->router($this->server([]));
        $this->seedMasters($router, "127.0.0.1:{$node->port}");

        $reply = $router->mgetAcrossSlots(['a', 'c']);
        $this->assertInstanceOf(RedisException::class, $reply);
        $this->assertSame('ERR', $reply->prefix);
        $this->assertSame(2, substr_count($node->received(), "\r\nMGET\r\n"));
    }

    // ------------------------------------------------------------------ helpers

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
    private static function mget(?string ...$values): string
    {
        $out = '*' . count($values) . "\r\n";
        foreach ($values as $value) {
            $out .= $value === null ? "_\r\n" : '$' . strlen($value) . "\r\n{$value}\r\n";
        }
        return $out;
    }

    /** @param list<array<string, mixed>> $shards */
    private function ingestShards(Resp3ClusterRouter $router, array $shards): void
    {
        (new ReflectionClass($router))->getMethod('ingestShards')->invoke($router, $shards);
    }

    /** @return array<string, mixed> One node map of a CLUSTER SHARDS reply. */
    private static function shardNode(string $ip, ?int $port, string $role, string $health, ?int $tlsPort = null): array
    {
        $node = ['id' => md5($ip), 'endpoint' => $ip, 'ip' => $ip];
        if ($port !== null) {
            $node['port'] = $port;
        }
        if ($tlsPort !== null) {
            $node['tls-port'] = $tlsPort;
        }

        return $node + ['role' => $role, 'replication-offset' => 0, 'health' => $health];
    }

    /** @param list<list<string>> $script */
    private function server(array $script): FakeRespServer
    {
        return $this->servers[] = new FakeRespServer($script);
    }

    private function router(FakeRespServer $seed, bool $readReplicas = false): Resp3ClusterRouter
    {
        return new Resp3ClusterRouter(
            seedNodes: [['host' => '127.0.0.1', 'port' => $seed->port]],
            timeout: 0.3,
            readReplicas: $readReplicas,
            maxRetries: 3,
        );
    }

    /** @param list<string> $replicas */
    private function seedMasters(Resp3ClusterRouter $router, string $master, array $replicas = []): void
    {
        $reflection = new ReflectionClass($router);
        $reflection->getProperty('masters')->setValue($router, array_fill(0, 16384, $master));
        if ($replicas !== []) {
            $reflection->getProperty('replicas')->setValue($router, array_fill(0, 16384, $replicas));
        }
        $reflection->getProperty('topologyLoaded')->setValue($router, true);
    }

    private function prop(Resp3ClusterRouter $router, string $name): mixed
    {
        return (new ReflectionClass($router))->getProperty($name)->getValue($router);
    }

    /**
     * CLUSTER SHARDS reply: one shard owning every slot.
     *
     * @param  list<string>  $replicas
     */
    private static function shards(string $master, array $replicas = []): string
    {
        $node = static function (string $addr, string $role): string {
            [$host, $port] = explode(':', $addr);
            return "%3\r\n\$8\r\nendpoint\r\n\$" . strlen($host) . "\r\n{$host}\r\n"
                . "\$4\r\nport\r\n:{$port}\r\n"
                . "\$4\r\nrole\r\n\$" . strlen($role) . "\r\n{$role}\r\n";
        };

        $nodes = $node($master, 'master');
        foreach ($replicas as $replica) {
            $nodes .= $node($replica, 'replica');
        }

        return "*1\r\n%2\r\n\$5\r\nslots\r\n*2\r\n:0\r\n:16383\r\n"
            . '$5' . "\r\nnodes\r\n*" . (1 + count($replicas)) . "\r\n" . $nodes;
    }
}
