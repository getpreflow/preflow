<?php

declare(strict_types=1);

namespace Preflow\Core\Tests;

use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;

/** app/Components is scanned in name order, so the boot manifest does not depend on the file system's listing order. */
final class ComponentDiscoveryOrderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/preflow_scanorder_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/app/Components', 0777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    public function test_components_are_discovered_in_name_order(): void
    {
        // Created in the order b, a, c (c inside a group directory, which sorts last).
        foreach (['ScanOrderB' => 'ScanOrderB', 'ScanOrderA' => 'ScanOrderA', 'ZGroup/ScanOrderC' => 'ScanOrderC'] as $path => $name) {
            $namespace = 'App\\Components\\' . str_replace('/', '\\', $path);
            $file = $this->dir . '/app/Components/' . $path . '/' . $name . '.php';
            mkdir(dirname($file), 0777, true);
            file_put_contents($file, "<?php\nnamespace {$namespace};\nfinal class {$name} {}\n");
            require_once $file;
        }

        $app = Application::create($this->dir);
        $discover = new \ReflectionMethod($app, 'discoverComponents');

        $this->assertSame(['ScanOrderA', 'ScanOrderB', 'ScanOrderC'], array_keys($discover->invoke($app)));
    }

    public function test_an_unreadable_component_directory_is_refused_naming_it(): void
    {
        mkdir($this->dir . '/app/Components/Locked', 0777, true);
        chmod($this->dir . '/app/Components/Locked', 0000);
        if (is_readable($this->dir . '/app/Components/Locked')) {
            chmod($this->dir . '/app/Components/Locked', 0777);
            $this->markTestSkipped('Directory permissions are not enforced here (running as root).');
        }
        $app = Application::create($this->dir);

        try {
            $this->expectException(\UnexpectedValueException::class);
            $this->expectExceptionMessage('Locked');
            (new \ReflectionMethod($app, 'discoverComponents'))->invoke($app);
        } finally {
            chmod($this->dir . '/app/Components/Locked', 0777);
        }
    }
}
