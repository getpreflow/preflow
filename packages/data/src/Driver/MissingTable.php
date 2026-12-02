<?php

declare(strict_types=1);

namespace Preflow\Data\Driver;

/**
 * Which table a failure says does not exist, if any: the one place that answers it. Looks
 * through $e and its previous exceptions for a \PDOException; a dialect that has
 * DetectsMissingTable decides, otherwise the messages SQLite ("no such table: t"), MySQL
 * ("Table 'db.t' doesn't exist") and PostgreSQL ('relation "t" does not exist') give.
 *
 * @since 0.99.3
 */
final class MissingTable
{
    /** The missing table's name (without a schema or database prefix), or null when $e is about something else. */
    public static function of(\Throwable $e, ?Dialect $dialect = null): ?string
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if (!$cause instanceof \PDOException) {
                continue;
            }

            return $dialect instanceof DetectsMissingTable ? $dialect->missingTable($cause) : self::fromMessage($cause->getMessage());
        }

        return null;
    }

    /** The table named in a known "no such table" message, or null. */
    public static function fromMessage(string $message): ?string
    {
        $patterns = [
            '/no such table:\s*(?:\w+\.)?(\w+)/i',                         // SQLite
            '/Table [\'"`](?:[^\'"`.]+\.)?([^\'"`.]+)[\'"`] doesn.t exist/i', // MySQL (1146, 42S02)
            '/relation "(?:\w+\.)?(\w+)" does not exist/i',                  // PostgreSQL (42P01)
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message, $m) === 1) {
                return $m[1];
            }
        }

        return null;
    }
}
