<?php

declare(strict_types=1);

namespace Preflow\Publishing\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Preflow\Data\DynamicRecord;
use Preflow\Publishing\LiveContent;
use Preflow\Publishing\PublishingTables;
use Preflow\Publishing\Tests\Fixtures\Search\LabelValue;

/**
 * The search text (0.95, "_search") of a publishing type that searches its values: the published
 * copies keep their own, so the site's search (LiveContent: published copies) finds a record by
 * its published words only; a word only in the working copy is found in the admin, not on the site.
 */
final class PublishedSearchTest extends PublishingAppTestCase
{
    /** @return array<string, array{string}> */
    public static function storages(): array
    {
        return ['JSON' => ['json'], 'SQLite' => ['sqlite']];
    }

    private function useStorage(string $storage): void
    {
        if ($storage === 'sqlite') {
            // The other types stay on JSON files; the page is on SQLite.
            $this->write('config/data.php', "<?php\nreturn [\n"
                . "'drivers' => ['json' => ['driver' => \\Preflow\\Data\\Driver\\JsonFileDriver::class, 'path' => __DIR__ . '/../storage/data'], 'sqlite' => ['path' => __DIR__ . '/../storage/site.sqlite']],\n"
                . "'default' => 'json', 'models_path' => __DIR__ . '/models', 'model_paths' => [" . var_export(__DIR__ . '/Fixtures', true) . "],\n];\n");
        }
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => $storage, 'publishing' => true, 'searchValues' => true,
            'fields' => ['title' => ['type' => 'string'], 'more' => ['type' => 'label']],
        ]));
        $this->reboot();
        $this->dm()->fieldKinds()->value('label', new LabelValue());
        if ($storage === 'sqlite') {
            @mkdir($this->dir . '/storage', 0777, true);
            $this->app()->container()->get(PublishingTables::class)->sync(); // the publishing.tables step of `preflow migrate`
        }
    }

    /** @return list<string> the ids the site's search finds (published copies) */
    private function onSite(string $term): array
    {
        return self::ids($this->app()->container()->get(LiveContent::class)->query('page')->searchLoose($term)->get()->items());
    }

    /** @return list<string> the ids the admin's search finds (working copies) */
    private function inAdmin(string $term): array
    {
        return self::ids($this->dm()->queryType('page')->searchLoose($term)->get()->items());
    }

    /** @param iterable<mixed> $records @return list<string> */
    private static function ids(iterable $records): array
    {
        $ids = [];
        foreach ($records as $record) {
            if ($record instanceof DynamicRecord) {
                $ids[] = (string) $record->getId();
            }
        }

        return $ids;
    }

    #[DataProvider('storages')]
    public function test_published_copy_is_found_by_its_published_words(string $storage): void
    {
        $this->useStorage($storage);
        $this->publisher()->publish($this->working('page', 'p1', ['title' => 'Tours', 'more' => ['href' => '/a', 'label' => 'Lighthouse tickets']]), null);
        $this->assertSame(['p1'], $this->onSite('lighthouse'), 'the published copy keeps its own search text');

        // A draft word: only in the working copy.
        $this->working('page', 'p1', ['title' => 'Tours', 'more' => ['href' => '/a', 'label' => 'Pelican cruise']]);
        $this->assertSame(['p1'], $this->inAdmin('pelican'));
        $this->assertSame([], $this->onSite('pelican'), 'a draft word is not found on the site');
        $this->assertSame(['p1'], $this->onSite('lighthouse'), 'the site finds the published words');

        $this->publisher()->publish($this->stored('page', 'p1'), null);
        $this->assertSame(['p1'], $this->onSite('pelican'), 'published: found');
        $this->assertSame([], $this->onSite('lighthouse'), 'the old words are gone with the old copy');
    }
}
