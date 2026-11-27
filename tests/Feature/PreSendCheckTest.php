<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Feature;

use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3Client;
use Resp3\Laravel\Tests\Support\FakeRespServer;
use Resp3\PushMessage;

/**
 * The liveness check Resp3Client runs before writing on an idle socket, the
 * requestSent flag on a pipeline, and an open MULTI that is never continued
 * on a new socket. Replies that start with "!" are sent unprompted, "~"
 * closes the connection; the tests wait for the server's own signal that it
 * did so.
 */
final class PreSendCheckTest extends TestCase
{
    private const PUSH = ">2\r\n\$4\r\nnote\r\n\$1\r\nx\r\n";

    private ?FakeRespServer $server = null;

    protected function setUp(): void
    {
        if (!extension_loaded('resp3')) {
            $this->markTestSkipped('ext-resp3 is not loaded');
        }
    }

    private ?string $certPath = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        if ($this->certPath !== null) {
            @unlink($this->certPath);
        }
    }

    private static function readWatch(Resp3Client $client): ?object
    {
        return (new \ReflectionProperty($client, 'readWatch'))->getValue($client);
    }

    /** Self-signed certificate and key for 127.0.0.1 in one PEM file. */
    private function certificate(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => '127.0.0.1'], $key), null, $key, 1);
        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem);
        $this->certPath = tempnam(sys_get_temp_dir(), 'r3-cert-');
        file_put_contents($this->certPath, $certPem . $keyPem);

        return $this->certPath;
    }

    /** @param list<list<string>> $connections */
    private function client(array $connections, float $timeout = 3.0): Resp3Client
    {
        $this->server = new FakeRespServer($connections);

        return new Resp3Client(host: '127.0.0.1', port: $this->server->port, timeout: $timeout);
    }

    public function test_write_after_the_server_closed_an_idle_socket_is_sent_once_on_a_new_connection(): void
    {
        $client = $this->client([
            [FakeRespServer::HELLO, "+PONG\r\n", '~'],
            [FakeRespServer::HELLO, ":1\r\n"],
        ]);
        $this->assertSame('PONG', $client->command('PING'));
        $this->server->waitFor('closed');

        // phpredis notices the closed socket before writing and reconnects.
        $this->assertSame(1, $client->command('INCR', 'counter'));
        $this->assertSame(1, substr_count($this->server->received(), 'INCR'));
    }

    public function test_write_inside_multi_after_the_server_closed_throws_and_sends_nothing(): void
    {
        $client = $this->client([
            [FakeRespServer::HELLO, "+OK\r\n", '~'],
            [FakeRespServer::HELLO, "+OK\r\n"],
        ]);
        $this->assertSame('OK', $client->command('MULTI'));
        $this->server->waitFor('closed');

        try {
            $client->command('SET', 'a', '1');
            $this->fail('A command inside MULTI was continued on a new socket');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->sessionLost, 'the failure is flagged so no caller retries it elsewhere');
        }

        $this->assertStringNotContainsString('SET', $this->server->received());
    }

    public function test_push_that_arrived_while_idle_is_still_delivered(): void
    {
        $client = $this->client([[
            FakeRespServer::HELLO, "+PONG\r\n", '!' . self::PUSH, ":1\r\n",
        ]]);
        $pushes = [];
        $client->setPushListener(function (PushMessage $push) use (&$pushes): void {
            $pushes[] = $push;
        });
        $this->assertSame('PONG', $client->command('PING'));
        $this->server->waitFor('pushed');

        $this->assertSame(1, $client->command('INCR', 'counter'));
        $this->assertCount(1, $pushes);
    }

    public function test_push_sent_before_the_server_closed_is_delivered_and_the_write_goes_to_a_new_connection(): void
    {
        $client = $this->client([
            [FakeRespServer::HELLO, "+PONG\r\n", '!' . self::PUSH, '~'],
            [FakeRespServer::HELLO, ":1\r\n"],
        ]);
        $pushes = [];
        $client->setPushListener(function (PushMessage $push) use (&$pushes): void {
            $pushes[] = $push;
        });
        $this->assertSame('PONG', $client->command('PING'));
        $this->server->waitFor('closed');

        $this->assertSame(1, $client->command('INCR', 'counter'));
        $this->assertCount(1, $pushes, 'the invalidation read off the dead socket still reaches the listener');
        $this->assertSame(1, substr_count($this->server->received(), 'INCR'));
    }

    /**
     * Same outcome on Linux and BSD, for different reasons: Linux send()
     * reports the bytes it copied before the reset, so the counted offset is
     * already past the first SET; BSD send() reports only the error, and the
     * failed call reached past the first SET, so its outcome is unknown.
     */
    public function test_pipeline_whose_write_fails_after_the_first_command_reports_request_sent(): void
    {
        $client = $this->client([
            [FakeRespServer::HELLO, "+OK\r\n", '~'],
        ]);
        // Inside MULTI the check is skipped, so the batch goes into the dead socket.
        $this->assertSame('OK', $client->command('MULTI'));
        $this->server->waitFor('closed');

        try {
            $client->pipeline([['SET', 'a', '1'], ['SET', 'b', str_repeat('x', 16 * 1024 * 1024)], ['EXEC']]);
            $this->fail('A pipeline into a closed socket did not throw');
        } catch (ConnectionException $e) {
            $this->assertTrue($e->requestSent, 'the first SET was fully written and may have reached the server');
        }
    }

    public function test_multi_is_not_continued_on_a_new_socket_after_a_silent_drop(): void
    {
        $client = $this->client([
            [FakeRespServer::HELLO, "+OK\r\n", '~'],
            [FakeRespServer::HELLO, "+PONG\r\n"],
        ]);
        $this->assertSame('OK', $client->command('MULTI'));
        $this->server->waitFor('closed');

        // The drain sees the close and drops the socket without throwing.
        $this->assertSame([], $client->drainPushes());
        $this->assertFalse($client->isConnected());

        try {
            $client->pipeline([['SET', 'a', '1'], ['EXEC']]);
            $this->fail('The transaction body ran on a socket that never saw MULTI');
        } catch (ConnectionException $e) {
            $this->assertFalse($e->requestSent);
            $this->assertTrue($e->sessionLost);
        }
        $this->assertStringNotContainsString('SET', $this->server->received());

        $this->assertSame('PONG', $client->command('PING'), 'the command after the refusal reconnects');
    }

    public function test_connect_hook_failure_on_reconnect_reports_the_command_as_not_sent(): void
    {
        // The hook's CLIENT TRACKING gets no answer and times out.
        $client = $this->client([[FakeRespServer::HELLO]], timeout: 0.3);
        $client->onConnect(static function (Resp3Client $connected): void {
            $connected->command('CLIENT', 'TRACKING', 'ON');
        });

        try {
            $client->command('INCR', 'counter');
            $this->fail('A failing connect hook did not throw');
        } catch (ConnectionException $e) {
            $this->assertFalse($e->requestSent, 'INCR was never written');
        }
        $this->assertStringNotContainsString('INCR', $this->server->received());
    }

    public function test_client_setname_keeps_the_socket_under_the_caller(): void
    {
        $client = $this->client([
            [FakeRespServer::HELLO, "+OK\r\n", '~'],
            [FakeRespServer::HELLO, ":1\r\n"],
        ]);
        $this->assertSame('OK', $client->command('CLIENT', 'SETNAME', 'worker-1'));
        $this->server->waitFor('closed');

        // Like after SELECT: no silent reconnect that would drop the name.
        try {
            $client->command('INCR', 'counter');
            $this->fail('The named socket was swapped for an unnamed one');
        } catch (ConnectionException) {
        }
    }

    public function test_the_idle_check_keeps_one_poll_watch_per_socket_and_drops_it_with_the_socket(): void
    {
        $client = $this->client([
            [FakeRespServer::HELLO, "+PONG\r\n", "+PONG\r\n", '~'],
            [FakeRespServer::HELLO, ":1\r\n", "+PONG\r\n"],
        ]);
        $this->assertSame('PONG', $client->command('PING'));
        $this->assertNull(self::readWatch($client), 'no check runs before the first connect');

        $this->assertSame('PONG', $client->command('PING'));
        $first = self::readWatch($client);
        $this->assertInstanceOf(\Io\Poll\Context::class, $first);
        $this->server->waitFor('closed');

        // The reused watch still sees the close; the drain drops the socket and the watch.
        $this->assertSame(1, $client->command('INCR', 'counter'));
        $this->assertSame(1, substr_count($this->server->received(), 'INCR'));
        $this->assertNull(self::readWatch($client), 'the new socket has no watch until its first check');

        $this->assertSame('PONG', $client->command('PING'));
        $second = self::readWatch($client);
        $this->assertInstanceOf(\Io\Poll\Context::class, $second);
        $this->assertNotSame($first, $second);

        $client->close();
        $this->assertNull(self::readWatch($client));
    }

    /**
     * The reply and a push share one TLS record larger than the read buffer:
     * after the reply, OpenSSL holds the rest of the push, which the socket
     * descriptor does not show. The check must still read it before writing.
     */
    public function test_push_held_by_openssl_behind_a_tls_reply_is_delivered_before_the_next_write(): void
    {
        $push = ">2\r\n\$4\r\nnote\r\n\$12000\r\n" . str_repeat('x', 12000) . "\r\n";
        $this->server = new FakeRespServer([[FakeRespServer::HELLO, "+PONG\r\n" . $push, ":1\r\n"]], $this->certificate());
        $client = new Resp3Client(
            host: '127.0.0.1',
            port: $this->server->port,
            tls: true,
            timeout: 3.0,
            tlsOptions: ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
        );

        $seenBeforeWrite = [];
        $client->setPushListener(function (PushMessage $push) use (&$seenBeforeWrite): void {
            $seenBeforeWrite[] = !str_contains($this->server->received(), 'INCR');
        });
        $this->assertSame('PONG', $client->command('PING'));

        $this->assertSame(1, $client->command('INCR', 'counter'));
        $this->assertSame([true], $seenBeforeWrite, 'the push was handed over by the check, before INCR went out');
    }
}
