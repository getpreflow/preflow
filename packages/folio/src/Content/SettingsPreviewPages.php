<?php

declare(strict_types=1);

namespace Preflow\Folio\Content;

use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\RecordTitle;

/**
 * The pages a singleton's live preview (the site settings preview) can show: the site's home page (the
 * record the home route serves at "/"), then the other records of its type by title, at most MAX in
 * all. Without a home route or a record at it there is none, and the singleton has no preview pane.
 * Pages are read as the editor sees them: working copies, drafts too, as every preview reads them.
 *
 * The preview bar names a page by its view key, "page:" and the record's id (KEY_PREFIX), which no
 * view of a type's "preview" can be (TypePreview::VIEW_KEY_PATTERN has no colon).
 *
 * @internal Folio's editor and live preview
 * @since 0.103.0
 */
final class SettingsPreviewPages
{
    /** At most this many pages in the preview bar's choice, the home page included. */
    public const int MAX = 30;

    /** The view key of a page: this prefix and the record's id. */
    public const string KEY_PREFIX = 'page:';

    public function __construct(
        private readonly FrontendResolver $frontend,
        private readonly DataManager $dm,
    ) {}

    /** The home page's record (its working copy), or null: no route declares a home, or no record is at it. */
    public function home(): ?DynamicRecord
    {
        $route = $this->frontend->homeRoute();
        // A route that cannot lead to a record (the legacy default route "page" on a site whose types do not
        // fit it: no such type, or one without the route's parameter): none.
        $registry = $this->dm->getTypeRegistry();
        $def = $route !== null && $route->home !== null && $registry?->has($route->type) === true ? $registry->get($route->type) : null;
        if ($def === null || !isset($def->fields[$route->paramNames[0]])) {
            return null;
        }
        // As FrontendResolver finds it: the first parameter's default-language value is the route's "home".
        $found = $this->dm->queryType($route->type)->where($route->paramNames[0], $route->home)->limit(1)->get()->items();

        return $found[0] ?? null;
    }

    /**
     * The pages to choose from: $home (home()) first, then (with $others) the other records of its type
     * by their title in $locale, MAX in all.
     *
     * @return non-empty-list<DynamicRecord>
     */
    public function pages(DynamicRecord $home, string $locale, bool $others): array
    {
        if (!$others) {
            return [$home];
        }
        $def = $home->getType();
        $query = $this->dm->queryType($def->key)->locale($def->locales->has($locale) ? $locale : $def->locales->default);
        $title = RecordTitle::field($def);
        if ($title !== null) {
            $query = $query->orderBy($title);
        }
        $pages = [$home];
        foreach ($query->orderBy($def->idField)->limit(self::MAX)->get()->items() as $record) {
            if ((string) $record->getId() !== (string) $home->getId() && count($pages) < self::MAX) {
                $pages[] = $record;
            }
        }

        return $pages;
    }

    /**
     * The page a view key names: $home (home()) for its own key or any key that names no page; another
     * record of its type only with $others.
     */
    public function page(DynamicRecord $home, ?string $key, bool $others): DynamicRecord
    {
        if ($key === null || !str_starts_with($key, self::KEY_PREFIX)) {
            return $home;
        }
        $id = substr($key, strlen(self::KEY_PREFIX));
        if (!$others || $id === '' || $id === (string) $home->getId()) {
            return $home;
        }

        return $this->dm->findType($home->getType()->key, $id) ?? $home;
    }

    /** The view key of $page. */
    public static function key(DynamicRecord $page): string
    {
        return self::KEY_PREFIX . $page->getId();
    }
}
