<?php

declare(strict_types=1);

namespace Preflow\Analytics\Tests\Classify;

use DeviceDetector\Cache\CacheInterface;
use PHPUnit\Framework\TestCase;
use Preflow\Analytics\Classify\AiAgents;
use Preflow\Analytics\Classify\Classifier;
use Preflow\Analytics\Classify\FileCache;

/** DeviceDetector's parsed rules are kept as PHP files, so a fresh process reads them instead of the YAML. */
final class FileCacheTest extends TestCase
{
    private const string CHROME = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    private const array BROWSER = ['accept' => 'text/html', 'accept-language' => 'de-CH'];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/analytics_dd_cache_' . bin2hex(random_bytes(4)) . '/cache';
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg(dirname($this->dir)));
    }

    /** A cache that counts what DeviceDetector asks of the one it wraps. */
    private static function spy(CacheInterface $inner): CacheInterface
    {
        return new class ($inner) implements CacheInterface {
            public int $saves = 0;
            public int $hits = 0;

            public function __construct(private readonly CacheInterface $inner)
            {
            }

            public function fetch(string $id)
            {
                $data = $this->inner->fetch($id);
                if ($data !== false) {
                    $this->hits++;
                }

                return $data;
            }

            public function contains(string $id): bool
            {
                return $this->inner->contains($id);
            }

            public function save(string $id, $data, int $lifeTime = 0): bool
            {
                $this->saves++;

                return $this->inner->save($id, $data, $lifeTime);
            }

            public function delete(string $id): bool
            {
                return $this->inner->delete($id);
            }

            public function flushAll(): bool
            {
                return $this->inner->flushAll();
            }
        };
    }

    public function test_a_second_classifier_reads_the_rules_the_first_one_parsed(): void
    {
        $first = self::spy(new FileCache($this->dir));
        $class = (new Classifier(new AiAgents(), cache: $first))->classify(self::CHROME, self::BROWSER, null);
        $this->assertSame('visitor', $class->class);
        $this->assertSame('Chrome', $class->browser);
        $this->assertGreaterThan(0, $first->saves, 'the first one parses and saves');
        $files = glob($this->dir . '/*.php') ?: [];
        $this->assertNotEmpty($files);
        $this->assertSame([], glob($this->dir . '/*.tmp*') ?: [], 'written through a temp file, renamed into place');

        $second = self::spy(new FileCache($this->dir));
        $again = (new Classifier(new AiAgents(), cache: $second))->classify(self::CHROME, self::BROWSER, null);

        $this->assertEquals($class, $again);
        $this->assertSame(0, $second->saves, 'nothing parsed again');
        $this->assertGreaterThan(0, $second->hits);
    }

    public function test_entries_are_php_files_that_return_the_data(): void
    {
        $cache = new FileCache($this->dir);
        $this->assertFalse($cache->fetch('missing'));
        $this->assertFalse($cache->contains('missing'));

        $this->assertTrue($cache->save('DeviceDetector-6regexes-bots', [['regex' => 'a\'b', 'name' => "x\ny"]]));

        $this->assertSame([['regex' => 'a\'b', 'name' => "x\ny"]], (new FileCache($this->dir))->fetch('DeviceDetector-6regexes-bots'));
        $this->assertSame([['regex' => 'a\'b', 'name' => "x\ny"]], require $this->dir . '/DeviceDetector-6regexes-bots.php');
        $this->assertTrue($cache->delete('DeviceDetector-6regexes-bots'));
        $this->assertFalse((new FileCache($this->dir))->contains('DeviceDetector-6regexes-bots'));
    }

    public function test_an_id_that_is_not_a_plain_name_is_not_cached(): void
    {
        $cache = new FileCache($this->dir);

        $this->assertFalse($cache->save('../escape', ['x']));
        $this->assertFalse($cache->fetch('../escape'));
        $this->assertFileDoesNotExist(dirname($this->dir) . '/escape.php');
    }
}
