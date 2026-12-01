<?php

declare(strict_types=1);

namespace Preflow\Data\Driver;

use Preflow\Data\RunsSql;

/**
 * Opens an SQLite file as a storage of its own, for a package that keeps its rows apart from the
 * site's database (its own file under storage/): the same driver the 'sqlite' entry of
 * config/data.php builds, without the debug collector. The parent folder is created when missing;
 * the connection opens on the first query.
 *
 * @since 0.98.0
 */
final class SqliteFile
{
    /** @param string $path a file path, or a DSN that starts with "sqlite:" */
    public static function open(string $path): RunsSql
    {
        return self::driver($path);
    }

    /**
     * The driver for $path, with the parent folder created; the collector records its queries.
     *
     * @internal Application builds the 'sqlite' entry of config/data.php with it.
     */
    public static function driver(string $path, ?\Preflow\Core\Debug\DebugCollector $collector = null): SqliteDriver
    {
        $file = str_starts_with($path, 'sqlite:') ? substr($path, 7) : $path;
        $dir = dirname($file);
        if ($file !== ':memory:' && $file !== '' && !is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $dsn = str_starts_with($path, 'sqlite:') ? $path : 'sqlite:' . $path;

        return new SqliteDriver(static fn (): \PDO => \PDO::connect($dsn), $collector);
    }
}
