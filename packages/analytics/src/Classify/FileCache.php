<?php

declare(strict_types=1);

namespace Preflow\Analytics\Classify;

use DeviceDetector\Cache\CacheInterface;

/**
 * DeviceDetector's cache as PHP files in one directory (the provider gives it
 * storage/analytics/cache). DeviceDetector parses its YAML rules on first use, about 0.3 s of CPU
 * per fresh PHP process; with this cache a process includes the parsed rules instead, which
 * opcache keeps compiled. Each entry is `<?php return …;` written with var_export() to a temp file
 * and renamed into place, so a concurrent reader never sees half a file.
 *
 * The ids DeviceDetector gives carry its version, so an upgrade writes new entries; the old ones
 * are never read again (flushAll() deletes them). An id that is not a plain name ([A-Za-z0-9_-])
 * is not cached. A file that can't be read or written is a cache miss, never an error.
 *
 * @since 0.98.0
 */
final class FileCache implements CacheInterface
{
    /** @var array<string, mixed> the entries this instance read or wrote */
    private array $loaded = [];

    public function __construct(private readonly string $dir)
    {
    }

    public function fetch(string $id)
    {
        if (array_key_exists($id, $this->loaded)) {
            return $this->loaded[$id];
        }
        $path = $this->path($id);
        if ($path === null || !is_file($path)) {
            return false;
        }
        try {
            $data = (static fn (string $file): mixed => include $file)($path);
        } catch (\Throwable) {
            return false;
        }

        return $this->loaded[$id] = $data;
    }

    public function contains(string $id): bool
    {
        if (array_key_exists($id, $this->loaded)) {
            return true;
        }
        $path = $this->path($id);

        return $path !== null && is_file($path);
    }

    public function save(string $id, $data, int $lifeTime = 0): bool
    {
        $path = $this->path($id);
        if ($path === null) {
            return false;
        }
        $this->loaded[$id] = $data;
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            return false;
        }
        $temp = $path . '.tmp' . bin2hex(random_bytes(6));
        if (@file_put_contents($temp, '<?php return ' . var_export($data, true) . ";\n") === false) {
            return false;
        }
        if (!@rename($temp, $path)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    public function delete(string $id): bool
    {
        unset($this->loaded[$id]);
        $path = $this->path($id);

        return $path === null || !is_file($path) || @unlink($path);
    }

    public function flushAll(): bool
    {
        $this->loaded = [];
        $ok = true;
        foreach (glob($this->dir . '/*.php') ?: [] as $file) {
            $ok = @unlink($file) && $ok;
        }

        return $ok;
    }

    private function path(string $id): ?string
    {
        return preg_match('/^[A-Za-z0-9_-]{1,200}$/', $id) === 1 ? $this->dir . '/' . $id . '.php' : null;
    }
}
