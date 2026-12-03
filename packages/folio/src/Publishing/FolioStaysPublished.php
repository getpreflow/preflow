<?php

declare(strict_types=1);

namespace Preflow\Folio\Publishing;

use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\LocaleValue;
use Preflow\Folio\Content\FrontendResolver;
use Preflow\Folio\Content\TypeCatalog;
use Preflow\Publishing\PublishingTypes;
use Preflow\Publishing\ShadowTypes;
use Preflow\Publishing\StaysPublished;
use Preflow\Validation\Message;

/**
 * The records Folio keeps on the site (0.102): a singleton (site settings: unpublishing them takes
 * nothing offline that an editor could mean), and the record a type serves as its home
 * (frontend "home": "home"): the site's start page. Asked by the Publisher before every unpublish,
 * so an API or app code gets the same refusal as the editor, who is never offered the button.
 *
 * The home record is the one whose first route parameter holds the "home" value in the default
 * language, in its working copy or in its published copy (a draft that renamed it is still the
 * live home page).
 *
 * @since 0.102.0
 */
final class FolioStaysPublished implements StaysPublished
{
    /** @param \Closure(): ?FrontendResolver $resolver the frontend routes, resolved on use */
    public function __construct(
        private readonly TypeCatalog $catalog,
        private readonly DataManager $dm,
        private readonly \Closure $resolver,
        private readonly PublishingTypes $types,
    ) {}

    public function why(string $type, string $id): ?Message
    {
        if ($this->catalog->get($type)?->singleton === true) {
            return new Message('folio.publishing.stays_settings', [], null, 'Settings stay published. Change them and publish again instead.');
        }
        $route = ($this->resolver)()?->routeFor($type);
        $registry = $this->dm->getTypeRegistry();
        if ($route === null || $route->home === null || $route->paramNames === [] || $registry === null || !$registry->has($type)) {
            return null;
        }
        $definition = $registry->get($type);
        $records = [$this->dm->findType($type, $id)];
        if ($this->types->publishes($type)) {
            $records[] = $this->dm->findIn(ShadowTypes::published($definition), $id);
        }
        foreach ($records as $record) {
            if ($record !== null && $this->homeValue($record, $route->paramNames[0]) === $route->home) {
                return new Message('folio.publishing.stays_home', [], null, 'The home page stays published: without it the site has no start page.');
            }
        }

        return null;
    }

    private function homeValue(DynamicRecord $record, string $field): mixed
    {
        $locales = $record->getType()->locales;

        return in_array($field, $record->getType()->translatableFields(), true)
            ? LocaleValue::pick($record->get($field), $locales, $locales->default)
            : LocaleValue::default($record->get($field), $locales);
    }
}
