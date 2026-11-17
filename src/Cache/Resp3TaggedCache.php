<?php declare(strict_types=1);

namespace Resp3\Laravel\Cache;

use Illuminate\Cache\Events\CacheFlushed;
use Illuminate\Cache\Events\CacheFlushing;
use Illuminate\Cache\RedisTaggedCache;

/**
 * Tagged cache for the resp3 store.
 *
 * Laravel's RedisTaggedCache picks its flush strategy with a match over the
 * phpredis and predis connection classes, which throws for a resp3
 * connection. This class flushes the same way on every resp3 topology:
 * read the tagged item keys from the tag sets, ZREM exactly those keys from
 * each tag set, then delete them through the store (per slot on a cluster,
 * dropping client-side copies). Like Laravel's single-node flush, the tag
 * sets themselves are not deleted, and a set left empty is removed by the
 * server. Removing the references first means an entry re-tagged while the
 * flush runs keeps its reference; at worst a write landing between the two
 * commands leaves a stale reference, which flushStale() prunes.
 *
 * @property Resp3Store $store
 * @property Resp3TagSet $tags
 */
class Resp3TaggedCache extends RedisTaggedCache
{
    private const DELETE_CHUNK = 1000;

    public function flush()
    {
        $this->event(new CacheFlushing($this->getName()));

        $this->flushValues();

        $this->event(new CacheFlushed($this->getName()));

        return true;
    }

    protected function flushValues()
    {
        foreach ($this->tags->entries()->chunk(self::DELETE_CHUNK) as $keys) {
            $keys = $keys->values()->all();

            $this->tags->removeEntries($keys);
            $this->store->forgetKeys($keys);
        }
    }
}
