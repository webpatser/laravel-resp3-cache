<?php declare(strict_types=1);

namespace Resp3\Laravel\Sentinel;

use Closure;
use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3Client;
use Resp3\Laravel\Client\Resp3ClientInterface;
use Resp3\Laravel\Client\ServerCapabilities;
use Resp3\Laravel\Cluster\CommandClassifier;
use Resp3\Laravel\Tracking\TrackableClient;
use Resp3\RedisException;



/**
 * Sentinel-aware client. Looks like a Resp3Client to the rest of the
 * package but transparently re-discovers the current master and
 * reconnects when the data-plane connection breaks or the master is
 * demoted to a replica.
 */
final class Resp3SentinelClient implements Resp3ClientInterface, TrackableClient
{
    private ?Resp3ClientInterface $current = null;

    public function __construct(
        private readonly SentinelDiscovery $discovery,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly int $database = 0,
        private readonly bool $tls = false,
        private readonly float $timeout = 5.0,
        private readonly bool $persistent = false,
        private readonly array $tlsOptions = [],
        private readonly ?\Closure $clientFactory = null,
        private readonly array $features = [],
        private readonly string $persistentId = '',
    ) {}

    /*
     * Replay rule after a failover (phpredis never resends a command whose
     * bytes went out; Laravel reconnects and rethrows):
     *
     * - A failure while connecting (discovery, TCP, HELLO) happens before
     *   the command leaves: rediscover and send it once more.
     * - A socket failure with ConnectionException::$requestSent false
     *   (nothing reached the server) is sent again on the new master,
     *   whatever the batch holds.
     * - With $requestSent true the outcome is unknown. Drop the master;
     *   send the batch again only when no command in it can change data
     *   (reads per CommandClassifier, PING, ECHO, CLIENT CACHING).
     *   Otherwise rethrow.
     * - Nothing is ever sent again across a MULTI or WATCH that was open
     *   on the lost socket, nor after a ConnectionException::$sessionLost.
     *   A socket that closed silently under an open MULTI or WATCH makes
     *   the next command fail once without being sent.
     * - A batch whose failure has $requestSent false opened no MULTI or
     *   WATCH; its replay opens them on the new socket.
     * - A READONLY or MASTERDOWN reply means the node refused the command:
     *   rediscover and send it once more, unless MULTI or WATCH is open.
     * - EXEC is never sent on another socket than the one that carried its
     *   MULTI or WATCH: once that socket is gone, the next EXEC fails with
     *   ConnectionException without being sent.
     */

    public function command(string $name, mixed ...$args): mixed
    {
        $batch = [[$name, ...$args]];
        $send = static fn (Resp3ClientInterface $client): mixed => $client->command($name, ...$args);
        $reply = $this->run($batch, $send, $this->replaySafe($batch));

        if ($reply instanceof RedisException
            && in_array($reply->prefix, ['READONLY', 'MASTERDOWN'], true)
            && !$this->inMulti && !$this->watching
        ) {
            // Master was demoted (READONLY) or a replica lost its master
            // (MASTERDOWN); the node refused the command, so it did not run.
            // Rediscover and send it once more.
            $this->reset();
            return $this->run($batch, $send, $this->replaySafe($batch));
        }

        return $reply;
    }

    public function readNext(): mixed
    {
        return $this->client()->readNext();
    }

    public function send(string $name, mixed ...$args): void
    {
        // send() writes and never reads: its failures carry requestSent
        // false, so run() sends it again on the new master.
        $batch = [[$name, ...$args]];
        $this->run(
            $batch,
            static fn (Resp3ClientInterface $client): null => $client->send($name, ...$args),
            $this->replaySafe($batch),
        );
    }

    public function drainPushes(): array
    {
        // A fresh connection has no pushes; never discover just to drain.
        return $this->current?->isConnected() ? $this->current->drainPushes() : [];
    }

    public function setPushListener(?Closure $listener): void
    {
        $this->pushListener = $listener;
        $this->current?->setPushListener($listener);
    }

    /** Follows the master like the push listener: every client built after a failover gets it too. */
    public function setTrackingListener(?Closure $listener): void
    {
        $this->trackingListener = $listener;
        if ($this->current instanceof TrackableClient) {
            $this->current->setTrackingListener($listener);
        }
    }

    public function capabilities(): ServerCapabilities
    {
        return $this->client()->capabilities();
    }

    public function connectionId(): ?int
    {
        return $this->current instanceof TrackableClient && $this->current->isConnected()
            ? $this->current->connectionId()
            : null;
    }

    /** The hook follows the master: every client built after a failover gets it too. */
    public function onConnect(?Closure $hook): void
    {
        $this->connectHook = $hook;
        if ($this->current instanceof TrackableClient) {
            $this->current->onConnect($hook);
        }
    }

    public function isPersistent(): bool
    {
        return $this->persistent;
    }

    public function pipeline(array $commands): array
    {
        if ($commands === []) {
            return [];
        }

        return $this->run(
            $commands,
            static fn (Resp3ClientInterface $client): array => $client->pipeline($commands),
            $this->replaySafe($commands),
        );
    }

    public function close(): void
    {
        $this->current?->close();
        $this->current = null;
        $this->inMulti = $this->watching = $this->sessionLost = false;
    }

    public function isConnected(): bool
    {
        return $this->current?->isConnected() ?? false;
    }

    /** Expose the active master address for tests and diagnostics. */
    public function currentMaster(): ?array
    {
        return $this->currentAddr;
    }

    private ?array $currentAddr = null;

    private ?Closure $pushListener = null;

    private ?Closure $trackingListener = null;

    private ?Closure $connectHook = null;

    /** MULTI or WATCH open on the current socket. */
    private bool $inMulti = false;
    private bool $watching = false;

    /** A socket with an open MULTI or WATCH was lost; the next EXEC must not run. */
    private bool $sessionLost = false;

    /**
     * Send a batch on the current master. A connect failure is retried once
     * on a rediscovered master; a failure after the batch went out is
     * retried once only when $replayable, otherwise rethrown.
     *
     * @param  list<list<mixed>>  $batch
     */
    private function run(array $batch, Closure $send, bool $replayable): mixed
    {
        $sessionFree = !$this->inMulti && !$this->watching;
        $client = $this->connected($batch);
        $before = [$this->inMulti, $this->watching];
        $this->noteSession($batch);

        try {
            return $send($client);
        } catch (ConnectionException $e) {
            $this->failed($e, $before);
            // requestSent false: nothing reached the server, so any batch
            // may go to the new master, but never across a MULTI or WATCH.
            if ($e->sessionLost || !$sessionFree || ($e->requestSent && !$replayable)) {
                throw $e;
            }
        }

        $client = $this->connected($batch);
        $before = [$this->inMulti, $this->watching];
        // The replay opens the batch's MULTI or WATCH on the new socket.
        $this->noteSession($batch);
        try {
            return $send($client);
        } catch (ConnectionException $e) {
            $this->failed($e, $before);
            throw $e;
        }
    }

    /**
     * The batch failed. When none of it reached the server the session is
     * as it was before the batch (a MULTI that was never sent opened
     * nothing); then the socket is dropped like any lost one.
     *
     * @param  array{0: bool, 1: bool}  $before
     */
    private function failed(ConnectionException $e, array $before): void
    {
        if (!$e->requestSent) {
            [$this->inMulti, $this->watching] = $before;
        }
        if ($e->sessionLost) {
            $this->sessionLost = true;
        }
        $this->lost();
    }

    /**
     * The master's client with its handshake done. Nothing of the batch has
     * been sent when this throws.
     *
     * @param  list<list<mixed>>  $batch
     */
    private function connected(array $batch): Resp3ClientInterface
    {
        $silentlyLost = false;
        if (($this->inMulti || $this->watching) && $this->current !== null && !$this->current->isConnected()) {
            // The socket holding the MULTI or WATCH closed between calls.
            $this->lost();
            $silentlyLost = true;
        }

        if ($this->sessionLost) {
            $names = array_map(static fn (array $cmd): string => strtoupper((string) ($cmd[0] ?? '')), $batch);
            if (in_array('EXEC', $names, true)) {
                $this->sessionLost = false;
                $this->inMulti = $this->watching = false;
                // Also drops a MULTI opened on the new socket.
                $this->reset();
                throw new ConnectionException('Connection lost inside MULTI or WATCH; the transaction was not sent', sessionLost: true);
            }
            if (array_intersect($names, ['DISCARD', 'UNWATCH', 'RESET']) !== []) {
                $this->sessionLost = false;
            }
        }

        if ($silentlyLost) {
            // No error reached the caller yet: refuse this command once and
            // send nothing, as Resp3Client does, so it does not run outside
            // the session it belongs to.
            throw new ConnectionException('Connection lost inside MULTI or WATCH; the command was not sent', sessionLost: true);
        }

        try {
            $client = $this->client();
            $client->capabilities();
        } catch (ConnectionException) {
            // Discovery, connect or handshake failed: rediscover once.
            $this->reset();
            $client = $this->client();
            $client->capabilities();
        }

        return $client;
    }

    /**
     * Track MULTI and WATCH on the current socket, before the batch is sent,
     * so a failure after it went out counts as losing the session (failed()
     * undoes it when nothing was sent).
     *
     * @param  list<list<mixed>>  $batch
     */
    private function noteSession(array $batch): void
    {
        foreach ($batch as $cmd) {
            match (strtoupper((string) ($cmd[0] ?? ''))) {
                'MULTI' => $this->inMulti = true,
                'WATCH' => $this->watching = $this->watching || !$this->inMulti,
                'UNWATCH' => $this->watching = $this->watching && $this->inMulti,
                'EXEC', 'DISCARD', 'RESET' => $this->inMulti = $this->watching = false,
                default => null,
            };
        }
    }

    /**
     * Whether the batch may be sent again after a socket failure left its
     * outcome unknown: outside MULTI and WATCH, and no command can change
     * data.
     *
     * @param  list<list<mixed>>  $batch
     */
    private function replaySafe(array $batch): bool
    {
        if ($this->inMulti || $this->watching) {
            return false;
        }

        foreach ($batch as $cmd) {
            $name = strtoupper((string) ($cmd[0] ?? ''));
            $safe = CommandClassifier::isReadOnly($name)
                || $name === 'PING'
                || $name === 'ECHO'
                || ($name === 'CLIENT' && strtoupper((string) ($cmd[1] ?? '')) === 'CACHING');
            if (!$safe) {
                return false;
            }
        }

        return true;
    }

    /** The socket failed: drop it, and remember a MULTI or WATCH that went with it. */
    private function lost(): void
    {
        if ($this->inMulti || $this->watching) {
            $this->sessionLost = true;
        }
        $this->inMulti = $this->watching = false;
        $this->reset();
    }

    private function client(): Resp3ClientInterface
    {
        if ($this->current?->isConnected()) {
            return $this->current;
        }

        $addr = $this->discovery->discoverMaster();
        $this->currentAddr = $addr;

        if ($this->clientFactory !== null) {
            $this->current = ($this->clientFactory)($addr);
            $this->current->setPushListener($this->pushListener);
            if ($this->current instanceof TrackableClient) {
                // Listener before hook: pushes read during the hook's
                // commands must reach client-side caching.
                if ($this->trackingListener !== null) {
                    $this->current->setTrackingListener($this->trackingListener);
                }
                if ($this->connectHook !== null) {
                    $this->current->onConnect($this->connectHook);
                }
            }
            return $this->current;
        }

        $this->current = new Resp3Client(
            host: $addr['host'],
            port: $addr['port'],
            username: $this->username,
            password: $this->password,
            database: $this->database,
            tls: $this->tls,
            timeout: $this->timeout,
            persistent: $this->persistent,
            tlsOptions: $this->tlsOptions,
            features: $this->features,
            persistentId: $this->persistentId,
        );
        $this->current->setPushListener($this->pushListener);
        $this->current->setTrackingListener($this->trackingListener);
        if ($this->connectHook !== null) {
            $this->current->onConnect($this->connectHook);
        }
        return $this->current;
    }

    private function reset(): void
    {
        $this->current?->close();
        $this->current = null;
    }
}
