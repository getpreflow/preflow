<?php

declare(strict_types=1);

namespace Preflow\Data\Tests;

require_once __DIR__ . '/ListValuesScenarios.php';

use PHPUnit\Framework\TestCase;
use Preflow\Data\DataManager;
use Preflow\Data\Driver\JsonFileDriver;

/** ListValuesScenarios on JSON files (lists stored as lists): the shape the SQL drivers match. */
final class JsonListValuesTest extends TestCase
{
    use ListValuesScenarios;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/json_list_values_' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->dm = new DataManager(['json' => new JsonFileDriver($this->dir)], 'json');
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    protected function storage(): string
    {
        return 'json';
    }
}
