<?php

declare(strict_types=1);

namespace Preflow\Publishing;

use Preflow\Core\Application;
use Preflow\Core\Container\Container;
use Preflow\Core\Container\ServiceProvider;
use Preflow\Data\DataManager;
use Preflow\Data\Migration\MigrationRegistry;
use Preflow\Data\Schema\RecordTables;

/**
 * Publishing: drafts and published snapshots (Publisher), revisions, scheduled publishing
 * (Scheduler, publish:scheduled), share previews (PreviewLinks) and the public reads of
 * LiveContent and PublishedModels, configured by config/publishing.php (PublishingConfig).
 *
 * The Publisher asks PublishingTypes, RecordChecks, LanguageChecks, RecordIndex,
 * RecordAddresses, RecordColumns and StaysPublished (0.102), the tables (PublishingTables, the `publishing.tables` migrate step) ask
 * RecordColumns, and `publish` asks PublishSkips. RecordWriter and RecordDeleter, the one write
 * and delete path for records, also ask SaveHooks and RecordTypes. A provider (the app's, Folio)
 * binds its own in register(), and boot() binds the plain defaults for the rest.
 *
 * Listed in config/providers.php by a site without Folio; Folio registers it itself.
 */
final class PublishingServiceProvider extends ServiceProvider
{
    public function register(Container $container): void
    {
        $app = $container->get(Application::class);

        $container->singleton(PublishingConfig::class, static fn (): PublishingConfig => PublishingConfig::fromApp($app));

        $container->singleton(Publisher::class, static function (Container $c): Publisher {
            $config = $c->get(PublishingConfig::class);

            return new Publisher(
                $c->get(DataManager::class),
                $c->get(PublishingTypes::class),
                $c->get(RecordChecks::class),
                $config->revisions,
                null,
                $c->get(LanguageChecks::class),
                $config->completeLanguages,
                $c->get(RecordIndex::class),
                $c->get(RecordAddresses::class),
                $c->get(RecordColumns::class),
                self::activity($c),
                self::logger($c),
                $c->get(StaysPublished::class),
            );
        });
        $container->singleton(Scheduler::class, static fn (Container $c): Scheduler => new Scheduler(
            $c->get(Publisher::class),
            $c->get(PublishingTypes::class),
            $c->get(DataManager::class),
        ));
        $container->singleton(PublishedCopies::class, static fn (Container $c): PublishedCopies => new PublishedCopies(
            $c->get(DataManager::class),
            $c->get(Publisher::class),
        ));
        // Reads what the current render's read mode says (published, or working copies in an admin
        // route or a preview); one instance serves every render, since it keeps no render state.
        $container->singleton(LiveContent::class, static fn (Container $c): LiveContent => new LiveContent(
            $c->get(DataManager::class),
            $c->get(PublishingTypes::class),
        ));
        // App code's typed reads of what the public site sees of a model class (its published copies, as LiveContent decides).
        $container->singleton(PublishedModels::class, static fn (Container $c): PublishedModels => new PublishedModels(
            $c->get(DataManager::class),
            $c->get(LiveContent::class),
        ));
        // The tables of the publishing types on SQL storage: created by `preflow migrate`, listed for the data layer.
        $container->singleton(PublishingTables::class, static fn (Container $c): PublishingTables => new PublishingTables(
            $c->get(DataManager::class),
            $c->get(PublishingTypes::class),
            $c->get(RecordColumns::class),
        ));
        if ($container->bound(RecordTables::class)) {
            $container->get(RecordTables::class)->add('publishing', static fn (): array => $container->get(PublishingTables::class)->tables());
        }
        // The change-date backfill (data 0.84): a published copy was changed when it was published.
        if ($container->bound(\Preflow\Data\ChangeDateSources::class)) {
            $container->get(\Preflow\Data\ChangeDateSources::class)->add('publishing', new PublishedTimeSource());
        }
        if ($container->bound(MigrationRegistry::class)) {
            $container->get(MigrationRegistry::class)->afterMigrate('publishing.tables', static fn (): array => $container->get(PublishingTables::class)->sync());
            // After the tables have the column: snapshots from before 0.77 get the version they were published from.
            $container->get(MigrationRegistry::class)->afterMigrate('publishing.published_versions', static function () use ($container): array {
                $lines = [];
                $publisher = $container->get(Publisher::class);
                foreach ($container->get(PublishingTypes::class)->publishing() as $type) {
                    $marked = $publisher->markPublishedVersions($type);
                    if ($marked > 0) {
                        $lines[] = "marked {$marked} published copies of {$type} with their version";
                    }
                }

                return $lines;
            }, sqlOnly: false); // through DataManager: JSON-only sites have pre-0.77 snapshots too
        }
        // The one write and delete path for records (an admin, a translation run, an app's own code).
        $container->singleton(RecordWriter::class, static fn (Container $c): RecordWriter => new RecordWriter(
            $c->get(DataManager::class),
            $c->get(Publisher::class),
            $c->get(RecordChecks::class),
            $c->get(SaveHooks::class),
            $c->get(RecordTypes::class),
            $c->get(RecordIndex::class),
            $c->get(RecordAddresses::class),
            null,
            self::logger($c),
            self::activity($c),
        ));
        $container->singleton(RecordDeleter::class, static fn (Container $c): RecordDeleter => new RecordDeleter(
            $c->get(DataManager::class),
            $c->get(Publisher::class),
            $c->get(SaveHooks::class),
            $c->get(RecordIndex::class),
            $c->get(RecordAddresses::class),
            self::activity($c),
            self::logger($c),
            $c->get(PersonalTypes::class),
        ));
        // Signed with the app key: without a real one, share previews are off (PreviewLinks::enabled()).
        $container->singleton(PreviewLinks::class, static fn (Container $c): PreviewLinks => new PreviewLinks(
            (string) $app->config()->get('app.key', ''),
            $c->get(PublishingConfig::class)->previewTtl,
        ));
    }

    /** The activity log the core binds (NullActivityLog without data storage). */
    private static function activity(Container $c): ?\Preflow\Core\Activity\ActivityLog
    {
        return $c->bound(\Preflow\Core\Activity\ActivityLog::class) ? $c->get(\Preflow\Core\Activity\ActivityLog::class) : null;
    }

    /** psr/log is suggested, not required: a bound logger gets the writers' warnings. */
    private static function logger(Container $c): ?\Psr\Log\LoggerInterface
    {
        return interface_exists(\Psr\Log\LoggerInterface::class) && $c->bound(\Psr\Log\LoggerInterface::class) ? $c->get(\Psr\Log\LoggerInterface::class) : null;
    }

    public function boot(Container $container): void
    {
        // Read at boot: a bad 'revisions' stops the boot, not the first publish.
        $container->get(PublishingConfig::class);

        // The scheduler's and the command line's markers read as what they are, never as a person.
        if ($container->bound(\Preflow\Core\Activity\ActivityActors::class)) {
            $actors = $container->get(\Preflow\Core\Activity\ActivityActors::class);
            foreach (PublishActors::LABELS as $marker => $label) {
                $actors->register($marker, $label);
            }
        }
        // Declared in composer.json (extra.preflow.translations); this covers apps whose Composer metadata doesn't list the package.
        if (class_exists(\Preflow\I18n\Translator::class) && $container->has(\Preflow\I18n\Translator::class)) {
            $container->get(\Preflow\I18n\Translator::class)->addDefaultsIfMissing('publishing', dirname(__DIR__) . '/lang', 'admin');
        }

        // The defaults, where no provider (the app's, Folio) bound its own in register().
        if (!$container->bound(PublishingTypes::class)) {
            $container->singleton(PublishingTypes::class, static fn (Container $c): PublishingTypes => new SchemaPublishingTypes($c->get(DataManager::class)));
        }
        if (!$container->bound(RecordChecks::class)) {
            $container->singleton(RecordChecks::class, static fn (Container $c): RecordChecks => new CoreRecordChecks($c->get(DataManager::class)));
        }
        if (!$container->bound(LanguageChecks::class)) {
            $container->singleton(LanguageChecks::class, static fn (): LanguageChecks => new NoLanguageChecks());
        }
        if (!$container->bound(RecordIndex::class)) {
            $container->singleton(RecordIndex::class, static fn (): RecordIndex => new NoRecordIndex());
        }
        if (!$container->bound(RecordAddresses::class)) {
            $container->singleton(RecordAddresses::class, static fn (): RecordAddresses => new NoRecordAddresses());
        }
        if (!$container->bound(RecordColumns::class)) {
            $container->singleton(RecordColumns::class, static fn (): RecordColumns => new NoRecordColumns());
        }
        if (!$container->bound(StaysPublished::class)) {
            $container->singleton(StaysPublished::class, static fn (): StaysPublished => new NoStaysPublished());
        }
        if (!$container->bound(PublishSkips::class)) {
            $container->singleton(PublishSkips::class, static fn (): PublishSkips => new NoPublishSkips());
        }
        if (!$container->bound(SaveHooks::class)) {
            $container->singleton(SaveHooks::class, static fn (): SaveHooks => new NoSaveHooks());
        }
        if (!$container->bound(PersonalTypes::class)) {
            $container->singleton(PersonalTypes::class, static fn (): PersonalTypes => new NoPersonalTypes());
        }
        if (!$container->bound(RecordTypes::class)) {
            $container->singleton(RecordTypes::class, static fn (): RecordTypes => new NoRecordTypes());
        }
        // A PublishedIndex on a type that does not publish is a mistake: refused when `preflow optimize` builds
        // the manifest (and by `preflow migrate`, PublishingTables), never on a request.
        if ($container->bound(DataManager::class) && $container->bound(\Preflow\Core\Boot\BootManifest::class)) {
            (new PublishedIndexCheck(
                $container->get(DataManager::class),
                $container->get(PublishingTypes::class),
                $container->get(\Preflow\Core\Boot\BootManifest::class),
            ))->assertWhenBuilding();
        }
        // Every save of a publishing type's working copy bumps _version (the data layer's VersionFields),
        // so the published version tells a change also when an app saves the record itself.
        if ($container->bound(DataManager::class)) {
            $dm = $container->get(DataManager::class);
            $dm->useVersionFields(new PublishingVersionFields(static fn (): PublishingTypes => $container->get(PublishingTypes::class), $dm));
        }
    }
}
