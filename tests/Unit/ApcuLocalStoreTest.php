<?php declare(strict_types=1);

namespace Resp3\Laravel\Tests\Unit;

use APCUIterator;
use PHPUnit\Framework\TestCase;
use Resp3\Laravel\Tracking\ApcuLocalStore;
use Resp3\Laravel\Tracking\ClientSideCache;
use Resp3\Laravel\Tracking\TrackingConfig;

/**
 * The APCu local store: other code in the same APCu segment can list the
 * entry names, so with a secret a planted or altered value must read as a
 * miss. Without a secret the stored value stays the plain string. The store
 * choice tests run without the extension.
 */
final class ApcuLocalStoreTest extends TestCase
{
    protected function setUp(): void
    {
        if (ApcuLocalStore::available()) {
            apcu_delete(new APCUIterator('/^resp3ct(-ns|:v2)?:unit-scope/', APC_ITER_KEY));
        }
    }

    protected function tearDown(): void
    {
        if (ApcuLocalStore::available()) {
            apcu_delete(new APCUIterator('/^resp3ct(-ns|:v2)?:unit-scope/', APC_ITER_KEY));
        }
    }

    // ------------------------------------------------------------------ store choice

    public function test_auto_does_not_pick_apcu_without_a_scope_secret(): void
    {
        $config = TrackingConfig::fromArray(['local_store' => 'auto']);

        $this->assertFalse(ClientSideCache::usesApcu($config, true, true));
    }

    public function test_auto_picks_apcu_with_a_scope_secret(): void
    {
        $config = TrackingConfig::fromArray(['local_store' => 'auto'], 'app-key');

        $this->assertTrue(ClientSideCache::usesApcu($config, true, true));
        $this->assertFalse(ClientSideCache::usesApcu($config, false, true), 'not persistent');
        $this->assertFalse(ClientSideCache::usesApcu($config, true, false), 'apcu unavailable');
    }

    public function test_an_explicit_apcu_store_is_kept_without_a_scope_secret(): void
    {
        // Disabled, so the config skips its apcu extension check.
        $config = TrackingConfig::fromArray(['local_store' => 'apcu']);

        $this->assertTrue(ClientSideCache::usesApcu($config, true, true));
    }

    // ------------------------------------------------------------------ signed values

    public function test_a_stored_value_round_trips_with_a_secret(): void
    {
        $store = $this->store('s3cret');
        $store->set('a', 'one');

        $this->assertSame('one', $store->get('a'));
        $this->assertSame('one', $this->store('s3cret')->get('a'));
    }

    public function test_a_value_planted_under_a_listed_entry_name_reads_as_a_miss(): void
    {
        $store = $this->store('s3cret');
        $store->set('a', 'one');

        $name = $this->entryName('a');
        apcu_store($name, 'planted');

        $this->assertNull($store->get('a'));
        $this->assertFalse(apcu_exists($name));
    }

    public function test_a_value_with_a_tag_from_another_secret_reads_as_a_miss(): void
    {
        $this->store('other')->set('a', 'planted');
        $name = $this->entryName('a');

        $this->assertNull($this->store('s3cret')->get('a'));
        $this->assertFalse(apcu_exists($name));
    }

    public function test_a_tagged_value_moved_to_another_key_reads_as_a_miss(): void
    {
        $store = $this->store('s3cret');
        $store->set('a', 'one');

        apcu_store('resp3ct:v2:unit-scope:ns:b', apcu_fetch($this->entryName('a')));

        $this->assertNull($store->get('b'));
    }

    public function test_without_a_secret_the_stored_value_is_the_plain_string(): void
    {
        $store = $this->store('');
        $store->set('a', 'one');

        $this->assertSame('one', apcu_fetch($this->entryName('a', signed: false)));
        $this->assertSame('one', $store->get('a'));
    }

    // ------------------------------------------------------------------ rolling deploy

    public function test_a_signed_value_is_not_stored_under_the_unsigned_entry_name(): void
    {
        // v0.7.0 workers sharing the segment read that name as a plain value.
        $this->store('s3cret')->set('a', 'one');

        $this->assertFalse(apcu_exists('resp3ct:unit-scope:ns:a'));
        $this->assertSame('one', $this->store('s3cret')->get('a'));
    }

    public function test_a_signed_store_never_reads_an_unsigned_entry(): void
    {
        $this->requireApcu();

        apcu_store('resp3ct:unit-scope:ns:a', 'plain');

        $this->assertNull($this->store('s3cret')->get('a'));
    }

    public function test_switching_namespace_drops_the_previous_entries_of_both_formats(): void
    {
        $this->requireApcu();

        apcu_store('resp3ct-ns:unit-scope:'.getmypid(), 'old');
        apcu_store('resp3ct:unit-scope:old:a', 'unsigned');
        apcu_store('resp3ct:v2:unit-scope:old:b', 'signed');

        $this->store('s3cret');

        $this->assertFalse(apcu_exists('resp3ct:unit-scope:old:a'));
        $this->assertFalse(apcu_exists('resp3ct:v2:unit-scope:old:b'));
    }

    public function test_clear_and_delete_remove_signed_entries(): void
    {
        $store = $this->store('s3cret');
        $store->set('a', 'one');
        $store->set('b', 'two');

        $store->delete('a');
        $this->assertFalse(apcu_exists('resp3ct:v2:unit-scope:ns:a'));

        $store->clear();
        $this->assertFalse(apcu_exists('resp3ct:v2:unit-scope:ns:b'));
    }

    private function requireApcu(): void
    {
        if (!extension_loaded('apcu') || !ini_get('apc.enable_cli') || !ApcuLocalStore::available()) {
            $this->markTestSkipped('apcu is not loaded or apc.enable_cli is off');
        }
    }

    private function store(string $secret): ApcuLocalStore
    {
        $this->requireApcu();

        // A second store on the same scope must see the first one's entries:
        // clean up in setUp and tearDown, never here.
        $store = new ApcuLocalStore('unit-scope', 60, $secret);
        $store->useNamespace('ns');

        return $store;
    }

    private function entryName(string $key, bool $signed = true): string
    {
        $prefix = $signed ? 'resp3ct:v2:' : 'resp3ct:';
        $names = [];
        foreach (new APCUIterator('/^'.preg_quote($prefix.'unit-scope:ns:'.$key, '/').'$/', APC_ITER_KEY) as $entry) {
            $names[] = $entry['key'];
        }
        $this->assertCount(1, $names, 'entry name is listable from the segment');

        return $names[0];
    }
}
