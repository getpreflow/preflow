<?php

declare(strict_types=1);

namespace Preflow\Analytics\Export;

/**
 * CSV as RFC 4180 writes it (comma, CRLF, a cell with a comma, quote or line break in quotes,
 * quotes doubled), in UTF-8.
 *
 * A text cell that starts with =, +, -, @, a tab or a carriage return gets a leading ' : a
 * spreadsheet would read it as a formula (a path or a referrer is whatever a visitor sent). A
 * number is data and stays as it is.
 *
 * @since 0.107.0
 */
final class Csv
{
    /** @param list<string|int|null> $cells */
    public static function line(array $cells): string
    {
        $out = [];
        foreach ($cells as $cell) {
            $text = (string) $cell;
            if (is_string($cell) && $text !== '' && strpbrk($text[0], "=+-@\t\r") !== false) {
                $text = "'" . $text;
            }
            $out[] = strpbrk($text, ",\"\r\n") !== false ? '"' . str_replace('"', '""', $text) . '"' : $text;
        }

        return implode(',', $out) . "\r\n";
    }

    /**
     * The header, then a line per row, one at a time (the rows are read as they are asked for).
     *
     * @param list<string> $header
     * @param iterable<array<string, string|int|null>> $rows
     * @return \Generator<int, string>
     */
    public static function stream(array $header, iterable $rows): \Generator
    {
        yield self::line($header);
        foreach ($rows as $row) {
            yield self::line(array_values($row));
        }
    }
}
