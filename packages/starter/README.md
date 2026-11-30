# Preflow Jobs

A small job board to read, run and copy. It shows three things on the same models: server-rendered pages, components that update parts of a page with HTMX, and a JSON REST API. It runs on SQLite, so there is no database server to set up. It has no Node, no npm and no build step.

## Quick start

```bash
composer create-project preflow/starter myapp
cd myapp
php preflow serve
```

Open `http://localhost:8080`. Use that exact address: `APP_URL` in `.env` and the CSRF origin check both expect it. If you open the app as `127.0.0.1:8080`, the login form will refuse you.

`create-project` copies `.env`, makes an app key, creates the database and fills it with demo data. At the end it prints the demo login:

```
Demo employer: employer@example.com / demo-employer (sign in at /employer)
```

This password is public demo data. `APP_DEBUG=0` only stops the seeder from running; it does not remove an account that already exists. The account lives in the SQLite file in `storage/data`, so never upload that file from a dev install (see "Deploy on shared hosting").

## Tour

| Open | What you see | Where it lives |
|---|---|---|
| `/` | Home page with the latest jobs | `app/pages/index.twig`, `app/Components/LatestJobs/` |
| `/jobs` | Search and filter, 12 jobs per page | `app/pages/jobs/index.twig`, `app/Components/JobSearch/`, `app/Jobs/JobFilters.php` |
| `/jobs/<slug>` | One job, with more jobs from the same company | `app/Controllers/Site/JobController.php`, `app/pages/_views/job.twig` |
| `/companies/<slug>` | A company and its open jobs | `app/Controllers/Site/CompanyController.php`, `app/pages/_views/company.twig` |
| `/employer` | Sign in, then add, edit, publish and unpublish your jobs | `app/Controllers/Site/EmployerAuthController.php`, `EmployerJobController.php`, `app/pages/_views/employer/` |
| `/api/jobs` | The same jobs as JSON | `app/Controllers/Api/JobsController.php` |
| `/api/content/company` | Any type you list, read and written by the core classes | `app/Controllers/Api/ContentController.php` |

A few more things to know:

- Both the pages and the API search through `app/Jobs/JobSearch.php`. The rules for a job live once, in `app/Models/Job.php`: the employer area's form saves through `app/Jobs/JobWriter.php`, the API through the core's write class and `saveType()`, and both run them.
- `app/Jobs/JobResource.php` decides how a job looks on the site's pages (the job cards). The API reads a job with the core's read class instead (`Preflow\Data\Records\RecordOutput`), so it names each field as the model does.
- `php preflow routes:list` lists the routed paths. What middleware answers, such as `/sitemap.xml` and `/robots.txt`, isn't listed.
- Employers sign in on the `employers` guard (`config/auth.php`), the default one, with `'population' => 'employers'`: they are no staff. Adding `preflow/folio` to this starter as it is stops the boot with a message, so the content admin never opens to employers. Folio needs a staff guard of its own; `preflow/starter-folio` is this starter with one, and Folio's README ("Staff login") shows how to set one up. **An app made from this starter before 0.65 that added Folio:** add `'population' => 'employers'` to the employers guard in your `config/auth.php` (your copy doesn't have it). Without it every employer keeps full access to the admin.

## Try this

**1. Add a filter.** Let visitors filter by a minimum salary.
- Add `salaryMin` to `JobFilters` (`app/Jobs/JobFilters.php`). It must never throw: turn anything odd into the default. Add it to `toState()` too: that is what the search component keeps between its actions.
- Add a `where('salaryTo', '>=', ...)` to `JobSearch::matching()` (`app/Jobs/JobSearch.php`).
- Add an input to `app/Components/JobSearch/JobSearch.twig`. The page, the search as you type (the component's `search` action) and `/api/jobs` all pick it up, because they share `JobFilters`.

**2. Add a field to Job, end to end.** For example `applyUrl`.
- Add a column in a new migration, `php preflow make:migration`, then `php preflow migrate`.
- Add the property with `#[Field]` and `#[Validate]` to `app/Models/Job.php`.
- Add the name to `EDITABLE` in `app/Jobs/JobWriter.php` and to `WRITABLE` in `app/Controllers/Api/JobsController.php` (the API reads it without more work).
- Add it to `toArray()` in `app/Jobs/JobResource.php`.
- Add a form field in `app/pages/_views/employer/form.twig` and show it in `app/pages/_views/job.twig`.

**3. Add an API endpoint.** For example `GET /api/places`, the list of places that have jobs.
- Create `app/Controllers/Api/PlacesController.php` with `#[Route('/api/places')]` and a `#[Get('/')]` method.
- Take `JobSearch` in the constructor and return `Json::data($jobs->places())`.
- Run `php preflow routes:list` and `curl http://localhost:8080/api/places`. Controllers are found by their attributes, so there is nothing to register.

## The API

Everything is under `/api` and answers JSON. A response is `{"data": ..., "meta": ...}`. An error is `{"message": "..."}`, and a validation error (422) adds `"errors": {"field": ["message"]}`. In debug mode errors also carry a `debug` key. With `APP_DEBUG=0` it is gone.

A record reads as the core's read class gives it: `"_id"`, then each field by its name in the model (`employmentType`, `salaryFrom`), a relation as the related record's id (`"company": "<id>"`). The controller adds what the core does not know, such as a job's page (`"_url"`). A write sends the same names, and only what changes.

Reading is public:

```bash
# Jobs, 12 per page. Filters: q, place, type, remote, page
curl "http://localhost:8080/api/jobs?type=full_time&remote=hybrid&page=1"

# One job, by its id
curl http://localhost:8080/api/jobs/782fa59586f012609c8e476cb0dee275

# Companies, and one company with its open jobs
curl http://localhost:8080/api/companies
curl http://localhost:8080/api/companies/lumen-harbor

# The generic API: what it serves, a page of companies, one company (?locale=de picks a language)
curl http://localhost:8080/api/content
curl http://localhost:8080/api/content/company
curl http://localhost:8080/api/content/company/<id>
```

`app/Controllers/Api/ContentController.php` serves the types in its `TYPES` list, nothing else, through the core's description, read and write classes. Its `mayWrite()` says who may write each type: an employer changes their own company (`PATCH /api/content/company/<id>`, with a token) and creates none.

The list answers with a `meta` block: `page`, `per_page`, `total`, `last_page`. Odd filter values never cause an error: they fall back to the default, and a page past the last one is an empty list.

Writing needs a token. Create one for an employer from the command line. It is shown once:

```bash
php preflow auth:token employer@example.com --name=my-script
php preflow auth:token --list employer@example.com
php preflow auth:token --revoke=<token-id>
```

Send it as a bearer token:

```bash
TOKEN=<the token>

# Create a job. "status" is draft (the default) or published.
curl -X POST http://localhost:8080/api/jobs \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"title":"Support Engineer","place":"Zurich","employmentType":"full_time","remote":"hybrid","description":"Help our customers get unstuck, kindly and quickly.","status":"published"}'

# Change a job, or publish and unpublish it
curl -X PATCH http://localhost:8080/api/jobs/<id> \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"status":"draft"}'

# Delete a job
curl -X DELETE http://localhost:8080/api/jobs/<id> -H "Authorization: Bearer $TOKEN"
```

- `employmentType` is `full_time`, `part_time`, `contract` or `internship`. `remote` is `no`, `hybrid` or `full`. `description` is Markdown, at least 30 characters.
- The server sets `company` (the token's), `slug` and the dates. A body that names one of them, or a key that is no field, gets a 422 naming it: nothing is dropped without a word.
- No token gives 401. A missing job gives 404. A job of another company gives 403, not 404. That is on purpose: the ids of jobs you create are random and unguessable, so the answer reveals nothing, and a client gets a clearer message. (The demo seed's ids are not random: they are fixed md5 values, so the demo data is the same on every install.)
- A draft is not visible on the public read routes. Only its owner sees it, in the answer to a write.

**Never put cookie-authenticated (session) routes under `/api`.** `/api` is exempt from CSRF checks in `config/csrf.php`, because its write routes take bearer tokens only, which a browser never sends by itself. A route that trusts the session cookie under `/api` would be open to forged requests.

**CORS** is off. To let a browser app on another origin call the API, list the origin in `config/api.php`:

```php
'cors' => ['origins' => ['https://app.example.com']],
```

## API only

You can run the app as a pure API. Delete these three paths:

```bash
rm -rf app/Components app/pages app/Controllers/Site
```

The page tests need the pages, so remove them too: delete `tests/Site` and the `Site` suite in `phpunit.xml`. Then `composer test` still passes: the `Unit`, `Api` and `ApiOnly` suites run against the app without its frontend.

`tests/ApiOnlyTest.php` proves it without you deleting anything. It copies the project without those three paths, runs the `Api` suite against the copy, and checks that `/jobs` is a 404 while `/api/jobs` still answers.

## The page cache

Pages for visitors who are not signed in are kept as finished HTML (`config/page_cache.php`). It is switched on, but it is off while `APP_DEBUG=1`, which is what `.env` has after `create-project`. That way you always see your latest edits while you work.

To watch it work, set `APP_DEBUG=0` in `.env`, restart `php preflow serve`, and ask for a page twice. Use a GET (`-D -`): a HEAD request (`curl -I`) is never stored.

```bash
curl -s -o /dev/null -D - http://localhost:8080/jobs | grep -i x-page-cache   # miss
curl -s -o /dev/null -D - http://localhost:8080/jobs | grep -i x-page-cache   # hit
```

Publishing or changing a job refreshes the pages that show it. You clear nothing by hand. A signed-in employer is never served from the cache. Searching does not start a session, so a visitor who searches keeps getting cached pages. To empty the cache: `php preflow cache:clear pages`.

## Tests

```bash
composer test
```

This runs PHPUnit with four parts:

- `Unit`: small classes without the app, like `JobFilters`.
- `Site`: the pages, the search, the employer area, the page cache and the seed.
- `Api`: the REST API.
- `ApiOnly`: `tests/ApiOnlyTest.php`, which runs the `Api` suite on a copy without the frontend.

The starter ships HTML snapshot files (`tests/Site/__snapshots__`). After changing the home page or the job search, run the tests once with `UPDATE_SNAPSHOTS=1`, read the diff and commit the files.

Run one part with `vendor/bin/phpunit --testsuite Api`. Every test boots the real app on a temporary copy with its own SQLite file, so `storage/data` is never touched. The copy links to the project's `vendor/`, so the packages you install (and the field types, blocks, translations and commands they bring) are there in tests too. Making that link needs the right to create symbolic links: on Windows, turn on Developer Mode (or run the tests in WSL).

`composer.json` sets `php-http/discovery` to `false` under `config.allow-plugins`. `preflow/ai` passes its own HTTP client, so the plugin is not needed; left on, it would rewrite your `composer.json`, and an older Composer stops a non-interactive install on a plugin nobody has decided.

App config files: `config/<name>.php` is read with `$app->configFile('<name>')` (see the Config section of the core README).

## Deploy on shared hosting

1. Upload the project and run `composer install --no-dev`. Do not upload `storage/data/*.sqlite` from a dev install: it holds the public demo account. Production starts with a fresh database, made by the steps below (`migrate`, then `employer:create`).
2. Create `.env` from `.env.example`. Set `APP_DEBUG=0` and a real `APP_URL` with its scheme, like `https://jobs.example.com`.
3. Run `php preflow key:generate` and `php preflow migrate`.
4. Do not run the demo seed. It refuses to run with debug off, and its password is public. Create the first account with `php preflow employer:create you@example.com --company="Your Company"`. It prints a password once.
5. Add this cron job. It rebuilds the pages that the page cache marked as outdated:
   ```
   * * * * * cd /path/to/app && php preflow pages:work
   ```
6. Point the document root at `public/`.
7. Run `php preflow optimize`. Run it again after every deploy.

The database is a SQLite file in `storage/data`. Keep that folder writable, and back it up. To use MySQL instead, change `config/data.php`: add a `mysql` driver and make it the `default`.

## Upgrading Preflow

```bash
composer update "preflow/*"
php preflow migrate
php preflow optimize
composer test
```

Read the upgrade notes in the Preflow release before you update.
