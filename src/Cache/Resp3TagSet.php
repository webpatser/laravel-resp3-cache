<?php declare(strict_types=1);

namespace Resp3\Laravel\Cache;

use Illuminate\Cache\RedisTagSet;
use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;

/**
 * Tag set for the resp3 store.
 *
 * Same storage layout as Laravel's RedisTagSet (one sorted set per tag at
 * `<prefix>tag:<name>:entries`, members are tagged item keys, scores are the
 * expiry timestamp or -1 for forever), so tag sets written by a phpredis or
 * predis RedisStore stay readable, provided that connection has an empty
 * `options.prefix` (this driver never applies the connection prefix). Only
 * the commands differ: ZSCAN gets real
 * MATCH / COUNT keywords and stale entries are removed with one
 * ZREMRANGEBYSCORE per tag instead of a client pipeline closure.
 *
 * @property Resp3Store $store
 */
class Resp3TagSet extends RedisTagSet
{
    private const SCAN_COUNT = 1000;

    /**
     * All tagged item keys of the set, unprefixed.
     *
     * @return LazyCollection<int, string>
     */
    public function entries()
    {
        $connection = $this->store->connection();

        return new LazyCollection(function () use ($connection) {
            $prefix = $this->store->getPrefix();

            foreach ($this->tagIds() as $tagKey) {
                $cursor = '0';

                do {
                    $reply = $connection->command('ZSCAN', [
                        $prefix.$tagKey, $cursor, 'MATCH', '*', 'COUNT', (string) self::SCAN_COUNT,
                    ]);

                    if (!is_array($reply) || count($reply) < 2) {
                        break;
                    }

                    [$cursor, $members] = array_values($reply);
                    $cursor = (string) $cursor;

                    if (!is_array($members)) {
                        break;
                    }

                    foreach (array_unique(self::memberNames($members)) as $member) {
                        yield $member;
                    }
                } while ($cursor !== '0');
            }
        });
    }

    /**
     * Remove the given unprefixed item keys from every tag set: one ZREM
     * per tag key, so on a cluster each command stays on its tag's slot.
     *
     * @internal Used by Resp3TaggedCache::flush().
     * @param  list<string>  $keys
     */
    public function removeEntries(array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $connection = $this->store->connection();
        $prefix = $this->store->getPrefix();

        foreach ($this->tagIds() as $tagKey) {
            $connection->command('ZREM', [$prefix.$tagKey, ...$keys]);
        }
    }

    /** Drop references whose expiry timestamp lies in the past. */
    public function flushStaleEntries()
    {
        $connection = $this->store->connection();
        $prefix = $this->store->getPrefix();
        $now = (string) Carbon::now()->getTimestamp();

        // Each tag is its own key (and on a cluster usually its own slot),
        // so a plain loop is as good as a transaction here.
        foreach ($this->tagIds() as $tagKey) {
            $connection->command('ZREMRANGEBYSCORE', [$prefix.$tagKey, '0', $now]);
        }
    }

    /**
     * ZSCAN answers a flat member, score, member, score list; a map of
     * member => score is accepted as well.
     *
     * @param  array<int|string, mixed>  $members
     * @return list<string>
     */
    private static function memberNames(array $members): array
    {
        if (!array_is_list($members)) {
            return array_map(strval(...), array_keys($members));
        }

        $names = [];
        for ($i = 0, $n = count($members); $i < $n; $i += 2) {
            $names[] = (string) $members[$i];
        }

        return $names;
    }
}
