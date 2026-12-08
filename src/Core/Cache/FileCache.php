<?php

declare(strict_types=1);

namespace Nikanzo\Core\Cache;

use Psr\SimpleCache\CacheInterface;

/**
 * PSR-16 file-based cache.
 *
 * Each entry is stored as a PHP file that returns a serialised array:
 *   ['expires' => int|null, 'value' => mixed]
 *
 * Controlled by env:
 *   NIKANZO_CACHE_PATH  – directory for cache files (default: var/cache/data)
 *   NIKANZO_CACHE_TTL   – default TTL in seconds (default: 3600)
 */
final class FileCache implements CacheInterface
{
    private string $directory;
    private int $defaultTtl;

    public function __construct(string $directory = '', int $defaultTtl = 0)
    {
        $this->directory  = rtrim($directory ?: ((string) getenv('NIKANZO_CACHE_PATH') ?: dirname(__DIR__, 3) . '/var/cache/data'), '/\\');
        $this->defaultTtl = $defaultTtl ?: (int) (getenv('NIKANZO_CACHE_TTL') ?: 3600);

        // a concurrent process may create the directory between the check and mkdir()
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(sprintf('Cache directory "%s" cannot be created', $this->directory));
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->validateKey($key);
        $file = $this->path($key);

        if (!is_file($file)) {
            return $default;
        }

        $entry = $this->load($file);

        // missing/foreign/corrupt entry (also: deleted by another process between is_file() and include)
        if ($entry === null) {
            return $default;
        }

        if ($entry['expires'] !== null && time() > $entry['expires']) {
            @unlink($file);
            $this->invalidateOpcache($file);

            return $default;
        }

        return $entry['value'];
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $this->validateKey($key);
        $seconds = $this->ttlToSeconds($ttl);

        // PSR-16: a zero or negative TTL means the item is already expired and MUST be deleted
        if ($seconds !== null && $seconds <= 0) {
            return $this->delete($key);
        }

        $expires = $seconds === null ? null : time() + $seconds;
        $entry   = ['expires' => $expires, 'value' => $value];
        $content = '<?php return ' . var_export($entry, true) . ';';

        $file = $this->path($key);
        // Write to a temp file and rename: readers (which `include` the entry) never see a truncated/partial file.
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($tmp, $content) === false) {
            return false;
        }
        if (!@rename($tmp, $file)) {
            @unlink($tmp);

            return false;
        }
        $this->invalidateOpcache($file);

        return true;
    }

    public function delete(string $key): bool
    {
        $this->validateKey($key);
        $file = $this->path($key);

        $ok = !is_file($file) || unlink($file);
        $this->invalidateOpcache($file);

        return $ok;
    }

    public function clear(): bool
    {
        $ok = true;
        // *.tmp: leftovers of a writer that died between write and rename
        foreach (array_merge(glob($this->directory . '/*.php') ?: [], glob($this->directory . '/*.tmp') ?: []) as $file) {
            $ok = @unlink($file) && $ok;
            $this->invalidateOpcache($file);
        }

        return $ok;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }

        return $result;
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        $ok = true;
        foreach ($values as $key => $value) {
            $ok = $this->set((string) $key, $value, $ttl) && $ok;
        }

        return $ok;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $ok = true;
        foreach ($keys as $key) {
            $ok = $this->delete($key) && $ok;
        }

        return $ok;
    }

    public function has(string $key): bool
    {
        return $this->get($key, $this) !== $this;
    }

    /**
     * Entries are written atomically (temp file + rename), so a reader sees the old or the new entry, never a partial one.
     * Anything that is not a well-formed entry is treated as a miss instead of an error.
     *
     * @return array{expires: int|null, value: mixed}|null
     */
    private function load(string $file): ?array
    {
        try {
            $entry = @include $file;
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($entry) || !array_key_exists('value', $entry)) {
            return null;
        }
        $expires = $entry['expires'] ?? null;
        if ($expires !== null && !is_int($expires)) {
            return null;
        }

        return ['expires' => $expires, 'value' => $entry['value']];
    }

    /** Entries are read with include; without this OPcache serves the previous value for up to opcache.revalidate_freq seconds. */
    private function invalidateOpcache(string $file): void
    {
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    private function path(string $key): string
    {
        return $this->directory . '/' . hash('sha256', $key) . '.php';
    }

    private function validateKey(string $key): void
    {
        if ($key === '' || strpbrk($key, '{}()/\\@:') !== false) {
            throw new InvalidArgumentException(sprintf('Invalid cache key: "%s"', $key));
        }
    }

    private function ttlToSeconds(null|int|\DateInterval $ttl): ?int
    {
        if ($ttl === null) {
            return $this->defaultTtl ?: null;
        }

        if ($ttl instanceof \DateInterval) {
            return (int) (new \DateTime())->add($ttl)->getTimestamp() - time();
        }

        return $ttl;
    }
}
