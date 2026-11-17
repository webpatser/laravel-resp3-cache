<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3Client;
use Resp3\Laravel\Connections\Resp3SentinelConnection;
use Resp3\Laravel\Connectors\Resp3SentinelConnector;
use Resp3\Laravel\Sentinel\SentinelDiscovery;

/**
 * Drives SentinelDiscovery with an injected client factory so we never
 * touch a real socket.
 */
final class SentinelDiscoveryTest extends TestCase
{
    public function test_first_sentinel_replies_with_master_address(): void
    {
        $discovery = new SentinelDiscovery(
            seeds: [['host' => 's1', 'port' => 26379]],
            service: 'mymaster',
            clientFactory: fn () => new FakeSentinel(reply: ['10.0.0.99', '6500']),
        );

        $this->assertSame(
            ['host' => '10.0.0.99', 'port' => 6500],
            $discovery->discoverMaster(),
        );
    }

    public function test_falls_through_to_next_sentinel_on_connection_error(): void
    {
        $sequence = [
            new FakeSentinel(throwsOnConnect: true),
            new FakeSentinel(reply: ['10.0.0.42', '6500']),
        ];
        $discovery = new SentinelDiscovery(
            seeds: [
                ['host' => 's1', 'port' => 26379],
                ['host' => 's2', 'port' => 26379],
            ],
            service: 'mymaster',
            clientFactory: function () use (&$sequence) {
                return array_shift($sequence) ?? throw new \LogicException('exhausted fakes');
            },
        );

        $this->assertSame(
            ['host' => '10.0.0.42', 'port' => 6500],
            $discovery->discoverMaster(),
        );
    }

    public function test_throws_when_no_seed_responds(): void
    {
        $discovery = new SentinelDiscovery(
            seeds: [
                ['host' => 's1', 'port' => 26379],
                ['host' => 's2', 'port' => 26379],
            ],
            service: 'mymaster',
            clientFactory: fn () => new FakeSentinel(throwsOnConnect: true),
        );

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessageMatches("/Could not discover master 'mymaster'/");

        $discovery->discoverMaster();
    }

    public function test_empty_seeds_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SentinelDiscovery(seeds: [], service: 'mymaster');
    }

    public function test_empty_service_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SentinelDiscovery(seeds: [['host' => 's', 'port' => 26379]], service: '');
    }

    public function test_unexpected_reply_shape_falls_through(): void
    {
        $sequence = [
            new FakeSentinel(reply: ['only-one-element']),       // bad shape
            new FakeSentinel(reply: ['10.0.0.7', '6500']),       // good
        ];
        $discovery = new SentinelDiscovery(
            seeds: [
                ['host' => 's1', 'port' => 26379],
                ['host' => 's2', 'port' => 26379],
            ],
            service: 'mymaster',
            clientFactory: function () use (&$sequence) {
                return array_shift($sequence);
            },
        );

        $this->assertSame(
            ['host' => '10.0.0.7', 'port' => 6500],
            $discovery->discoverMaster(),
        );
    }

    public function test_sentinel_link_defaults_to_plaintext_without_username(): void
    {
        $connection = (new Resp3SentinelConnector())->connect(
            [['host' => 's1', 'port' => 26379]],
            ['service' => 'mymaster', 'scheme' => 'tls', 'username' => 'app', 'sentinel_password' => 'sp'],
        );

        $client = $this->sentinelClientOf($connection);

        $this->assertFalse($this->prop($client, 'tls'));
        $this->assertNull($this->prop($client, 'username'));
        $this->assertSame('sp', $this->prop($client, 'password'));
        $this->assertSame([], $this->prop($client, 'tlsOptions'));
    }

    public function test_sentinel_scheme_tls_username_and_ssl_reach_the_sentinel_client(): void
    {
        $ssl = ['verify_peer' => true, 'peer_name' => 'sentinel.internal', 'cafile' => '/etc/ca.pem'];

        $connection = (new Resp3SentinelConnector())->connect(
            [['host' => 's1', 'port' => 26380]],
            [
                'service'           => 'mymaster',
                'sentinel_scheme'   => 'tls',
                'sentinel_username' => 'sentinel-user',
                'sentinel_password' => 'sp',
                'sentinel_ssl'      => $ssl,
            ],
        );

        $client = $this->sentinelClientOf($connection);

        $this->assertTrue($this->prop($client, 'tls'));
        $this->assertSame('sentinel-user', $this->prop($client, 'username'));
        $this->assertSame('sp', $this->prop($client, 'password'));
        $this->assertSame($ssl, $this->prop($client, 'tlsOptions'));
        $this->assertSame('s1', $this->prop($client, 'host'));
        $this->assertSame(26380, $this->prop($client, 'port'));
    }

    public function test_sentinel_ssl_array_alone_enables_sentinel_tls(): void
    {
        $connection = (new Resp3SentinelConnector())->connect(
            [['host' => 's1', 'port' => 26379]],
            ['service' => 'mymaster', 'sentinel_ssl' => ['verify_peer' => true]],
        );

        $client = $this->sentinelClientOf($connection);

        $this->assertTrue($this->prop($client, 'tls'));
        $this->assertSame(['verify_peer' => true], $this->prop($client, 'tlsOptions'));
    }

    /**
     * Builds the real Resp3Client the discovery would open for its first
     * seed. Resp3Client connects lazily, so no socket is touched.
     */
    private function sentinelClientOf(Resp3SentinelConnection $connection): Resp3Client
    {
        $sentinelClient = $this->prop($connection, 'sentinelClient');
        $discovery      = $this->prop($sentinelClient, 'discovery');
        $seed           = $this->prop($discovery, 'seeds')[0];

        $open = new \ReflectionMethod(SentinelDiscovery::class, 'openSentinel');
        $client = $open->invoke($discovery, $seed);
        $this->assertInstanceOf(Resp3Client::class, $client);

        return $client;
    }

    private function prop(object $object, string $name): mixed
    {
        $reflection = new \ReflectionClass($object);
        while (!$reflection->hasProperty($name) && $reflection->getParentClass() !== false) {
            $reflection = $reflection->getParentClass();
        }

        return $reflection->getProperty($name)->getValue($object);
    }
}
