<?php declare(strict_types=1);

namespace Resp3\Laravel\Tracking;

use APCUIterator;
use RuntimeException;

/**
 * APCu-backed local store for PHP-FPM with persistent connections.
 *
 * A persistent socket outlives the request, so the server keeps tracking
 * keys for it and the next request on the same worker can keep using the
 * entries after it has applied the invalidations queued on the socket.
 * Entries are keyed by $scope (an HMAC over the server connection config and
 * the tracking config, keyed with the app key; see ClientSideCache) and the
 * namespace (`pid:HELLO id`), so workers never read each other's entries.
 * The namespace last used by this worker is remembered in APCu; switching
 * to another one drops the old entries.
 *
 * The scope is not a secret from other code in the same APCu segment: APCu
 * is shared by everything under one PHP-FPM master, and any of it can list
 * the entry names and read the values (stock ApcStore has the same limit).
 * Use this store only when one FPM master serves one app. With a $secret
 * each value carries an HMAC over a fixed label, its entry name and value,
 * keyed with that secret; an entry that fails the check is dropped and read
 * as a miss. Other code in the segment cannot forge values or move them to
 * another entry, but it can read and delete entries and replay an earlier
 * value of the same entry (the tag has no freshness). The namespace marker
 * is unsigned, so such code can also force this scope's entries to be
 * dropped (availability only).
 *
 * APCu enforces its own memory limit; $ttl caps the age of an entry in
 * seconds (0 disables the cap).
 */
final class ApcuLocalStore implements LocalStore
{
    private const TAG_BYTES = 32;

    private const UNSIGNED_PREFIX = 'resp3ct:';

    private const SIGNED_PREFIX = 'resp3ct:v2:';

    /** Domain separation: the app key also derives the scope. */
    private const TAG_LABEL = 'resp3ct-value-v1';

    private ?string $namespace = null;

    private string $entryPrefix = '';

    public function __construct(
        private readonly string $scope,
        private readonly int $ttl = 60,
        #[\SensitiveParameter] private readonly string $secret = '',
    ) {
        if (!self::available()) {
            throw new RuntimeException('ApcuLocalStore needs the apcu extension enabled (apc.enable_cli=1 on the CLI).');
        }
    }

    public static function available(): bool
    {
        return extension_loaded('apcu') && function_exists('apcu_enabled') && apcu_enabled();
    }

    public function get(string $key): ?string
    {
        if ($this->namespace === null) {
            return null;
        }

        $name = $this->entryPrefix.$key;
        $value = apcu_fetch($name, $found);
        if (!$found || !is_string($value)) {
            return null;
        }
        if ($this->secret === '') {
            return $value;
        }

        $payload = substr($value, self::TAG_BYTES);
        if (strlen($value) < self::TAG_BYTES || !hash_equals($this->tag($name, $payload), substr($value, 0, self::TAG_BYTES))) {
            apcu_delete($name);
            return null;
        }

        return $payload;
    }

    public function set(string $key, string $value, ?int $ttlSeconds = null): void
    {
        if ($this->namespace === null) {
            return;
        }

        $ttl = ArrayLocalStore::lifetime($this->ttl, $ttlSeconds);
        if ($ttl < 0) {
            apcu_delete($this->entryPrefix.$key);
            return;
        }

        $name = $this->entryPrefix.$key;
        apcu_store($name, $this->secret === '' ? $value : $this->tag($name, $value).$value, $ttl);
    }

    public function delete(string $key): void
    {
        if ($this->namespace !== null) {
            apcu_delete($this->entryPrefix.$key);
        }
    }

    public function clear(): void
    {
        if ($this->namespace !== null) {
            self::deletePrefix($this->entryPrefix);
        }
    }

    public function namespace(): ?string
    {
        return $this->namespace;
    }

    public function useNamespace(string $namespace): void
    {
        if ($namespace === $this->namespace) {
            return;
        }

        $marker = 'resp3ct-ns:'.$this->scope.':'.getmypid();
        $previous = apcu_fetch($marker, $found);
        if ($found && is_string($previous) && $previous !== $namespace) {
            // The marker is shared across versions: drop both entry formats.
            self::deletePattern('/^resp3ct:(v2:)?'.preg_quote($this->scope.':'.$previous.':', '/').'/s');
        }
        if ($this->namespace !== null && $this->namespace !== $previous) {
            self::deletePrefix($this->entryPrefix);
        }

        apcu_store($marker, $namespace);
        $this->namespace = $namespace;
        $this->entryPrefix = $this->prefixFor($namespace);
    }

    /**
     * Signed entries carry a versioned prefix: a v0.7.0 worker sharing the
     * segment during a rolling deploy reads `resp3ct:` names as plain values
     * and must never see a tag plus value. Unsigned entries keep the v0.7.0
     * name, since their format did not change.
     */
    private function prefixFor(string $namespace): string
    {
        return ($this->secret === '' ? self::UNSIGNED_PREFIX : self::SIGNED_PREFIX).$this->scope.':'.$namespace.':';
    }

    private function tag(string $name, string $value): string
    {
        return hash_hmac('sha256', self::TAG_LABEL."\0".$name."\0".$value, $this->secret, true);
    }

    private static function deletePrefix(string $prefix): void
    {
        self::deletePattern('/^'.preg_quote($prefix, '/').'/s');
    }

    private static function deletePattern(string $pattern): void
    {
        apcu_delete(new APCUIterator($pattern, APC_ITER_KEY));
    }
}
