<?php

declare(strict_types=1);

namespace App\Seeds;

use App\Models\Company;
use App\Models\Job;
use App\Models\User;
use App\Support\SeedActor;
use Preflow\Auth\NativePasswordHasher;
use Preflow\Core\Config\Config;
use Preflow\Data\DataManager;
use Preflow\Data\DynamicRecord;
use Preflow\Data\Locales;
use Preflow\Data\Slugs;
use Preflow\Publishing\PublishState;
use Preflow\Publishing\Publisher;
use Preflow\Media\Image\ImageBackends;
use Preflow\Media\MediaLibrary;

/**
 * Seven fictional companies with logos, forty jobs (34 published through Folio, 6 drafts), three
 * news posts with images, the page /blocks (one of every block of the block library), one demo
 * employer and two staff accounts (rbac's staff type: `preflow rbac:install` runs before it), so
 * a fresh install has something to show. Ids and dates are fixed: running it again updates the same rows and
 * publishes only what changed.
 */
final class DemoSeeder
{
    /** @var array<string, array{string, list<string>}> email => [password, roles] */
    private const array STAFF = [
        'admin@example.com' => ['demo-admin', ['admin']],
        'editor@example.com' => ['demo-editor', ['editor']],
    ];

    /** The blocks page's fixed id, so a rerun finds it. */
    public const string BLOCKS_PAGE = 'e676d2aa5466ac2ff64c0658a2eeae81'; // md5('starter-page-blocks')

    public const string EMPLOYER_EMAIL = 'employer@example.com';
    public const string EMPLOYER_PASSWORD = 'demo-employer';

    private const string LOGOS = __DIR__ . '/../../resources/seed/logos';
    private const string NEWS_IMAGES = __DIR__ . '/../../resources/seed/news';

    public function __construct(
        private readonly Config $config,
        private readonly Publisher $publisher,
        private readonly MediaLibrary $media,
        private readonly Locales $locales,
    ) {}

    public function run(DataManager $data): void
    {
        // The demo passwords are public (they are printed below), so production must never get them.
        if ((int) $this->config->get('app.debug', 0) === 0) {
            echo "Demo data is only seeded while APP_DEBUG is on.\n";

            return;
        }

        $demo = require __DIR__ . '/demo-data.php';

        // Without GD or Imagick the media library can't make image sizes, so the demo goes without
        // logos and news images rather than failing. STARTER_NO_IMAGES=1 (in .env or the
        // environment) does the same on a PHP that has them.
        $images = ImageBackends::detect() !== null && ($_ENV['STARTER_NO_IMAGES'] ?? getenv('STARTER_NO_IMAGES')) !== '1';
        if (!$images) {
            echo "Logos and news images skipped: no image library.\n";
        }

        $companyIds = [];
        foreach ($demo['companies'] as $n => $row) {
            $uuid = $companyIds[$n] = md5('starter-company-' . ($n + 1));
            // Loaded first, so running the seed again keeps the logo it imported the first time.
            $company = $data->find(Company::class, $uuid) ?? new Company();
            $company->uuid = $uuid;
            $company->name = $row['name'];
            $company->slug = Slugs::unique($data, Company::class, $row['name'], exceptId: $uuid);
            $company->place = $row['place'];
            $company->website = $row['website'];
            $company->summary = $row['summary'];
            $logo = self::LOGOS . '/' . $company->slug . '.png';
            if ($images && is_file($logo) && ($company->logo === null || $this->media->find($company->logo) === null)) {
                $company->logo = $this->media->importFile($logo, basename($logo), SeedActor::MARKER)->id;
            }
            $data->save($company);
            $this->publish($data, 'company', $uuid);
        }

        foreach ($demo['jobs'] as $n => $row) {
            $job = new Job();
            $job->uuid = md5('starter-job-' . ($n + 1));
            $job->title = $row['title'];
            $job->slug = Slugs::unique($data, Job::class, $row['title'], exceptId: $job->uuid);
            $job->company = $companyIds[$row['company']];
            $job->place = $row['place'];
            $job->employmentType = $row['employmentType'];
            $job->remote = $row['remote'];
            $job->salaryFrom = $row['salaryFrom'];
            $job->salaryTo = $row['salaryTo'];
            $job->description = $row['description'];
            // Fixed dates, so the seed gives the same rows, in the same order, every time.
            $job->createdAt = $job->updatedAt = $row['publishedAt'] ?? '2026-10-20 10:00:00';
            $job->postedOn = $row['publishedAt'] === null ? null : substr($row['publishedAt'], 0, 10);
            $data->save($job);

            // A draft stays a working copy: saved, never published.
            if ($row['status'] === 'published') {
                $this->publish($data, 'job', $job->uuid);
            }
        }

        // News is a JSON-defined Folio type (no PHP class), so its records are DynamicRecords.
        $newsImages = [];
        foreach ($demo['news'] as $n => $row) {
            $uuid = md5('starter-news-' . ($n + 1));
            // Loaded first, so running the seed again keeps the image it imported the first time.
            $post = $data->findType('news', $uuid) ?? DynamicRecord::fromArray($data->getTypeRegistry()->get('news'), ['uuid' => $uuid]);
            foreach (['title', 'slug', 'date', 'summary', 'body'] as $field) {
                $post->set($field, $row[$field]);
            }
            // Folio's form stores the chosen image as a JSON list, this seed as a plain id.
            $current = $post->get('image');
            $current = is_string($current) && str_starts_with($current, '[') ? (json_decode($current, true)[0] ?? null) : $current;
            $image = self::NEWS_IMAGES . '/' . $row['slug'] . '.png';
            if ($images && is_file($image) && (!is_string($current) || $current === '' || $this->media->find($current) === null)) {
                $asset = $this->media->importFile($image, basename($image), SeedActor::MARKER);
                $this->media->update($asset->id, ['alt' => ['en' => $row['alt']]]);
                $post->set('image', $asset->id);
            }
            $data->saveType($post);
            $this->publish($data, 'news', $uuid);
            // The images the blocks page shows (the same files, not imported again).
            $id = $post->get('image');
            $id = is_string($id) && str_starts_with($id, '[') ? (json_decode($id, true)[0] ?? null) : $id;
            if ($images && is_string($id) && $id !== '' && $this->media->find($id) !== null) {
                $newsImages[] = $id;
            }
        }

        // The page /blocks: one of every block of the block library (config/blocks.php), in English and German.
        $page = $data->findType('page', self::BLOCKS_PAGE) ?? DynamicRecord::fromArray($data->getTypeRegistry()->get('page'), ['uuid' => self::BLOCKS_PAGE]);
        foreach ($this->blocksPage($newsImages, md5('starter-news-3')) as $field => $value) {
            $page->set($field, $value);
        }
        $data->saveType($page);
        $this->publish($data, 'page', self::BLOCKS_PAGE);

        $hasher = new NativePasswordHasher();
        $n = 0;
        foreach (self::STAFF as $email => [$password, $roles]) {
            // rbac's staff type (a record without a PHP class); loaded first, so a rerun updates the same account.
            $uuid = md5('starter-staff-' . ++$n);
            $staff = $data->findType('staff', $uuid) ?? DynamicRecord::fromArray($data->getTypeRegistry()->get('staff'), ['uuid' => $uuid]);
            $staff->set('email', $email);
            $staff->set('name', 'Demo ' . ucfirst($roles[0]));
            $staff->set('password_hash', $hasher->hash($password));
            $staff->set('roles', $roles);
            $staff->set('active', true);
            $staff->set('auth_epoch', '0');
            $staff->set('created_at', '2026-09-01 08:00:00');
            $data->saveType($staff, false);
        }

        $user = new User();
        $user->uuid = md5('starter-user-1');
        $user->email = self::EMPLOYER_EMAIL;
        $user->passwordHash = $hasher->hash(self::EMPLOYER_PASSWORD);
        $user->roles = ['employer'];
        $user->name = 'Demo Employer';
        $user->company = $companyIds[0];
        $user->createdAt = '2026-09-01 08:00:00';
        $data->save($user);

        echo 'Demo employer: ' . self::EMPLOYER_EMAIL . ' / ' . self::EMPLOYER_PASSWORD . " (sign in at /employer)\n";
        foreach (self::STAFF as $email => [$password, $roles]) {
            echo 'Demo ' . $roles[0] . ': ' . $email . ' / ' . $password . " (sign in at /folio)\n";
        }
    }

    /**
     * The page /blocks: one of every block of the block library that the starter does not replace
     * (its own hero and text replace the library's), each text in English and German (those of them
     * the site has). The uids are fixed so the seed gives the same page every time. Without images
     * (no image library), the image and gallery blocks are left out: they need an image.
     *
     * @param list<string> $images media ids (the news images)
     * @param string $post a news post's id, for the card that takes its title from the post
     * @return array<string, mixed>
     */
    private function blocksPage(array $images, string $post): array
    {
        // A text in English and German, as a locale map holding the languages the site has
        // (config/i18n.php available): a map with a language the site lacks would not render.
        $locales = $this->locales;
        $t = static function (string $en, string $de) use ($locales): array {
            $map = array_filter(['en' => $en, 'de' => $de], $locales->has(...), ARRAY_FILTER_USE_KEY);

            return $map !== [] ? $map : [$locales->default => $en];
        };
        $sections = [
            [
                '_uid' => 'b100000000000001',
                '_block' => 'text',
                'body' => '<p>This page holds one of every block of <code>preflow/block-library</code>, switched on in <code>config/blocks.php</code>. Sign in to Folio to change it; the page restyles them through the <code>--pf-block-*</code> custom properties in <code>app/pages/_site-css.twig</code>.</p>',
            ],
            [
                '_uid' => 'b100000000000002',
                '_block' => 'call_to_action',
                'title' => $t('Hiring this season?', 'Sie stellen ein?'),
                'text' => $t('Post a job in a few minutes and reach people who read every word.', 'Eine Stelle ist in wenigen Minuten ausgeschrieben.'),
                'button' => ['kind' => 'url', 'target' => '/employer', 'label' => $t('Post a job', 'Stelle ausschreiben')],
                'has_second' => true,
                'second_button' => ['kind' => 'url', 'target' => '/jobs', 'label' => $t('Browse jobs', 'Stellen ansehen')],
            ],
            [
                '_uid' => 'b100000000000003',
                '_block' => 'cards',
                'title' => $t('How it works', 'So funktioniert es'),
                'columns' => '2',
                'cards' => [
                    [
                        '_uid' => 'b100000000000031',
                        '_block' => 'card',
                        'title' => $t('Built from blocks', 'Aus Blöcken gebaut'),
                        'text' => $t('Staff put pages together in Folio from the blocks a site switches on.', 'Redakteure bauen Seiten in Folio aus den Blöcken, die eine Site einschaltet.'),
                        'image' => $images[0] ?? '',
                        'link' => ['kind' => 'url', 'target' => '/jobs'],
                    ],
                    [
                        // No title of its own: the card shows the linked news post's title.
                        '_uid' => 'b100000000000032',
                        '_block' => 'card',
                        'title' => '',
                        'text' => $t('A card that links to a record shows its title.', 'Eine Karte mit einem Link auf einen Eintrag zeigt dessen Titel.'),
                        'image' => $images[1] ?? '',
                        'link' => ['kind' => 'record', 'target' => ['type' => 'news', 'id' => $post]],
                    ],
                ],
            ],
        ];
        if ($images !== []) {
            $sections[] = [
                '_uid' => 'b100000000000004',
                '_block' => 'gallery',
                'images' => $images,
                'columns' => '3',
                'lightbox' => true,
            ];
            $sections[] = [
                '_uid' => 'b100000000000005',
                '_block' => 'image',
                'image' => $images[count($images) - 1],
                'caption' => $t('An image with its caption, as wide as the text.', 'Ein Bild mit Bildunterschrift, so breit wie der Text.'),
                'width' => 'content',
            ];
        }
        array_push($sections,
            [
                '_uid' => 'b100000000000006',
                '_block' => 'divider',
                'kind' => 'line',
                'size' => 'm',
            ],
            [
                '_uid' => 'b100000000000007',
                '_block' => 'quote',
                'quote' => $t("We filled two roles in a week.\n\nThe applications were the best we have had.", "Zwei Stellen in einer Woche besetzt.\n\nDie besten Bewerbungen, die wir je hatten."),
                'author' => 'A hiring manager',
                'source' => $t('Feedback form', 'Rückmeldung'),
            ],
            [
                '_uid' => 'b10000000000000d',
                '_block' => 'quotes',
                'columns' => '2',
                'quotes' => [
                    [
                        '_uid' => 'b1000000000000d1',
                        '_block' => 'quote',
                        'quote' => $t('Posting took five minutes.', 'Die Ausschreibung dauerte fünf Minuten.'),
                        'author' => 'A recruiter',
                    ],
                    [
                        '_uid' => 'b1000000000000d2',
                        '_block' => 'quote',
                        'quote' => $t('I found my job on a Sunday morning.', 'Meine Stelle fand ich an einem Sonntagmorgen.'),
                        'author' => 'A designer',
                    ],
                ],
            ],
            [
                '_uid' => 'b100000000000008',
                '_block' => 'video',
                'video' => ['provider' => 'youtube', 'id' => 'aqz-KE-bpKQ', 'url' => 'https://youtu.be/aqz-KE-bpKQ', 'poster' => null],
                'caption' => $t('A video in the privacy player: nothing loads from YouTube before a click.', 'Ein Video im Datenschutz-Player: Vor dem Klick lädt nichts von YouTube.'),
            ],
            [
                '_uid' => 'b100000000000009',
                '_block' => 'table',
                'caption' => $t('Jobs by kind', 'Stellen nach Art'),
                'table' => [
                    'head' => [$t('Kind', 'Art'), $t('Jobs', 'Stellen'), $t('Remote', 'Remote')],
                    'rows' => [
                        [$t('Full time', 'Vollzeit'), '28', '9'],
                        [$t('Part time', 'Teilzeit'), '6', '3'],
                        [$t('Contract', 'Auftrag'), '4', '2'],
                        [$t('Internship', 'Praktikum'), '2', '0'],
                    ],
                ],
            ],
            [
                '_uid' => 'b10000000000000a',
                '_block' => 'divider',
                'kind' => 'space',
                'size' => 'l',
            ],
            [
                '_uid' => 'b10000000000000b',
                '_block' => 'faq',
                'title' => $t('Questions', 'Fragen'),
                'items' => [
                    [
                        '_uid' => 'b1000000000000b1',
                        '_block' => 'faq_item',
                        'question' => $t('Who can post a job?', 'Wer kann eine Stelle ausschreiben?'),
                        'answer' => $t('<p>Any employer with an account. <a href="/employer">Sign in</a> to start.</p>', '<p>Jeder Arbeitgeber mit einem Konto. <a href="/employer">Anmelden</a> und loslegen.</p>'),
                    ],
                    [
                        '_uid' => 'b1000000000000b2',
                        '_block' => 'faq_item',
                        'question' => $t('Does it cost anything?', 'Kostet es etwas?'),
                        'answer' => $t('<p>No. This is a demo you can copy.</p>', '<p>Nein. Das ist ein Beispiel zum Kopieren.</p>'),
                    ],
                ],
            ],
            [
                '_uid' => 'b10000000000000e',
                '_block' => 'icon_list',
                'title' => $t('What you get', 'Was Sie bekommen'),
                'columns' => '3',
                'items' => [
                    ['_uid' => 'b1000000000000e1', '_block' => 'icon_list_item', 'icon' => '', 'text' => $t('Jobs in every field', 'Stellen in jeder Branche')],
                    ['_uid' => 'b1000000000000e2', '_block' => 'icon_list_item', 'icon' => '', 'text' => $t('Alerts by email', 'Benachrichtigungen per E-Mail')],
                    ['_uid' => 'b1000000000000e3', '_block' => 'icon_list_item', 'icon' => '', 'text' => $t('No account needed to apply', 'Bewerben ohne Konto')],
                ],
            ],
            [
                '_uid' => 'b10000000000000f',
                '_block' => 'flip_cards',
                'columns' => '2',
                'cards' => [
                    [
                        '_uid' => 'b1000000000000f1',
                        '_block' => 'flip_card',
                        'title' => $t('For employers', 'Für Arbeitgeber'),
                        'intro' => $t('Post, edit and close your jobs.', 'Stellen ausschreiben, ändern und schliessen.'),
                        'details' => $t('<ul><li>A job goes live after a review.</li><li>Applications come by email.</li></ul>', '<ul><li>Eine Stelle geht nach einer Prüfung online.</li><li>Bewerbungen kommen per E-Mail.</li></ul>'),
                    ],
                    [
                        '_uid' => 'b1000000000000f2',
                        '_block' => 'flip_card',
                        'title' => $t('For applicants', 'Für Bewerbende'),
                        'intro' => $t('Search, save and apply.', 'Suchen, merken und bewerben.'),
                        'details' => $t('<p>Every job shows its salary range and where it is.</p>', '<p>Jede Stelle zeigt ihre Lohnspanne und ihren Ort.</p>'),
                    ],
                ],
            ],
            [
                '_uid' => 'b10000000000000c',
                '_block' => 'columns',
                'columns' => [
                    'layout' => '1-1',
                    'areas' => [
                        'c1' => [['_uid' => 'b1000000000000c1', '_block' => 'text', 'body' => '<h2>Two columns</h2><p>The columns block holds other blocks in a column layout the site lists.</p>']],
                        'c2' => [['_uid' => 'b1000000000000c2', '_block' => 'text', 'body' => '<p>Below a width of its own, the columns stack, so it works in a narrow space as in a wide one.</p>']],
                    ],
                ],
            ],
            [
                '_uid' => 'b100000000000010',
                '_block' => 'section',
                'title' => $t('A section', 'Ein Abschnitt'),
                'anchor' => 'section',
                'menu_label' => $t('Section', 'Abschnitt'),
                'blocks' => [
                    ['_uid' => 'b100000000000101', '_block' => 'text', 'body' => '<p>A section groups blocks under a title, with an anchor for a one-page menu and a background the site names in <code>config/blocks.php</code>.</p>'],
                ],
            ],
        );

        return [
            'title' => 'Blocks',
            'slug' => 'blocks',
            'sections' => $sections,
            // In the site's default language, which every page of the site falls back to.
            '_seo' => ['description' => [$this->locales->default => 'One of every block of the Preflow block library, as a starter site renders it.']],
        ];
    }

    /**
     * Publishes the working copy through Folio, unless the published copy already matches it:
     * a rerun then adds no revision.
     */
    private function publish(DataManager $data, string $type, string $id): void
    {
        $record = $data->findType($type, $id);
        if ($record !== null && $this->publisher->state($record) !== PublishState::Published) {
            $this->publisher->publish($record, SeedActor::MARKER);
        }
    }
}
