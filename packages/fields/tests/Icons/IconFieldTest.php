<?php

declare(strict_types=1);

namespace Preflow\Fields\Tests\Icons;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\TestCase;
use Preflow\Core\Application;
use Preflow\Core\Context\Contexts;
use Preflow\Core\Context\RenderContext;
use Preflow\Core\Context\SystemClock;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\FieldKinds;
use Preflow\Data\Schema\ColumnKind;
use Preflow\Data\TypeFieldDefinition;
use Preflow\Fields\FieldOptions;
use Preflow\Fields\FieldsServiceProvider;
use Preflow\Fields\Icons\IconSets;
use Preflow\Fields\Rules\ValidIcon;
use Preflow\Validation\ValidationContext;
use Preflow\Validation\ValidationException;
use Preflow\View\TemplateEngineInterface;

/**
 * The icon field (0.100) in an app without Folio: the sets come from config/icons.php, a save
 * refuses a name the set lacks, and the template function icon_svg() draws the inline SVG.
 */
final class IconFieldTest extends TestCase
{
    private string $dir;

    private ?Application $app = null;

    private int $renders = 0;

    private string $previousZone = 'UTC';

    protected function setUp(): void
    {
        $this->previousZone = date_default_timezone_get();
        $this->dir = sys_get_temp_dir() . '/fields_icon_' . bin2hex(random_bytes(4));
        $this->write('config/app.php', "<?php\nreturn ['name' => 'Fields', 'debug' => 1, 'engine' => 'twig', 'timezone' => 'UTC', 'key' => 'fields-app-test-key-0123456789abcdef'];\n");
        $this->write('config/providers.php', "<?php\nreturn [\\Preflow\\Fields\\FieldsServiceProvider::class];\n");
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data']], 'default' => 'json', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/models/feature.json', (string) json_encode([
            'key' => 'feature', 'table' => 'feature', 'storage' => 'json', 'id_field' => 'uuid',
            'fields' => ['title' => ['type' => 'string'], 'symbol' => ['type' => 'icon', 'set' => 'site'], 'other' => ['type' => 'icon']],
        ]));
        $this->write('resources/icons/building.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect x="3" y="1" width="10" height="14"/></svg>');
        $this->write('resources/icons/leaf.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6"/></svg>');
        $this->write('lib/icons/star.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><path d="M8 1 L10 6 H15 L11 9 L13 15 L8 11 L3 15 L5 9 L1 6 H6 Z"/></svg>');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
        Contexts::reset();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
    }

    public function test_icon_renders_the_inline_svg_with_its_class(): void
    {
        $this->icons();

        $html = $this->render('{{ icon_svg("building") }}|{{ icon_svg("star", "lib", "big") }}|[{{ icon_svg("nope") }}][{{ icon_svg("") }}][{{ icon_svg(none) }}][{{ icon_svg("star") }}]', ['none' => null]);
        [$building, $star, $empty] = explode('|', $html);

        $this->assertStringStartsWith('<svg ', $building);
        $this->assertStringContainsString(' class="pf-icon"', $building);
        $this->assertStringContainsString('aria-hidden="true" focusable="false"', $building);
        $this->assertStringContainsString('<rect x="3" y="1" width="10" height="14"/>', $building, 'markup, not escaped text');
        $this->assertStringContainsString(' class="pf-icon big"', $star);
        $this->assertSame('[][][][]', $empty, 'no markup for none, an unknown name, or a name of another set than the default');
    }

    public function test_the_function_is_icon_svg_so_a_sites_own_icon_function_does_not_clash(): void
    {
        $this->icons();
        $this->expectException(\Twig\Error\SyntaxError::class);
        $this->expectExceptionMessage('Unknown "icon" function');
        $this->render('{{ icon("building") }}', []);
    }

    public function test_a_save_refuses_a_name_the_set_lacks(): void
    {
        $this->icons();
        $dm = $this->app()->container()->get(DataManager::class);
        $def = $dm->getTypeRegistry()->get('feature');

        $this->assertSame(ColumnKind::Text, $dm->fieldKinds()->columnKindOf($def->fields['symbol']));
        try {
            $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'f1', 'title' => 'A', 'symbol' => 'nope', 'other' => 'star']));
            $this->fail('saved an icon the set lacks');
        } catch (ValidationException $e) {
            $this->assertSame([
                'symbol' => ['The icon set has no icon "nope"; choose one of its icons.'],
                'other' => ['The icon set has no icon "star"; choose one of its icons.'],
            ], $e->errors(), '"other" uses the first set, which has no star');
        }
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'f2', 'title' => 'B', 'symbol' => 'building', 'other' => '']));
        $saved = $dm->findType('feature', 'f2');
        $this->assertSame('building', $saved?->get('symbol'));
        $this->assertEmpty($saved?->get('other'), 'no icon');
    }

    public function test_without_icons_config_there_is_no_set_and_a_chosen_icon_is_refused(): void
    {
        $sets = $this->app()->container()->get(IconSets::class);
        $this->assertNull($sets->get());
        $this->assertSame([], $sets->names());

        $dm = $this->app()->container()->get(DataManager::class);
        $def = $dm->getTypeRegistry()->get('feature');
        try {
            $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'f1', 'symbol' => 'building']));
            $this->fail('saved an icon without a set');
        } catch (ValidationException $e) {
            $this->assertSame(['symbol' => ['No icon set is configured.']], $e->errors());
        }
        $dm->saveType(DynamicRecord::fromArray($def, ['uuid' => 'f2', 'symbol' => '']));
        $this->assertSame('', $this->render('{{ icon_svg("building") }}', []));
    }

    public function test_the_rule_names_a_set_that_is_not_configured(): void
    {
        $sets = IconSets::fromConfig(['sets' => ['site' => 'resources/icons']], $this->dir);
        $context = new ValidationContext('symbol', []);

        $this->assertTrue((new ValidIcon($sets, 'site'))->validate('leaf', $context));
        $this->assertTrue((new ValidIcon($sets, 'site'))->validate(null, $context));
        $this->assertTrue((new ValidIcon($sets, 'site'))->validate('', $context));
        $this->assertSame('The icon set has no icon "nope"; choose one of its icons.', (string) (new ValidIcon($sets, 'site'))->validate('nope', $context));
        $this->assertSame('The icon set "lib" is not configured; name it in config/icons.php.', (string) (new ValidIcon($sets, 'lib'))->validate('star', $context));
        $this->assertSame('No icon set is configured.', (string) (new ValidIcon(IconSets::fromConfig(null, $this->dir), null))->validate('star', $context));
    }

    public function test_the_kind_checks_an_icon_field_of_a_block_as_of_a_type(): void
    {
        // A block field reaches the same rules through FieldKinds::rulesOf() (BlockValueChecks).
        $kinds = new FieldKinds();
        FieldsServiceProvider::registerKinds($kinds, iconSets: fn (): IconSets => IconSets::fromConfig(['sets' => ['site' => 'resources/icons', 'lib' => 'lib/icons']], $this->dir));
        $rules = $kinds->rulesOf(new TypeFieldDefinition('symbol', 'icon', config: ['set' => 'lib']));

        $this->assertCount(1, $rules);
        $this->assertTrue($rules[0]->validate('star', new ValidationContext('symbol', [])));
        $this->assertSame('The icon set has no icon "leaf"; choose one of its icons.', (string) $rules[0]->validate('leaf', new ValidationContext('symbol', [])));
        $this->assertSame('building', $kinds->valueOf(new TypeFieldDefinition('symbol', 'icon'))->toStored(' building ', new TypeFieldDefinition('symbol', 'icon')));
    }

    public function test_the_field_options_are_checked(): void
    {
        FieldOptions::check('icon', ['set' => 'site']);
        foreach ([[['set' => 3], '"set"'], [['translatable' => true], 'cannot be translatable'], [['icon' => ['set' => 'site']], 'top level']] as [$config, $message]) {
            try {
                FieldOptions::check('icon', $config);
                $this->fail('accepted ' . json_encode($config));
            } catch (\LogicException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    private function icons(): void
    {
        $this->write('config/icons.php', "<?php\nreturn ['sets' => ['site' => 'resources/icons', 'lib' => 'lib/icons']];\n");
    }

    private function write(string $rel, string $content): void
    {
        $path = $this->dir . '/' . $rel;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, $content);
    }

    private function app(): Application
    {
        if ($this->app === null) {
            $this->app = Application::create($this->dir);
            $this->app->boot();
        }

        return $this->app;
    }

    /** @param array<string, mixed> $context */
    private function render(string $template, array $context): string
    {
        $name = 'page' . ++$this->renders . '.twig';
        $this->write($name, $template);
        $app = $this->app();

        return Contexts::run(
            RenderContext::fromRequest(new ServerRequest('GET', '/'), $app->site(), new SystemClock())->in('en'),
            static fn (): string => $app->container()->get(TemplateEngineInterface::class)->render($name, $context),
        );
    }
}
