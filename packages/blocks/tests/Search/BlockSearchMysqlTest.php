<?php

declare(strict_types=1);

namespace Preflow\Blocks\Tests\Search;

use PHPUnit\Framework\Attributes\Group;
use Preflow\Blocks\Tests\BlocksAppTestCase;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Migration\Grammar\MysqlGrammar;
use Preflow\Data\Schema\RecordTableSync;
use Preflow\Data\Search\RecordSearch;
use Preflow\Data\Search\SearchTexts;
use Preflow\Testing\MysqlTestDatabase;

/**
 * On MySQL (0.95): a full-text type that searches its values gets the search text column in its
 * FULLTEXT index from the table sync, so a word inside a block is scored by ranked search.
 */
#[Group('mysql')]
final class BlockSearchMysqlTest extends BlocksAppTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        MysqlTestDatabase::dropAllTables(MysqlTestDatabase::pdo());
        $this->write('config/data.php', "<?php\nreturn ['drivers' => ['mysql' => " . var_export(MysqlTestDatabase::dataConfig(), true) . "], 'default' => 'mysql', 'models_path' => __DIR__ . '/models'];\n");
        $this->write('config/blocks.php', "<?php\nreturn ['classes' => [\\Preflow\\Blocks\\Tests\\Fixtures\\Search\\SearchCard::class]];\n");
        $this->write('config/models/page.json', (string) json_encode([
            'key' => 'page', 'table' => 'page', 'storage' => 'mysql', 'id_field' => 'uuid', 'searchValues' => true, 'fullText' => true,
            'fields' => ['title' => ['type' => 'string'], 'sections' => ['type' => 'blocks']],
        ]));
    }

    protected function tearDown(): void
    {
        if (MysqlTestDatabase::configured()) {
            MysqlTestDatabase::dropAllTables(MysqlTestDatabase::pdo());
        }
        parent::tearDown();
    }

    public function test_ranked_search_scores_with_search_text(): void
    {
        $data = $this->app()->container()->get(DataManager::class);
        $def = $data->getTypeRegistry()->get('page');
        (new RecordTableSync($data))->sync($def);

        $indexes = (new MysqlGrammar())->fullTextIndexes(MysqlTestDatabase::pdo(), 'page');
        $this->assertContains(SearchTexts::FIELD, array_merge(...array_values($indexes)), 'the full-text index covers the search text');

        $card = static fn (string $uid, string $intro): array => ['_uid' => $uid, '_block' => 'search_card', 'intro' => $intro];
        $data->saveType(DynamicRecord::fromArray($def, ['uuid' => 'p1', 'title' => 'About', 'sections' => [$card('aaaaaaaaaaaaaaaa', 'Lighthouse tours every hour'), $card('bbbbbbbbbbbbbbbb', 'Lighthouse lighthouse lighthouse')]]), validate: false);
        $data->saveType(DynamicRecord::fromArray($def, ['uuid' => 'p2', 'title' => 'Contact', 'sections' => [$card('cccccccccccccccc', 'Harbour office')]]), validate: false);

        $this->assertTrue($data->canScore($def));
        $scores = $data->scoreIn($def, 'lighthouse', ['p1', 'p2']);
        $this->assertGreaterThan(0.0, (float) ($scores['p1'] ?? 0.0), 'a block word is scored');
        $this->assertLessThanOrEqual(0.0, (float) ($scores['p2'] ?? 0.0));

        $hits = $this->app()->container()->get(RecordSearch::class)->search('lighthouse', ['page']);
        $this->assertSame(['p1'], array_map(static fn ($hit): string => $hit->id, $hits));
        $this->assertGreaterThan(0.0, (float) $hits[0]->score, 'ranked: the hit carries its score');
    }
}
