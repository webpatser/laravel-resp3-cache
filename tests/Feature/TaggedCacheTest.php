<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Feature;

use Illuminate\Redis\Events\CommandExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Orchestra\Testbench\TestCase;
use Resp3\Laravel\Cache\Resp3TaggedCache;
use Resp3\Laravel\Cache\Resp3TagSet;
use Resp3\Laravel\Resp3ServiceProvider;
use Resp3\Laravel\Tests\Support\Env;

/**
 * Cache tags on the resp3 store against a live server: put, get, flush,
 * flushStale and cache:prune-stale-tags, with Laravel's tag key format
 * (`<prefix>tag:<name>:entries` sorted sets).
 */
final class TaggedCacheTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [Resp3ServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $node = ['host' => Env::host(), 'port' => Env::port(), 'database' => 0];

        $app['config']->set('database.redis', [
            'client' => 'resp3',
            'default' => $node,
            'tracked' => $node,
        ]);
        $app['config']->set('cache.default', 'redis');
        $app['config']->set('cache.stores.redis', [
            'driver' => 'resp3',
            'prefix' => 'r3tag:',
            'connection' => 'default',
            'lock_connection' => 'default',
        ]);
        $app['config']->set('cache.stores.tracked', [
            'driver' => 'resp3',
            'prefix' => 'r3tag:',
            'connection' => 'tracked',
            'lock_connection' => 'tracked',
            'client_tracking' => [
                'enabled' => true,
                'local_store' => 'array',
                'local_ttl' => 60,
            ],
        ]);
    }

    protected function setUp(): void
    {
        if (!extension_loaded('resp3')) {
            $this->markTestSkipped('ext-resp3 is not loaded');
        }
        if (!Env::reachable()) {
            $this->markTestSkipped('No Redis or Valkey reachable on '.Env::address());
        }

        parent::setUp();

        Cache::flush();
    }

    public function test_tags_returns_the_resp3_tagged_cache(): void
    {
        $tagged = Cache::tags(['a']);

        $this->assertInstanceOf(Resp3TaggedCache::class, $tagged);
        $this->assertInstanceOf(Resp3TagSet::class, $tagged->getTags());
    }

    public function test_put_and_get_through_tags(): void
    {
        $this->assertTrue(Cache::tags(['a', 'b'])->put('k', 'v', 60));
        Cache::tags(['a'])->forever('f', ['x' => 1]);

        $this->assertSame('v', Cache::tags(['a', 'b'])->get('k'));
        $this->assertSame(['x' => 1], Cache::tags(['a'])->get('f'));

        $redis = Redis::connection();
        $this->assertSame(1, $redis->command('EXISTS', ['r3tag:tag:a:entries']));
        $this->assertSame(1, $redis->command('EXISTS', ['r3tag:tag:b:entries']));
    }

    public function test_flush_removes_tagged_entries_and_the_tag_set_only(): void
    {
        Cache::put('untagged', 'stay', 60);
        Cache::tags(['a'])->put('one', 1, 60);
        Cache::tags(['a'])->forever('two', 2);
        Cache::tags(['b'])->put('other', 'kept', 60);

        $this->assertTrue(Cache::tags(['a'])->flush());

        $this->assertNull(Cache::tags(['a'])->get('one'));
        $this->assertNull(Cache::tags(['a'])->get('two'));
        $this->assertSame('kept', Cache::tags(['b'])->get('other'));
        $this->assertSame('stay', Cache::get('untagged'));
        $this->assertSame(0, Redis::connection()->command('EXISTS', ['r3tag:tag:a:entries']));
    }

    public function test_flush_keeps_the_reference_of_an_entry_tagged_during_the_flush(): void
    {
        Cache::tags(['a'])->put('one', 1, 60);
        Cache::tags(['a'])->forever('two', 2);

        // The first DEL runs after the entries to flush were read; a tagged
        // write landing right then must survive the flush with its tag
        // reference intact, so a later flush still finds it.
        $redis = Redis::connection();
        $redis->setEventDispatcher($this->app['events']);
        $written = false;
        $redis->listen(function (CommandExecuted $event) use (&$written): void {
            if ($written || strtoupper($event->command) !== 'DEL') {
                return;
            }
            $written = true;
            Cache::tags(['a'])->forever('late', 'v');
        });

        $this->assertTrue(Cache::tags(['a'])->flush());

        $this->assertTrue($written);
        $this->assertNull(Cache::tags(['a'])->get('one'));
        $this->assertNull(Cache::tags(['a'])->get('two'));
        $this->assertSame('v', Cache::tags(['a'])->get('late'));
        $this->assertNotNull($redis->command('ZSCORE', ['r3tag:tag:a:entries', Cache::tags(['a'])->taggedItemKey('late')]));
        $this->assertNull($redis->command('ZSCORE', ['r3tag:tag:a:entries', Cache::tags(['a'])->taggedItemKey('one')]));
        $this->assertNull($redis->command('ZSCORE', ['r3tag:tag:a:entries', Cache::tags(['a'])->taggedItemKey('two')]));
    }

    public function test_flush_keeps_the_reference_of_an_entry_rewritten_between_its_commands(): void
    {
        Cache::tags(['a'])->put('one', 1, 60);

        // Re-put a key of the chunk being flushed right after the first of
        // the two flush commands; its tag reference must survive, so a
        // second flush still finds and removes it.
        $redis = Redis::connection();
        $redis->setEventDispatcher($this->app['events']);
        $written = false;
        $redis->listen(function (CommandExecuted $event) use (&$written): void {
            if ($written || !in_array(strtoupper($event->command), ['DEL', 'ZREM'], true)) {
                return;
            }
            $written = true;
            Cache::tags(['a'])->put('one', 'again', 60);
        });

        $this->assertTrue(Cache::tags(['a'])->flush());

        $this->assertTrue($written);
        $itemKey = Cache::tags(['a'])->taggedItemKey('one');
        $this->assertNotNull($redis->command('ZSCORE', ['r3tag:tag:a:entries', $itemKey]));

        $this->assertTrue(Cache::tags(['a'])->flush());

        $this->assertNull(Cache::tags(['a'])->get('one'));
        $this->assertNull($redis->command('ZSCORE', ['r3tag:tag:a:entries', $itemKey]));
    }

    public function test_flush_handles_more_entries_than_one_scan_page(): void
    {
        $values = [];
        for ($i = 0; $i < 1500; $i++) {
            $values["many:{$i}"] = $i;
        }
        Cache::tags(['bulk'])->putMany($values, 60);

        Cache::tags(['bulk'])->flush();

        $this->assertNull(Cache::tags(['bulk'])->get('many:0'));
        $this->assertNull(Cache::tags(['bulk'])->get('many:1499'));
    }

    public function test_flush_stale_removes_expired_references_only(): void
    {
        Cache::tags(['a'])->put('live', 'v', 60);
        Cache::tags(['a'])->forever('eternal', 'v');
        $redis = Redis::connection();
        $redis->command('ZADD', ['r3tag:tag:a:entries', '1', 'stale-member']);

        $this->assertTrue(Cache::tags(['a'])->flushStale());

        $this->assertNull($redis->command('ZSCORE', ['r3tag:tag:a:entries', 'stale-member']));
        $this->assertSame(2, $redis->command('ZCARD', ['r3tag:tag:a:entries']));
    }

    public function test_prune_stale_tags_command_cleans_every_tag(): void
    {
        Cache::tags(['a'])->put('live', 'v', 60);
        Cache::tags(['b'])->put('live', 'v', 60);
        $redis = Redis::connection();
        $redis->command('ZADD', ['r3tag:tag:a:entries', '1', 'stale-a']);
        $redis->command('ZADD', ['r3tag:tag:b:entries', '1', 'stale-b']);

        $this->artisan('cache:prune-stale-tags', ['store' => 'redis'])->assertExitCode(0);

        $this->assertNull($redis->command('ZSCORE', ['r3tag:tag:a:entries', 'stale-a']));
        $this->assertNull($redis->command('ZSCORE', ['r3tag:tag:b:entries', 'stale-b']));
        $this->assertSame(1, $redis->command('ZCARD', ['r3tag:tag:a:entries']));
    }

    public function test_flush_drops_the_client_side_copy(): void
    {
        $store = Cache::store('tracked');
        $store->tags(['a'])->put('cached', 'v', 60);
        $this->assertSame('v', $store->tags(['a'])->get('cached'));

        $store->tags(['a'])->flush();

        $this->assertNull($store->tags(['a'])->get('cached'));
    }
}
