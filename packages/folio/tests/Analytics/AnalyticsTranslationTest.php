<?php

declare(strict_types=1);

namespace Preflow\Folio\Tests\Analytics;

use PHPUnit\Framework\TestCase;
use Preflow\I18n\Translator;

/** The analytics admin texts (group "analytics-admin", scope admin): the same keys in en, de and fr; German in "du". */
final class AnalyticsTranslationTest extends TestCase
{
    public function test_the_group_has_the_same_keys_in_en_de_and_fr(): void
    {
        $translator = new Translator('/no/such/lang', 'en', 'en');
        $translator->addDefaults('analytics-admin', dirname(__DIR__, 2) . '/lang');
        $keys = array_keys($translator->entries('analytics-admin', 'en'));
        foreach (['de', 'fr'] as $locale) {
            $this->assertEqualsCanonicalizing($keys, array_keys($translator->entries('analytics-admin', $locale)), $locale);
        }
        foreach (['screen.label', 'off', 'not_migrated', 'period.problem.order', 'period.problem.length', 'period.problem.date', 'period.problem.future', 'metric.page_views', 'note', 'ai.kind.crawler', 'ai.kind.user', 'ai.other', 'device.unknown'] as $key) {
            $this->assertContains('analytics-admin.' . $key, $keys, $key);
        }
        $this->assertSame('Deklarierte KI-Agenten', $translator->entries('analytics-admin', 'de')['analytics-admin.panel.ai'], '"declared", not "registered"');
        $this->assertNotSame($translator->entries('analytics-admin', 'en')['analytics-admin.note'], $translator->entries('analytics-admin', 'de')['analytics-admin.note']);
        foreach ($translator->entries('analytics-admin', 'de') as $key => $text) {
            $this->assertDoesNotMatchRegularExpression('/\b(Sie|Ihr|Ihre|Ihnen)\b/u', $text, $key);
        }
        foreach ($translator->entries('analytics-admin', 'fr') as $key => $text) {
            $this->assertDoesNotMatchRegularExpression('/\b(tu|toi|ton|ta|tes|mets|crée|saisis)\b|-les\b.*\btu\b/iu', $text, $key);
        }
    }

    public function test_folio_declares_the_admin_group(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

        $this->assertSame(['path' => 'lang', 'scope' => 'admin'], $composer['extra']['preflow']['translations']['analytics-admin']);
        $this->assertSame('<0.107.0', $composer['conflict']['preflow/analytics']);
        $this->assertArrayHasKey('preflow/analytics', $composer['suggest']);
    }
}
