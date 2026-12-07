<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Transfer;

use PHPUnit\Framework\TestCase;
use Preflow\Core\Context\Contexts;
use Preflow\Testing\ContextFactory;
use Preflow\Data\DataManager;
use Preflow\Folio\Tests\Support\PublishingScaffold;
use Preflow\Folio\Transfer\ContentSet;
use Preflow\Folio\Transfer\Exporter;
use Preflow\Folio\Transfer\Importer;
use Preflow\Folio\Transfer\TarWriter;
use Preflow\Folio\Transfer\TransferException;

final class ExportImportTest extends TestCase
{
    use PublishingScaffold;

    protected function setUp(): void
    {
        $this->scaffoldPublishing();
        $post = $this->working('post', 'p1', ['title' => ['en' => 'Hello'], 'slug' => ['en' => 'hello']]);
        $this->publisher()->publish($post, 'tester');
        $this->working('site', 'site', ['tagline' => ['en' => 'Live tagline'], '_updated_at' => '2026-10-01T00:00:00+00:00']);
        // In the canonical order an import writes (0.78: the type's fields, then the id), so a round trip gives the same bytes.
        $this->driver()->save('folio_assets', 'a1', ['path' => '2026/10/a1.jpg', 'mime' => 'image/jpeg', 'uuid' => 'a1', '_updated_at' => '2026-10-01T00:00:00+00:00']);
        $this->driver()->save('user_tokens', 't1', ['uuid' => 't1', 'name' => 'not content']);
        $this->put('public/media/2026/10/a1.jpg', 'JPEGBYTES');
        $this->put('public/media/2026/10/a1-480.webp', 'WEBP');
        $this->put('storage/uploads/2025/01/old.pdf', 'PDF');
    }

    protected function tearDown(): void
    {
        $this->removeScaffold();
    }

    private function driver(): \Preflow\Data\StorageDriver
    {
        return $this->app()->container()->get(DataManager::class)->driver('json');
    }

    private function put(string $rel, string $bytes): void
    {
        @mkdir(dirname($this->dir . '/' . $rel), 0777, true);
        file_put_contents($this->dir . '/' . $rel, $bytes);
    }

    /** @return resource */
    private function export(string $only = 'all')
    {
        $app = $this->app();
        $s = fopen('php://temp', 'w+b');
        (new Exporter(ContentSet::fromApp($app), $app->container()->get(DataManager::class)))->export($s, $only);
        rewind($s);

        return $s;
    }

    private function import($stream, string $only = 'all'): array
    {
        $app = $this->app();
        $importer = new Importer(ContentSet::fromApp($app), $app->container()->get(DataManager::class));
        $plan = $importer->read($stream, $only);
        try {
            $summary = $plan->summary();
            $importer->apply($plan);
        } finally {
            $plan->cleanup();
        }

        return $summary;
    }

    /** @return array<string, string> rel path => bytes, for everything content-like under the app */
    private function snapshot(): array
    {
        $out = [];
        foreach (['storage/data', 'public/media', 'storage/uploads'] as $root) {
            $dir = $this->dir . '/' . $root;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (str_starts_with($f->getFilename(), '.')) {
                    continue; // the JSON driver's own files (a type's .lock), never exported
                }
                $out[substr($f->getPathname(), strlen($this->dir) + 1)] = $root === 'storage/data'
                    ? json_encode(json_decode((string) file_get_contents($f->getPathname()), true))
                    : (string) file_get_contents($f->getPathname());
            }
        }
        ksort($out);

        return $out;
    }

    private function wipe(string $rel): void
    {
        $dir = $this->dir . '/' . $rel;
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
    }

    public function test_private_media_travels_with_its_records(): void
    {
        $this->driver()->save('folio_assets', 'p1', ['uuid' => 'p1', 'path' => '2026/10/p1.pdf', 'mime' => 'application/pdf', 'private' => 1]);
        $this->put('storage/private-media/2026/10/p1.pdf', 'PRIVATEPDF');
        $archive = $this->export();

        $this->wipe('storage/private-media');
        $this->driver()->delete('folio_assets', 'p1', 'uuid');
        $summary = $this->import($archive);

        $this->assertSame('PRIVATEPDF', file_get_contents($this->dir . '/storage/private-media/2026/10/p1.pdf'));
        $this->assertSame(true, $this->driver()->findOne('folio_assets', 'p1')['private'] ?? null, 'a yes/no value as a JSON file holds it (0.78)');
        $this->assertFileDoesNotExist($this->dir . '/public/media/2026/10/p1.pdf');
        $this->assertSame(['added' => [], 'changed' => [], 'removed' => []], $summary['media']);
    }

    public function test_assets_in_the_bin_are_left_out_of_an_export(): void
    {
        $this->driver()->save('folio_assets', 'b1', ['uuid' => 'b1', 'path' => '2026/10/b1.jpg', 'mime' => 'image/jpeg', 'binned_at' => '2026-10-01T10:00:00+00:00']);
        $this->driver()->save('folio_assets', 'l1', ['uuid' => 'l1', 'path' => '2026/10/l1.jpg', 'mime' => 'image/jpeg', 'binned_at' => '']);
        $archive = $this->export('data');

        $this->wipe('storage/data/folio_assets');
        $this->import($archive, 'data');

        $this->assertNotNull($this->driver()->findOne('folio_assets', 'a1'), 'a record from before the bin travels');
        $this->assertNotNull($this->driver()->findOne('folio_assets', 'l1'), 'a live asset travels');
        $this->assertNull($this->driver()->findOne('folio_assets', 'b1'), 'a binned asset stays on its server');
    }

    public function test_a_local_asset_in_the_bin_survives_an_import_and_can_be_restored(): void
    {
        $this->write('config/media.php', "<?php\nreturn ['bin_dir' => " . var_export($this->dir . '/storage/media-bin', true) . "];\n");
        $archive = $this->export(); // made before the asset existed, like a pull from live
        $lib = $this->app()->container()->get(\Preflow\Media\MediaLibrary::class);
        $png = imagecreatetruecolor(10, 10);
        ob_start();
        imagepng($png);
        $bytes = (string) ob_get_clean();
        $f = new \Nyholm\Psr7\Factory\Psr17Factory();
        $asset = $lib->upload($f->createUploadedFile($f->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'binned.png'), null);
        $lib->delete($asset->id);
        $this->assertNotNull($lib->findBinned($asset->id));

        $summary = $this->import($archive);

        $this->assertNotContains($asset->id, $summary['tables']['folio_assets']['removed'] ?? []);
        $this->assertNotNull($this->driver()->findOne('folio_assets', 'a1'), 'the archive\'s own assets as before');
        $lib = $this->app()->container()->get(\Preflow\Media\MediaLibrary::class);
        $this->assertNotNull($lib->findBinned($asset->id), 'the binned record stays');
        $this->assertDirectoryExists($this->dir . '/storage/media-bin/' . $asset->id . '/files');
        $restored = $lib->restoreFromBin($asset->id);
        $this->assertSame($bytes, file_get_contents((string) $lib->file($restored)));
    }

    public function test_version_files_travel_and_an_archive_without_them_leaves_local_versions_alone(): void
    {
        $this->put('storage/media-versions/a1/v1.jpg', 'OLDJPEG');
        $archive = $this->export();

        $this->wipe('storage/media-versions');
        $summary = $this->import($archive);
        $this->assertSame(['a1/v1.jpg'], $summary['media-versions']['added']);
        $this->assertSame(['added' => [], 'changed' => [], 'removed' => []], $summary['private-media']);
        $this->assertSame('OLDJPEG', file_get_contents($this->dir . '/storage/media-versions/a1/v1.jpg'));
        $this->assertFileDoesNotExist($this->dir . '/public/media/a1/v1.jpg');

        // A current archive carries the root: a version only here is removed.
        $this->put('storage/media-versions/a1/v2.jpg', 'STRAY');
        $this->import($this->exportWithout('storage/media-versions/a1/v2.jpg'));
        $this->assertFileDoesNotExist($this->dir . '/storage/media-versions/a1/v2.jpg');

        // An archive from before versions names no "media-versions" root: local versions stay.
        $this->put('storage/media-versions/a1/v2.jpg', 'KEPT');
        $this->import($this->craft('media/2026/10/a1.jpg', 'JPEGBYTES'));
        $this->assertSame('KEPT', file_get_contents($this->dir . '/storage/media-versions/a1/v2.jpg'));
        $this->assertSame('OLDJPEG', file_get_contents($this->dir . '/storage/media-versions/a1/v1.jpg'));
    }

    public function test_version_files_into_a_site_without_a_versions_dir_are_skipped_with_a_notice(): void
    {
        $this->put('storage/media-versions/a1/v1.jpg', 'OLDJPEG');
        $archive = $this->export();
        $this->wipe('storage/media-versions');
        $app = $this->app();
        $full = ContentSet::fromApp($app);
        $set = new ContentSet($full->tables(), $full->mediaDir(), $full->uploadsDir(), $this->dir . '/storage/private-media', null);
        $importer = new Importer($set, $app->container()->get(DataManager::class));

        $plan = $importer->read($archive);
        try {
            $this->assertSame(['media-versions/: 1 earlier file skipped, this site keeps no versions (versions_dir is not set).'], $plan->notices);
            $this->assertSame(['added' => [], 'changed' => [], 'removed' => []], $plan->summary()['media-versions']);
            $importer->apply($plan);
        } finally {
            $plan->cleanup();
        }
        $this->assertFileDoesNotExist($this->dir . '/storage/media-versions/a1/v1.jpg');
    }

    /** @return resource an export made while $rel is moved away */
    private function exportWithout(string $rel)
    {
        $tmp = $this->dir . '/aside.tmp';
        rename($this->dir . '/' . $rel, $tmp);
        try {
            return $this->export();
        } finally {
            rename($tmp, $this->dir . '/' . $rel);
        }
    }

    public function test_round_trip_restores_records_shadows_assets_and_files(): void
    {
        $before = $this->snapshot();
        $this->assertArrayHasKey('storage/data/post__published/p1.json', $before);
        $this->assertNotEmpty(preg_grep('#^storage/data/post__revisions/#', array_keys($before)));
        $archive = $this->export();

        foreach (['post', 'post__published', 'post__revisions', 'site', 'folio_assets'] as $table) {
            $this->wipe('storage/data/' . $table);
        }
        $this->wipe('public/media');
        $this->wipe('storage/uploads');
        $this->import($archive);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_import_removes_local_only_records_and_files_but_not_other_tables(): void
    {
        $archive = $this->export();
        $this->working('post', 'p9', ['title' => ['en' => 'Local only'], 'slug' => ['en' => 'local']]);
        $this->put('public/media/2026/10/stray.jpg', 'X');
        $this->driver()->save('user_tokens', 't2', ['uuid' => 't2']);

        $summary = $this->import($archive);

        $this->assertFileDoesNotExist($this->dir . '/storage/data/post/p9.json');
        $this->assertFileDoesNotExist($this->dir . '/public/media/2026/10/stray.jpg');
        $this->assertFileExists($this->dir . '/storage/data/user_tokens/t2.json'); // not Folio's
        $this->assertFileExists($this->dir . '/storage/data/user_tokens/t1.json');
        $this->assertSame(['p9'], $summary['tables']['post']['removed']);
        $this->assertSame(['2026/10/stray.jpg'], $summary['media']['removed']);
    }

    public function test_import_without_private_root_keeps_local_private_files(): void
    {
        // An archive from a server before private assets: its manifest has no "private-media" root.
        $this->put('storage/private-media/2026/10/p1.pdf', 'PRIVATEPDF');
        $summary = $this->import($this->craft('media/2026/10/a1.jpg', 'JPEGBYTES'));

        $this->assertSame('PRIVATEPDF', file_get_contents($this->dir . '/storage/private-media/2026/10/p1.pdf'));
        $again = $this->importer()->read($this->craft('media/2026/10/a1.jpg', 'JPEGBYTES'));
        $this->assertSame([], $again->files['private-media']['removed'] ?? []);
        $again->cleanup();

        // A current archive carries the root, so a file only here is removed as before.
        $archive = $this->export();
        $this->put('storage/private-media/2026/10/stray.pdf', 'X');
        $this->import($archive);
        $this->assertFileDoesNotExist($this->dir . '/storage/private-media/2026/10/stray.pdf');
        $this->assertFileExists($this->dir . '/storage/private-media/2026/10/p1.pdf');
        $this->assertArrayHasKey('media', $summary);
    }

    private function importer(): Importer
    {
        $app = $this->app();

        return new Importer(ContentSet::fromApp($app), $app->container()->get(DataManager::class));
    }

    /** An archive with a valid manifest plus one extra entry. */
    private function craft(string $entry, string $bytes, array $tables = ['post' => 0]): mixed
    {
        $s = fopen('php://temp', 'w+b');
        $w = new TarWriter($s);
        $w->addString('folio-export.json', json_encode(['format' => 1, 'created_at' => 'now', 'tables' => $tables, 'media' => 0, 'uploads' => 0]));
        $w->addString($entry, $bytes);
        $w->close();
        rewind($s);

        return $s;
    }

    public function test_import_rejects_unknown_table_and_writes_nothing(): void
    {
        $before = $this->snapshot();

        try {
            $this->import($this->craft('data/user_tokens/evil.json', '{"uuid":"evil"}', ['user_tokens' => 1]));
            $this->fail('expected a TransferException');
        } catch (TransferException) {
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_import_rejects_path_outside_content_and_writes_nothing(): void
    {
        $before = $this->snapshot();

        foreach (['config/app.php' => '<?php', 'data/post/../../x.json' => '{}', 'data/post/bad id.json' => '{}', 'media' => 'x'] as $entry => $bytes) {
            try {
                $this->import($this->craft($entry, $bytes));
                $this->fail("expected a TransferException for {$entry}");
            } catch (TransferException) {
            }
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_import_rejects_executable_or_config_files_in_media(): void
    {
        $before = $this->snapshot();

        foreach (['media/x.php', 'media/2026/shell.PHTML', 'uploads/a.phar', 'media/.htaccess', 'media/2026/.user.ini', 'media/.hidden/a.jpg', 'uploads/run.sh',
            'media/x.php.jpg', 'media/a.php.', 'media/a.php ', 'media/web.config', 'media/2026/php.ini'] as $entry) {
            try {
                $this->import($this->craft($entry, 'x'));
                $this->fail("expected a TransferException for {$entry}");
            } catch (TransferException) {
            }
        }

        $this->assertSame($before, $this->snapshot());
    }

    public function test_import_without_manifest_is_rejected(): void
    {
        $s = fopen('php://temp', 'w+b');
        $w = new TarWriter($s);
        $w->addString('data/post/p1.json', '{"uuid":"p1"}');
        $w->close();
        rewind($s);

        $this->expectException(TransferException::class);
        $this->import($s);
    }

    /** A skipping or refusing write policy stops a files-only import: no file is written or deleted. */
    public function test_a_write_policy_that_skips_or_refuses_stops_a_files_only_import(): void
    {
        $archive = $this->export('media');
        $bytes = (string) stream_get_contents($archive, -1, 0);
        $this->put('public/media/2026/10/stray.jpg', 'X');
        $this->put('public/media/2026/10/a1.jpg', 'LOCAL');

        foreach ([ContextFactory::forTest()->skippingWrites(), ContextFactory::forTest()->refusingWrites()] as $context) {
            $stream = fopen('php://temp', 'w+b');
            fwrite($stream, $bytes);
            rewind($stream);
            $app = $this->app();
            $importer = new Importer(ContentSet::fromApp($app), $app->container()->get(DataManager::class));
            $plan = $importer->read($stream, 'media');
            try {
                Contexts::run($context, function () use ($importer, $plan): void {
                    try {
                        $importer->apply($plan);
                        $this->fail('the import should have been refused');
                    } catch (TransferException $e) {
                        $this->assertSame(Importer::RECORDS_UNCHANGED, $e->getCode());
                        $this->assertStringContainsString('media', $e->getMessage());
                    }
                });
            } finally {
                $plan->cleanup();
            }
            $this->assertFileExists($this->dir . '/public/media/2026/10/stray.jpg', 'nothing deleted');
            $this->assertSame('LOCAL', file_get_contents($this->dir . '/public/media/2026/10/a1.jpg'), 'nothing written');
        }
    }

    public function test_only_media_leaves_records_and_only_data_leaves_files(): void
    {
        $archive = $this->export();
        $this->working('post', 'p9', ['title' => ['en' => 'Local only'], 'slug' => ['en' => 'local']]);
        $this->put('public/media/2026/10/stray.jpg', 'X');

        $this->import($archive, 'media');
        $this->assertFileExists($this->dir . '/storage/data/post/p9.json');
        $this->assertFileDoesNotExist($this->dir . '/public/media/2026/10/stray.jpg');

        $this->put('public/media/2026/10/stray.jpg', 'X');
        rewind($archive);
        $this->import($archive, 'data');
        $this->assertFileDoesNotExist($this->dir . '/storage/data/post/p9.json');
        $this->assertFileExists($this->dir . '/public/media/2026/10/stray.jpg');
    }

    /** Rows go in as a save writes them: an empty number, yes/no or date is NULL (typed SQL columns refuse ''), empty text stays. */
    public function test_import_stores_empty_typed_values_as_null(): void
    {
        $this->writeModel('event', ['label' => 'Events', 'fields' => [
            'name' => ['type' => 'string'], 'seats' => ['type' => 'number'], 'open' => ['type' => 'boolean'], 'starts' => ['type' => 'date'],
        ]]);
        $this->driver()->save('event', 'e1', ['uuid' => 'e1', 'name' => '', 'seats' => '', 'open' => '', 'starts' => '']);
        $archive = $this->export('data');
        $this->wipe('storage/data/event');

        $this->import($archive, 'data');

        $row = $this->driver()->findOne('event', 'e1');
        $this->assertSame('', $row['name']);
        foreach (['seats', 'open', 'starts'] as $field) {
            $this->assertNull($row[$field] ?? null, $field);
        }
    }

    public function test_partial_exports_never_remove_what_they_did_not_carry(): void
    {
        $dataOnly = $this->export('data');
        $mediaOnly = $this->export('media');

        $this->import($dataOnly);
        $this->assertFileExists($this->dir . '/public/media/2026/10/a1.jpg');
        $this->assertFileExists($this->dir . '/storage/uploads/2025/01/old.pdf');

        $this->import($mediaOnly);
        $this->assertFileExists($this->dir . '/storage/data/post/p1.json');
        $this->assertFileExists($this->dir . '/storage/data/site/site.json');
    }

    public function test_export_refuses_ids_it_cannot_carry(): void
    {
        // Skipping them would delete the record locally on the next import (backup included).
        foreach (['über-uns', '.draft'] as $id) {
            $this->driver()->save('post', 'x', ['uuid' => $id, 'title' => ['en' => 'Odd']]);
            try {
                $this->export();
                $this->fail("expected a TransferException for {$id}");
            } catch (TransferException $e) {
                $this->assertStringContainsString($id, $e->getMessage());
            }
            $this->driver()->delete('post', 'x');
        }
    }

    public function test_plan_summary_counts_added_changed_removed(): void
    {
        $archive = $this->export();
        $this->working('post', 'p1', ['title' => ['en' => 'Changed locally'], 'slug' => ['en' => 'hello']]);
        $this->driver()->delete('site', 'site');
        $this->put('public/media/2026/10/a1-480.webp', 'OTHER');

        $summary = $this->import($archive);

        $this->assertSame(['p1'], $summary['tables']['post']['changed']);
        $this->assertSame(['site'], $summary['tables']['site']['added']);
        $this->assertSame(['2026/10/a1-480.webp'], $summary['media']['changed']);
        $this->assertSame([], $summary['uploads']['added']);
    }

    public function test_identical_content_is_an_empty_plan(): void
    {
        $app = $this->app();
        $importer = new Importer(ContentSet::fromApp($app), $app->container()->get(DataManager::class));
        $plan = $importer->read($this->export());

        $this->assertTrue($plan->isEmpty());
        $plan->cleanup();
    }

    /** $write on a clock at $at (ISO 8601): the change date the data layer gives (0.84). */
    private static function at(string $at, \Closure $write): mixed
    {
        return Contexts::run(ContextFactory::forTest()->withClock(new \Preflow\Core\Context\FrozenClock(new \DateTimeImmutable($at))), $write);
    }

    public function test_an_import_keeps_the_change_dates_its_archive_carries(): void
    {
        $dm = $this->app()->container()->get(DataManager::class);
        $def = $dm->getTypeRegistry()->get('site');
        self::at('2026-03-01T08:00:00Z', static fn () => $dm->saveType(\Preflow\Data\DynamicRecord::fromArray($def, ['uuid' => 'site', 'tagline' => ['en' => 'Archived']]), false));
        $archive = $this->export();
        self::at('2026-03-09T08:00:00Z', static fn () => $dm->saveType(\Preflow\Data\DynamicRecord::fromArray($def, ['uuid' => 'site', 'tagline' => ['en' => 'Later']]), false));

        $summary = self::at('2026-03-10T08:00:00Z', fn () => $this->import($archive));

        $this->assertSame(['site'], $summary['tables']['site']['changed']);
        $this->assertSame('2026-03-01T08:00:00+00:00', $this->driver()->findOne('site', 'site')['_updated_at'] ?? null, 'the date it was archived with');
    }

    public function test_an_archive_without_change_dates_compares_content_and_dates_what_it_writes(): void
    {
        // As before 0.84: no change dates anywhere.
        $this->driver()->delete('site', 'site');
        $this->driver()->save('site', 'site', ['tagline' => ['en' => 'Live tagline'], 'uuid' => 'site']);
        $this->driver()->save('site', 'other', ['tagline' => ['en' => 'Second'], 'uuid' => 'other']);
        $archive = $this->export();
        // The local record got its date since (as migrate's backfill gives it): the same content.
        $this->driver()->save('site', 'site', ['_updated_at' => '2026-03-01T08:00:00+00:00']);
        $this->driver()->delete('site', 'other');

        $summary = self::at('2026-03-10T08:00:00Z', fn () => $this->import($archive));

        $this->assertSame([], $summary['tables']['site']['changed'], 'the same content is no change');
        $this->assertSame(['other'], $summary['tables']['site']['added']);
        $this->assertSame('2026-03-01T08:00:00+00:00', $this->driver()->findOne('site', 'site')['_updated_at'] ?? null, 'left as it is');
        $this->assertSame('2026-03-10T08:00:00+00:00', $this->driver()->findOne('site', 'other')['_updated_at'] ?? null, 'an added record: written now');
    }

    public function test_a_record_that_differs_only_in_its_change_date_is_no_change(): void
    {
        // Two copies of a site that each dated the same record (each ran migrate's backfill).
        $dm = $this->app()->container()->get(DataManager::class);
        $def = $dm->getTypeRegistry()->get('site');
        self::at('2026-03-01T08:00:00Z', static fn () => $dm->saveType(\Preflow\Data\DynamicRecord::fromArray($def, ['uuid' => 'site', 'tagline' => ['en' => 'Same']]), false));
        $archive = $this->export();
        $this->driver()->save('site', 'site', ['_updated_at' => '2026-03-05T08:00:00+00:00']);

        $summary = self::at('2026-03-10T08:00:00Z', fn () => $this->import($archive));

        $this->assertSame([], $summary['tables']['site']['changed'], 'the dates alone hide no real change');
        $this->assertSame('2026-03-05T08:00:00+00:00', $this->driver()->findOne('site', 'site')['_updated_at'] ?? null, 'the local date stays');
    }

    /**
     * 0.93.1: an archive of a site that stored its rich text uncleaned (written before 0.93.0)
     * against the same text stored cleaned here is no change; another text still is one.
     */
    public function test_rich_text_uncleaned_in_the_archive_against_the_same_text_cleaned_is_no_change(): void
    {
        $this->writeModel('essay', ['label' => 'Essays', 'fields' => [
            'body' => ['type' => 'richtext'],
            'intro' => ['type' => 'richtext', 'translatable' => true],
        ]]);
        $this->driver()->save('essay', 'e1', ['body' => "<p>it's<br>ok</p>", 'intro' => ['en' => "<p>it's<br>ok</p>"], 'uuid' => 'e1', '_updated_at' => '2026-03-01T08:00:00+00:00']);
        $this->driver()->save('essay', 'e2', ['body' => '<p>old</p>', 'uuid' => 'e2', '_updated_at' => '2026-03-01T08:00:00+00:00']);
        $archive = $this->export();
        $dm = $this->app()->container()->get(DataManager::class);
        $dm->saveType($dm->findType('essay', 'e1') ?? $this->fail('stored'), false);
        $this->assertSame('<p>it&#039;s<br />ok</p>', $this->driver()->findOne('essay', 'e1')['body'] ?? null, 'stored cleaned here');
        $dm->saveType(\Preflow\Data\DynamicRecord::fromArray($dm->getTypeRegistry()->get('essay'), ['uuid' => 'e2', 'body' => '<p>new</p>']), false);

        $summary = $this->import($archive);

        $this->assertSame(['e2'], $summary['tables']['essay']['changed']);
    }

    /** A list stored as JSON text (an SQL site, a file from before 0.89) equals the same list. */
    public function test_a_list_as_json_text_against_the_same_list_is_no_change(): void
    {
        $this->driver()->save('site', 'site', ['uuid' => 'site', 'links' => '["a1","a2"]', 'meta' => '{"b":1,"a":2}']);
        $archive = $this->export();
        $this->driver()->save('site', 'site', ['links' => ['a1', 'a2'], 'meta' => ['a' => 2, 'b' => 1]]);

        $summary = $this->import($archive);

        $this->assertSame([], $summary['tables']['site']['changed']);
    }

    private function addMemberType(array $extra = []): void
    {
        $this->writeModel('member', ['users' => 'members', 'fields' => ['email' => ['type' => 'string']]] + $extra);
        $this->driver()->save('member', 'm1', ['uuid' => 'm1', 'email' => 'a@example.com']);
    }

    public function test_export_leaves_out_user_type(): void
    {
        $this->addMemberType();

        $manifest = $this->manifestOf($this->export());

        $this->assertArrayNotHasKey('member', $manifest['tables']);
        $this->assertArrayHasKey('post', $manifest['tables']);
    }

    public function test_import_refuses_user_type_table(): void
    {
        $this->addMemberType();

        try {
            $this->import($this->craft('data/member/m1.json', '{"uuid":"m1"}', ['member' => 1]));
            $this->fail('expected a TransferException');
        } catch (TransferException $e) {
            $this->assertSame('member is not transferred (user data or not a Folio type)', $e->getMessage());
        }
    }

    public function test_backup_leaves_out_user_type(): void
    {
        $this->addMemberType();

        $file = \Preflow\Folio\Transfer\Backups::write($this->app(), 'test');

        $this->assertArrayNotHasKey('member', $this->manifestOf(\Preflow\Folio\Transfer\Backups::open($file))['tables']);
    }

    public function test_backup_is_readable_by_the_owner_only(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('File modes do not apply on Windows.');
        }
        $app = $this->app();
        $old = umask(022);
        try {
            $file = \Preflow\Folio\Transfer\Backups::write($app, 'test');
        } finally {
            umask($old);
        }

        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(0700, fileperms(dirname($file)) & 0777);
    }

    public function test_an_existing_backups_folder_keeps_its_mode(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('File modes do not apply on Windows.');
        }
        $app = $this->app();
        $dir = $app->basePath('storage/backups');
        mkdir($dir, 0755, true);
        chmod($dir, 0755);

        \Preflow\Folio\Transfer\Backups::write($app, 'test');

        $this->assertSame(0755, fileperms($dir) & 0777);
    }

    public function test_user_type_with_transfer_true_is_exported(): void
    {
        $this->addMemberType(['transfer' => true]);

        $this->assertArrayHasKey('member', $this->manifestOf($this->export())['tables']);
    }

    /** @return array{tables: array<string, int>} */
    private function manifestOf($stream): array
    {
        foreach ((new \Preflow\Folio\Transfer\TarReader($stream))->entries() as [$name, $size, $copyTo]) {
            $this->assertSame('folio-export.json', $name);
            $buf = fopen('php://temp', 'w+b');
            $copyTo($buf);
            rewind($buf);

            return json_decode((string) stream_get_contents($buf), true);
        }
        $this->fail('empty archive');
    }
}
