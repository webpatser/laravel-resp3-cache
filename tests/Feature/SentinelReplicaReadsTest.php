<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Orchestra\Testbench\TestCase;
use Resp3\Laravel\Client\Resp3Client;
use Resp3\Laravel\Resp3ServiceProvider;

/**
 * End-to-end Sentinel replica-reads test against the local docker compose
 * topology (1 master 6500, 2 replicas 6501-6502, 3 sentinels 26500-26502,
 * service name 'mymaster'). Skips if no sentinel reachable.
 *
 * The "did the read actually land on a replica?" assertion counts GETs per
 * node with CONFIG RESETSTAT and INFO commandstats (exact, no timing).
 */
final class SentinelReplicaReadsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [Resp3ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.redis', [
            'client' => 'resp3',
            'options' => [
                'replication' => 'sentinel',
                'service'     => 'mymaster',
                'timeout'     => 2.0,
                'sentinel_timeout' => 1.0,
                'sentinel_read_replicas' => true,
            ],
            'default' => [
                ['host' => '127.0.0.1', 'port' => 26500],
                ['host' => '127.0.0.1', 'port' => 26501],
                ['host' => '127.0.0.1', 'port' => 26502],
            ],
        ]);
        $app['config']->set('cache.default', 'redis');
        $app['config']->set('cache.stores.redis', [
            'driver' => 'resp3',
            'prefix' => 'r3rep:',
            'connection' => 'default',
        ]);
    }

    protected function setUp(): void
    {
        if (!extension_loaded('resp3')) {
            $this->markTestSkipped('ext-resp3 is not loaded');
        }
        if (!@fsockopen('127.0.0.1', 26500, $_, $_, 0.5)) {
            $this->markTestSkipped('No sentinel reachable on 127.0.0.1:26500 (run make sentinel-up)');
        }
        parent::setUp();
        Cache::flush();
    }

    public function test_writes_go_to_master_and_reads_eventually_see_them(): void
    {
        Cache::put('hello', 'world', 60);
        // Replication lag on a local docker compose is sub-millisecond but
        // not zero; give it a moment so the replica catches up.
        usleep(50_000);
        $this->assertSame('world', Cache::get('hello'));
    }

    public function test_many_round_trip_via_replica(): void
    {
        Cache::put('a', '1', 60);
        Cache::put('b', '2', 60);
        Cache::put('c', '3', 60);
        usleep(50_000);

        $this->assertSame(['a' => '1', 'b' => '2', 'c' => '3'], Cache::many(['a', 'b', 'c']));
    }

    /**
     * Contract (Resp3SentinelConnection::command): with sentinel_read_replicas
     * on and healthy replicas, every read-only command goes to a randomly
     * picked replica; the master only sees reads when the pool has no usable
     * replica. So all GETs land on the replicas together and none on the
     * master. The split between the two replicas is random and not asserted.
     *
     * Measured with per-node command statistics (CONFIG RESETSTAT, then
     * INFO commandstats), which are exact and need no timing.
     */
    public function test_replica_actually_serves_reads(): void
    {
        $reads = 20;

        Cache::put('rep-read', 'present', 60);
        // Block until both replicas acknowledged the write (bounded at 2 s),
        // so the replica reads below see the value. WAIT is a write-path
        // command and runs on the master socket that issued the SET.
        $acked = Redis::connection()->command('WAIT', [2, 2000]);
        $this->assertSame(2, $acked, 'Both replicas must acknowledge the write');

        $nodes = $this->nodeClients();
        try {
            $roles = [];
            foreach ($nodes as $port => $client) {
                $role = $client->command('ROLE');
                $this->assertIsArray($role, "ROLE failed on $port");
                $roles[$port] = (string) $role[0];
                $this->assertNotInstanceOf(
                    \Resp3\RedisException::class,
                    $client->command('CONFIG', 'RESETSTAT'),
                    "CONFIG RESETSTAT failed on $port",
                );
            }
            $masters  = array_keys($roles, 'master', true);
            $replicas = array_keys($roles, 'slave', true);
            $this->assertCount(1, $masters, 'Expected exactly one master among 6500-6502');
            $this->assertCount(2, $replicas, 'Expected two replicas among 6500-6502');

            for ($i = 0; $i < $reads; $i++) {
                $this->assertSame('present', Cache::get('rep-read'));
            }

            $calls = [];
            foreach ($nodes as $port => $client) {
                $calls[$port] = $this->getCalls($client);
            }

            $this->assertSame(0, $calls[$masters[0]], 'Master served GETs: ' . json_encode($calls));
            $this->assertSame(
                $reads,
                $calls[$replicas[0]] + $calls[$replicas[1]],
                'Replicas together must serve every GET: ' . json_encode($calls),
            );
        } finally {
            foreach ($nodes as $client) {
                $client->close();
            }
        }
    }

    /** @return array<int, Resp3Client> Direct clients to 6500-6502, keyed by port. */
    private function nodeClients(): array
    {
        $clients = [];
        foreach ([6500, 6501, 6502] as $port) {
            $clients[$port] = new Resp3Client(host: '127.0.0.1', port: $port, timeout: 2.0);
        }
        return $clients;
    }

    /** cmdstat_get:calls=N from INFO commandstats; 0 when GET never ran since the reset. */
    private function getCalls(Resp3Client $client): int
    {
        $info = $client->command('INFO', 'commandstats');
        if ($info instanceof \Resp3\VerbatimString) {
            $info = $info->value;
        }
        $this->assertIsString($info, 'INFO commandstats did not return a string');

        return preg_match('/^cmdstat_get:calls=(\d+)/m', $info, $m) === 1 ? (int) $m[1] : 0;
    }

    public function test_replica_outage_falls_back_to_master(): void
    {
        Cache::put('fb', 'master-served', 60);
        usleep(50_000);

        // Kill both replicas. Reads should silently fall back to master.
        exec('docker compose -f tests/cluster/sentinel-compose.yml kill valkey-replica-1 valkey-replica-2 2>/dev/null');

        try {
            $this->assertSame('master-served', Cache::get('fb'));
        } finally {
            exec('docker compose -f tests/cluster/sentinel-compose.yml start valkey-replica-1 valkey-replica-2 2>/dev/null');
        }
    }
}
