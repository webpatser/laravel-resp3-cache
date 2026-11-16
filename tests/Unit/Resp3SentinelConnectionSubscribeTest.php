<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Client\Resp3ClientInterface;
use Resp3\Laravel\Connections\Resp3SentinelConnection;
use Resp3\Laravel\Sentinel\Resp3SentinelClient;
use Resp3\Laravel\Sentinel\SentinelDiscovery;

/**
 * Regression: the parent declared newSubscribeClient() private, so the
 * sentinel override never ran and subscribers connected to the config host
 * instead of the current master.
 */
final class Resp3SentinelConnectionSubscribeTest extends TestCase
{
    /**
     * The regression test: createSubscription() in the parent must dispatch
     * to a subclass override, which only happens when the parent method is
     * not private. The real sentinel override builds a client without an
     * injectable factory and would open a socket, so a subclass stands in.
     */
    public function test_create_subscription_uses_the_sentinel_override(): void
    {
        // RecordingClient::send() consumes one reply, so the first is a dummy
        // standing in for the SUBSCRIBE write.
        $subscriber = new RecordingClient(replies: [
            'sent',
            ['message', 'chan', 'hello'],
        ]);

        $connection = $this->makeConnection($subscriber);

        $received = [];
        $connection->createSubscription(['chan'], function (string $message, string $channel) use (&$received) {
            $received[] = [$channel, $message];

            return false;
        });

        $this->assertSame(1, $connection->subscribeClientBuilds);
        // The loop also sends UNSUBSCRIBE on cleanup; only the first matters.
        $this->assertSame(['SUBSCRIBE', 'chan'], $subscriber->commandsSent[0] ?? null);
        $this->assertSame([['chan', 'hello']], $received);
    }

    private function makeConnection(Resp3ClientInterface $subscriber): Resp3SentinelConnection
    {
        $discovery = new SentinelDiscovery(
            seeds: [['host' => 's1', 'port' => 26379]],
            service: 'mymaster',
            clientFactory: fn () => new FakeSentinel(reply: ['10.0.0.99', '6500']),
        );
        $client = new Resp3SentinelClient(
            discovery: $discovery,
            clientFactory: fn () => new RecordingClient(),
        );

        return new class($client, [], $subscriber) extends Resp3SentinelConnection {
            public int $subscribeClientBuilds = 0;

            public function __construct(
                Resp3SentinelClient $client,
                array $config,
                private readonly Resp3ClientInterface $subscriber,
            ) {
                parent::__construct($client, $config);
            }

            protected function newSubscribeClient(): Resp3ClientInterface
            {
                $this->subscribeClientBuilds++;

                return $this->subscriber;
            }
        };
    }
}
