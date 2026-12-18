<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Export;

use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Export\Csv;
use Preflow\Analytics\Export\CsvStream;

/** The CSV a table is exported as: RFC 4180, UTF-8, and no cell a spreadsheet would run as a formula. */
final class CsvTest extends TestCase
{
    /** Review focus 4. */
    public function test_csv_guards_formulas_and_quotes(): void
    {
        $this->assertSame(
            "\"'=HYPERLINK(\"\"http://x\"\")\",'+1,'-1,'@x,'\tTab,\"'\rCR\"\r\n",
            Csv::line(['=HYPERLINK("http://x")', '+1', '-1', '@x', "\tTab", "\rCR"]),
        );
        $this->assertSame("\"Zürich, \"\"Altstadt\"\"\",12,,plain\r\n", Csv::line(['Zürich, "Altstadt"', 12, null, 'plain']));
        $this->assertSame("\"two\nlines\",b\r\n", Csv::line(["two\nlines", 'b']));
    }

    public function test_numbers_are_not_guarded_and_a_negative_number_cell_is_an_int(): void
    {
        $this->assertSame("-5,0\r\n", Csv::line([-5, 0]), 'an int is data, not text a spreadsheet would read as a formula');
    }

    public function test_stream_yields_the_header_then_a_line_per_row(): void
    {
        $rows = (static function (): \Generator {
            yield ['name' => 'a', 'visitors' => 1];
            yield ['name' => 'b,c', 'visitors' => 2];
        })();

        $this->assertSame(["name,visitors\r\n", "a,1\r\n", "\"b,c\",2\r\n"], iterator_to_array(Csv::stream(['name', 'visitors'], $rows), false));
    }

    public function test_the_body_stream_pulls_from_the_generator_as_it_is_read(): void
    {
        $pulled = 0;
        $lines = (static function () use (&$pulled): \Generator {
            for ($i = 0; $i < 1000; $i++) {
                $pulled++;
                yield "line {$i}\r\n";
            }
        })();
        $body = new CsvStream($lines);

        $this->assertNull($body->getSize());
        $this->assertFalse($body->isSeekable());
        $this->assertSame(0, $pulled, 'nothing is pulled before it is read');
        $first = $body->read(16);
        $this->assertSame('line 0', substr($first, 0, 6));
        $this->assertLessThan(10, $pulled, 'the whole table is not pulled at once');
        $rest = '';
        while (!$body->eof()) {
            $rest .= $body->read(8192);
        }
        $this->assertSame(1000, $pulled);
        $this->assertSame(1000, substr_count($first . $rest, "\r\n"));
        $this->assertTrue($body->eof());
    }
}
