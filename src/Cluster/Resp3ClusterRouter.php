<?php declare(strict_types=1);

namespace Resp3\Laravel\Cluster;

use Resp3\Laravel\Client\ConnectionException;
use Resp3\Laravel\Client\Resp3Client;
use Resp3\Laravel\Client\ServerCapabilities;
use Resp3\RedisException;
use RuntimeException;

/**
 * Routes Redis commands across a cluster of Resp3Client connections.
 *
 * Topology is discovered lazily on the first command via CLUSTER SHARDS
 * (Redis 7+) with a fallback to CLUSTER SLOTS (6.x). The slot map is cached
 * and refreshed on MOVED responses. ASK responses trigger a one-shot
 * redirect via the ASKING command without updating the cached slot map.
 *
 * Multi-key commands must hash to a single slot; the router rejects
 * cross-slot calls with a CROSSSLOT error to match Redis cluster semantics.
 */
final class Resp3ClusterRouter
{
    /** @var array<string, Resp3Client> Keyed by canonical "host:port". */
    private array $nodes = [];

    /** @var array<int, string> slot -> master "host:port" */
    private array $masters = [];

    /** @var array<int, list<string>> slot -> replica "host:port" list */
    private array $replicas = [];

    /** @var array<string, ?int> Node address -> connection id READONLY was sent on. */
    private array $readonlySent = [];

    private bool $topologyLoaded = false;

    /**
     * @param  list<array{host:string,port:int}>  $seedNodes
     */
    public function __construct(
        private readonly array $seedNodes,
        private readonly ?string $username = null,
        private readonly ?string $password = null,
        private readonly bool $tls = false,
        private readonly float $timeout = 5.0,
        private readonly bool $persistent = false,
        private readonly array $tlsOptions = [],
        private readonly bool $readReplicas = false,
        private readonly int $maxRetries = 5,
    ) {
        if ($seedNodes === []) {
            throw new \InvalidArgumentException('At least one seed node is required');
        }
    }

    /**
     * Send one command. Routes by slot and retries inside the maxRetries
     * budget on: MOVED (update slot map), ASK (one-shot ASKING redirect),
     * TRYAGAIN and LOADING (same node after a backoff), CLUSTERDOWN (reload
     * topology, then backoff), and socket errors. A socket error after a
     * write command went out is thrown at once (the node is dropped), since
     * the server may have run it, and so is one that took a MULTI or WATCH
     * with it (ConnectionException::$sessionLost). Any other error reply is
     * returned as a RedisException value; when the budget runs out on a
     * retryable error that last error reply is returned.
     */
    public function command(string $name, mixed ...$args): mixed
    {
        return $this->routed($name, $args);
    }

    /**
     * The command() retry loop. $askingNext starts it on an ASK target,
     * $forceMaster on the slot's master even for a read with replica reads on.
     *
     * @param  list<mixed>  $args
     */
    private function routed(string $name, array $args, ?string $askingNext = null, bool $forceMaster = false): mixed
    {
        $upper   = strtoupper($name);
        $keys    = $this->extractKeys($upper, $args);
        $slot    = $this->resolveSlotForKeys($upper, $keys);
        $isRead  = !$forceMaster && $this->readReplicas && CommandClassifier::isReadOnly($upper);

        // $askingNext: "host:port" if next command must use ASKING
        $delayMs    = 10;
        $lastError  = null;          // last retryable error reply seen
        $lastFailure = null;         // ConnectionException of the last attempt, if any
        $failedAddrs = [];           // nodes whose socket failed during this call

        for ($attempt = 0; $attempt < $this->maxRetries; $attempt++) {
            $addr = $askingNext ?? $this->pickAddrForSlot($slot, $isRead, $failedAddrs);
            // A read that fell back to the master needs no READONLY.
            $toReplica = $isRead && ($askingNext !== null || $addr !== ($this->masters[$slot] ?? null));

            $commandSent = false;
            try {
                // Inside the try: a failed connect or READONLY sent nothing
                // of the command, so it stays retryable.
                $client = $this->connectionFor($addr, $toReplica);
                if ($askingNext !== null) {
                    $client->command('ASKING');
                }
                $commandSent = true;
                $reply = $client->command($name, ...$args);
            } catch (ConnectionException $e) {
                // Hard socket error: drop the node and retry on a fresh map.
                unset($this->nodes[$addr], $this->readonlySent[$addr]);
                if ($e->sessionLost) {
                    // A MULTI or WATCH died with the socket: never continue
                    // the caller's session on another one.
                    throw $e;
                }
                if ($commandSent && $e->requestSent && !CommandClassifier::isReadOnly($upper)) {
                    // The write may have run; resending could apply it twice.
                    // phpredis does not resend after a timeout either.
                    throw $e;
                }
                // A read retries on another replica or the master, not on
                // the replica that just failed.
                $failedAddrs[] = $addr;
                $this->reloadTopology();
                $askingNext = null;
                $lastError  = null;  // let the connection failure surface, not an older reply
                $lastFailure = $e;
                $this->backoff($delayMs);
                continue;
            }

            if (!($reply instanceof RedisException)) {
                return $reply;
            }

            $lastError   = $reply;
            $lastFailure = null;

            switch ($reply->prefix) {
                case 'MOVED':
                case 'ASK':
                    // RedirectionParser still extracts slot, host and port.
                    $redirect = RedirectionParser::parse($reply->getMessage());
                    if ($redirect === null) {
                        return $reply;
                    }
                    $newAddr = "{$redirect['host']}:{$redirect['port']}";
                    if ($reply->prefix === 'MOVED') {
                        // Update the slot map; treat as authoritative for now.
                        $this->masters[$redirect['slot']] = $newAddr;
                        // Retry on the slot's new owner (a master), also for
                        // commands whose keys extractKeys() does not know.
                        $slot       = $redirect['slot'];
                        $isRead     = false;
                        $askingNext = null;
                    } else {
                        // ASK: one-shot redirect, don't touch the slot map.
                        $askingNext = $newAddr;
                    }
                    continue 2;

                case 'TRYAGAIN':
                    // Multi-key command during resharding: same node, later.
                case 'LOADING':
                    // Node is loading its dataset: same node, later.
                    $this->backoff($delayMs);
                    continue 2;

                case 'CLUSTERDOWN':
                    try {
                        $this->reloadTopology();
                    } catch (ConnectionException) {
                        // No seed answered; keep the old map and retry.
                    }
                    $askingNext = null;
                    $this->backoff($delayMs);
                    continue 2;
            }

            return $reply;
        }

        if ($lastError !== null) {
            return $lastError;
        }
        if ($lastFailure !== null) {
            throw $lastFailure;
        }

        throw new RuntimeException("Cluster command failed after {$this->maxRetries} retries");
    }

    /** Sleep for the current delay, then double it (capped at 200 ms). */
    private function backoff(int &$delayMs): void
    {
        usleep(clamp($delayMs, 10, 200) * 1000);
        $delayMs = min($delayMs * 2, 200);
    }

    /**
     * Send a same-slot pipeline. Useful for MULTI/EXEC after CROSSSLOT validation.
     *
     * When a reply is a MOVED redirect (inside MULTI that is the first queued
     * command, and EXEC then aborts, so nothing ran) the slot map is updated
     * from the redirect and the pipeline is sent once more to the new owner.
     *
     * @param  list<list<string>>  $commands  Each inner list: [name, ...args]
     */
    public function pipelineSameSlot(array $commands, string $hashKey): array
    {
        $slot    = CRC16::slot($hashKey);
        $replies = $this->pipelineOnSlotOwner($commands, $slot);

        foreach ($replies as $reply) {
            if ($reply instanceof RedisException && $reply->prefix === 'MOVED') {
                $redirect = RedirectionParser::parse($reply->getMessage());
                if ($redirect === null) {
                    break;
                }
                $this->masters[$redirect['slot']] = "{$redirect['host']}:{$redirect['port']}";
                return $this->pipelineOnSlotOwner($commands, $slot);
            }
        }

        return $replies;
    }

    /** @param list<list<string>> $commands */
    private function pipelineOnSlotOwner(array $commands, int $slot): array
    {
        $addr   = $this->pickAddrForSlot($slot, isRead: false);
        $client = $this->connectionFor($addr, isReplica: false);
        return $client->pipeline($commands);
    }

    /**
     * MGET over keys in any number of slots: one MGET per slot, and the
     * MGETs of all slots a node owns go out as one pipeline. K keys in S
     * slots over N nodes cost N round trips instead of S. Values come back
     * in key order.
     *
     * MGET only reads, so a slot is sent again on its own through the
     * command() retry loop when its reply is a MOVED (to the new owner), an
     * ASK (with ASKING to the target, slot map untouched), TRYAGAIN, LOADING
     * or CLUSTERDOWN, or when its node's socket failed (node dropped,
     * topology reloaded). The other slots of the batch are not resent. A
     * socket that took a MULTI or WATCH with it throws, as in command(). Any
     * other error reply ends the call: the first one in key order is
     * returned as a RedisException value.
     *
     * @param  list<string|int>  $keys
     * @return list<mixed>|RedisException
     */
    public function mgetAcrossSlots(array $keys): array|RedisException
    {
        if ($keys === []) {
            return [];
        }
        $keys = array_map(strval(...), array_values($keys));

        /** @var array<int, list<int>> $positions slot -> key positions, slots in first-seen order */
        $positions = [];
        foreach ($keys as $i => $key) {
            $positions[CRC16::slot($key)][] = $i;
        }

        $isRead = $this->readReplicas;  // MGET is read-only
        /** @var array<string, list<int>> $byNode */
        $byNode = [];
        foreach (array_keys($positions) as $slot) {
            $byNode[$this->pickAddrForSlot($slot, $isRead)][] = $slot;
        }

        $values = array_fill(0, count($keys), null);
        $errors = [];
        foreach ($byNode as $addr => $slots) {
            $slotKeys = [];
            foreach ($slots as $slot) {
                $slotKeys[$slot] = array_map(fn (int $i) => $keys[$i], $positions[$slot]);
            }

            $replies = null;
            try {
                $replies = $this->connectionFor($addr, $isRead)->pipeline(
                    array_map(fn (int $slot) => ['MGET', ...$slotKeys[$slot]], $slots)
                );
            } catch (ConnectionException $e) {
                unset($this->nodes[$addr], $this->readonlySent[$addr]);
                if ($e->sessionLost) {
                    throw $e;
                }
                // MGET only reads: sending the slots again cannot apply anything twice.
                $this->reloadTopology();
            }

            foreach ($slots as $index => $slot) {
                $reply = $replies === null
                    ? $this->routed('MGET', $slotKeys[$slot])
                    : $this->retryMgetSlot($slotKeys[$slot], $replies[$index]);

                if ($reply instanceof RedisException) {
                    $errors[$slot] = $reply;
                    continue;
                }
                if (is_array($reply)) {
                    foreach ($positions[$slot] as $n => $i) {
                        $values[$i] = $reply[$n] ?? null;
                    }
                }
            }
        }

        foreach (array_keys($positions) as $slot) {
            if (isset($errors[$slot])) {
                return $errors[$slot];
            }
        }

        return $values;
    }

    /**
     * The final reply for one slot of mgetAcrossSlots(): $reply itself, or
     * the result of sending that slot's MGET again on a redirect or a
     * retryable error.
     *
     * @param  list<string>  $slotKeys
     */
    private function retryMgetSlot(array $slotKeys, mixed $reply): mixed
    {
        if (!($reply instanceof RedisException)) {
            return $reply;
        }

        switch ($reply->prefix) {
            case 'MOVED':
            case 'ASK':
                $redirect = RedirectionParser::parse($reply->getMessage());
                if ($redirect === null) {
                    return $reply;
                }
                $newAddr = "{$redirect['host']}:{$redirect['port']}";
                if ($reply->prefix === 'MOVED') {
                    $this->masters[$redirect['slot']] = $newAddr;
                    return $this->routed('MGET', $slotKeys, forceMaster: true);
                }
                return $this->routed('MGET', $slotKeys, askingNext: $newAddr, forceMaster: true);

            case 'TRYAGAIN':
            case 'LOADING':
            case 'CLUSTERDOWN':
                return $this->routed('MGET', $slotKeys);
        }

        return $reply;
    }

    /**
     * Run a command on every master and return the per-node replies.
     * Used by FLUSHDB, KEYS, SCAN.
     *
     * @return array<string, mixed> address -> reply
     */
    public function broadcastToMasters(string $name, mixed ...$args): array
    {
        $this->ensureTopology();
        $addrs = array_values(array_unique($this->masters));
        $out = [];
        foreach ($addrs as $addr) {
            $client = $this->connectionFor($addr, isReplica: false);
            $out[$addr] = $client->command($name, ...$args);
        }
        return $out;
    }

    /**
     * Capabilities of one live master, used as the cluster's feature gates
     * (nodes of one cluster run the same server build). Tries each master in
     * turn and drops a node whose socket fails.
     */
    public function capabilities(): ServerCapabilities
    {
        $this->ensureTopology();
        $errors = [];
        foreach (array_values(array_unique($this->masters)) as $addr) {
            try {
                return $this->connectionFor($addr, isReplica: false)->capabilities();
            } catch (ConnectionException $e) {
                unset($this->nodes[$addr], $this->readonlySent[$addr]);
                $errors[] = "{$addr}: " . $e->getMessage();
            }
        }
        throw new ConnectionException('No cluster master reachable for capabilities: ' . implode('; ', $errors));
    }

    public function disconnect(): void
    {
        foreach ($this->nodes as $client) {
            $client->close();
        }
        $this->nodes = [];
        $this->readonlySent = [];
    }

    /**
     * Resolve the master "host:port" that owns the slot for a sharded pub/sub
     * channel. Channels hash with CRC16 exactly like keys, so {tag} syntax
     * colocates them on the same shard.
     */
    public function subscriberAddrForChannel(string $channel): string
    {
        $slot = CRC16::slot($channel);
        return $this->pickAddrForSlot($slot, isRead: false);
    }

    /**
     * Snapshot of the data-plane connection options the router was built with.
     * Used by Resp3ClusterConnection to spin up a dedicated subscriber socket
     * on a chosen master without duplicating constructor wiring.
     *
     * @return array{username:?string,password:?string,tls:bool,timeout:float,persistent:bool,tlsOptions:array}
     */
    public function getDataPlaneOptions(): array
    {
        return [
            'username'   => $this->username,
            'password'   => $this->password,
            'tls'        => $this->tls,
            'timeout'    => $this->timeout,
            'persistent' => $this->persistent,
            'tlsOptions' => $this->tlsOptions,
        ];
    }

    // ------------------------------------------------------------------ topology

    private function ensureTopology(): void
    {
        if ($this->topologyLoaded) return;
        $this->reloadTopology();
    }

    private function reloadTopology(): void
    {
        $errors = [];
        foreach ($this->seedNodes as $seed) {
            $addr = "{$seed['host']}:{$seed['port']}";
            try {
                $client = $this->connectionFor($addr, isReplica: false);
                // Try CLUSTER SHARDS first (Redis 7+), fall back to SLOTS.
                $reply = $client->command('CLUSTER', 'SHARDS');
                if ($reply instanceof RedisException) {
                    $reply = $client->command('CLUSTER', 'SLOTS');
                    if ($reply instanceof RedisException) {
                        $errors[] = "{$addr}: " . $reply->getMessage();
                        continue;
                    }
                    $this->ingestSlots($reply);
                } else {
                    $this->ingestShards($reply);
                }
                $this->topologyLoaded = true;
                return;
            } catch (ConnectionException $e) {
                $errors[] = "{$addr}: " . $e->getMessage();
            }
        }
        throw new ConnectionException('Could not load cluster topology from any seed: ' . implode('; ', $errors));
    }

    /** CLUSTER SHARDS reply (Redis 7+) shape: list of shard maps. */
    private function ingestShards(array $shards): void
    {
        $this->masters = [];
        $this->replicas = [];
        foreach ($shards as $shard) {
            $slotsMap = $shard['slots'] ?? [];
            $nodes    = $shard['nodes'] ?? [];

            // Prefer the online master; a master in another state is used only
            // when the shard has no online one. Replicas count only when online.
            $masterAddr = null;
            $fallbackMaster = null;
            $replicaAddrs = [];
            foreach ($nodes as $n) {
                $port = $this->tls
                    ? ($n['tls-port'] ?? $n['port'] ?? 6379)
                    : ($n['port'] ?? 6379);
                $addr   = ($n['endpoint'] ?? $n['ip'] ?? '127.0.0.1') . ':' . $port;
                $online = ($n['health'] ?? 'online') === 'online';
                if (($n['role'] ?? '') === 'master') {
                    if ($online) {
                        $masterAddr ??= $addr;
                    } else {
                        $fallbackMaster ??= $addr;
                    }
                } elseif ($online) {
                    $replicaAddrs[] = $addr;
                }
            }
            $masterAddr ??= $fallbackMaster;
            if ($masterAddr === null) continue;

            // slotsMap is a flat list of pairs: [start1, end1, start2, end2, ...]
            for ($i = 0, $n = count($slotsMap); $i < $n; $i += 2) {
                $start = (int) $slotsMap[$i];
                $end   = (int) $slotsMap[$i + 1];
                for ($s = $start; $s <= $end; $s++) {
                    $this->masters[$s] = $masterAddr;
                    if ($replicaAddrs !== []) {
                        $this->replicas[$s] = $replicaAddrs;
                    }
                }
            }
        }
    }

    /** CLUSTER SLOTS reply (Redis 6) shape: list of [start, end, master, replica1, replica2, ...]. */
    private function ingestSlots(array $slots): void
    {
        $this->masters = [];
        $this->replicas = [];
        foreach ($slots as $entry) {
            $start = (int) $entry[0];
            $end   = (int) $entry[1];
            // entry[2] = master node info: [host, port, id, ...]
            $masterAddr = "{$entry[2][0]}:{$entry[2][1]}";
            $replicaAddrs = [];
            for ($i = 3, $n = count($entry); $i < $n; $i++) {
                $replicaAddrs[] = "{$entry[$i][0]}:{$entry[$i][1]}";
            }
            for ($s = $start; $s <= $end; $s++) {
                $this->masters[$s] = $masterAddr;
                if ($replicaAddrs !== []) {
                    $this->replicas[$s] = $replicaAddrs;
                }
            }
        }
    }

    // ------------------------------------------------------------------ routing helpers

    /**
     * A random replica of the slot for a read with replica reads on, else
     * its master. Replicas in $avoid are skipped; with none left the master
     * serves the read.
     *
     * @param  list<string>  $avoid
     */
    private function pickAddrForSlot(int $slot, bool $isRead, array $avoid = []): string
    {
        $this->ensureTopology();
        if ($isRead && isset($this->replicas[$slot])) {
            $list = array_values(array_diff($this->replicas[$slot], $avoid));
            if ($list !== []) {
                return $list[array_rand($list)];
            }
        }
        if (!isset($this->masters[$slot])) {
            // Topology has gaps; refresh once and retry.
            $this->reloadTopology();
        }
        return $this->masters[$slot] ?? throw new RuntimeException("No master for slot {$slot}");
    }

    private function connectionFor(string $addr, bool $isReplica): Resp3Client
    {
        if (!isset($this->nodes[$addr])) {
            [$host, $port] = explode(':', $addr, 2);
            $this->nodes[$addr] = new Resp3Client(
                host: $host,
                port: (int) $port,
                username: $this->username,
                password: $this->password,
                tls: $this->tls,
                timeout: $this->timeout,
                persistent: $this->persistent,
                tlsOptions: $this->tlsOptions,
            );
        }
        $client = $this->nodes[$addr];
        // READONLY is per socket: send it again once the client reconnected.
        if ($isReplica && !($client->isConnected()
            && array_key_exists($addr, $this->readonlySent)
            && $this->readonlySent[$addr] === $client->connectionId())) {
            $reply = $client->command('READONLY');
            if (!($reply instanceof RedisException)) {
                $this->readonlySent[$addr] = $client->connectionId();
            }
        }
        return $client;
    }

    /**
     * Determine the slot for a command's keys. Throws CROSSSLOT if multiple
     * keys do not hash to the same slot. Returns 0 for keyless commands so
     * they go to whatever node was picked first (CLUSTER itself, INFO, etc).
     *
     * @param  list<mixed>  $keys
     */
    private function resolveSlotForKeys(string $command, array $keys): int
    {
        if ($keys === []) {
            $this->ensureTopology();
            // Pick a deterministic slot owned by some master so connectionFor() works.
            return array_key_first($this->masters) ?? 0;
        }
        $slot = CRC16::slot((string) $keys[0]);
        for ($i = 1, $n = count($keys); $i < $n; $i++) {
            if (CRC16::slot((string) $keys[$i]) !== $slot) {
                throw new RuntimeException(
                    "CROSSSLOT Keys in request don't hash to the same slot (use a {hash tag} to group them)"
                );
            }
        }
        return $slot;
    }

    /**
     * Extract the key arguments for a command. Most commands take keys as
     * leading positional arguments; we whitelist a few commands that take
     * keys at non-standard positions.
     *
     * @param  list<mixed>  $args
     * @return list<mixed>
     */
    private function extractKeys(string $command, array $args): array
    {
        return match ($command) {
            'GET','SET','SETEX','SETNX','INCR','DECR','INCRBY','DECRBY',
            'EXPIRE','PERSIST','TTL','PTTL','TYPE','STRLEN','GETRANGE',
            'BITCOUNT','BITPOS','APPEND','GETSET',
            'GETDEL','GETEX','DELEX','DIGEST',
            'HSET','HGET','HMSET','HMGET','HGETALL','HKEYS','HVALS','HLEN',
            'HEXISTS','HSTRLEN','HDEL','HINCRBY','HINCRBYFLOAT',
            'LPUSH','RPUSH','LPOP','RPOP','LLEN','LRANGE','LINDEX','LSET',
            'LTRIM','LINSERT','LREM','LPOS',
            'SADD','SREM','SMEMBERS','SCARD','SISMEMBER','SMISMEMBER',
            'SRANDMEMBER','SPOP',
            'ZADD','ZRANGE','ZRANGEBYSCORE','ZRANGEBYLEX','ZREVRANGE',
            'ZSCORE','ZCARD','ZCOUNT','ZRANK','ZREVRANK','ZLEXCOUNT',
            'ZINCRBY','ZREM','ZPOPMIN','ZPOPMAX',
            'XADD','XREAD','XRANGE','XREVRANGE','XLEN','XDEL','XACK',
                => $args === [] ? [] : [$args[0]],
            'MGET' => $args,
            'MSET','MSETNX' => $this->everyOther($args, 0),
            // MSETEX numkeys key value [key value ...] [NX|XX] [EX ...]
            'MSETEX' => $args === []
                ? []
                : $this->everyOther(array_slice($args, 1, 2 * max(0, (int) $args[0])), 0),
            'DEL','EXISTS','UNLINK','TOUCH' => $args,
            'EVAL','EVALSHA' => count($args) >= 2
                ? array_slice($args, 2, (int) $args[1])
                : [],
            'SPUBLISH' => $args === [] ? [] : [$args[0]],
            default => [],
        };
    }

    /** @param list<mixed> $args @return list<mixed> */
    private function everyOther(array $args, int $startOffset): array
    {
        $out = [];
        for ($i = $startOffset; $i < count($args); $i += 2) {
            $out[] = $args[$i];
        }
        return $out;
    }
}
