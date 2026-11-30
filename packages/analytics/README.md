# preflow/analytics

Visits, page views, declared AI agents and bots, counted on the server. No cookie is set and
no IP address is stored: a visitor is a keyed hash of the day's random salt, the site URL, the
network part of the IP and the user agent, and the salt is deleted once the day is final.

Analytics is **off by default**. Off, the package binds a store that keeps nothing and runs
nothing per request.

## Install

```
composer require preflow/analytics
php preflow migrate
```

- Add `Preflow\Analytics\AnalyticsServiceProvider` to `config/providers.php`.
- Turn it on in `config/analytics.php`:

  ```php
  return [
      'enabled' => true,
  ];
  ```

- `preflow migrate` creates the `analytics_*` tables (the step `analytics.tables`). A request
  never creates a table.

## Storage

By default the rows live in an SQLite file of their own, `storage/analytics/analytics.sqlite`,
so a site on JSON storage works too. To keep them in a site storage that runs SQL (SQLite or
MySQL), name it:

```php
'storage' => 'mysql',
```

A name that is not a storage of `config/data.php` running SQL fails at boot, naming it.

The store is the interface `Preflow\Analytics\Store\AnalyticsStore`; `SqlAnalyticsStore` is its
SQL implementation and `NullAnalyticsStore` the one used while analytics is off.

## What is counted

Each request the site answers is looked at once, whoever answered it: a page, the page cache,
a Markdown view or `/llms.txt`. The work runs after the response has gone out, so a visitor
never waits for it, and if it fails the page is unchanged (one warning is logged).

- Counted: a `GET` answered `200` with HTML (`html`), Markdown (`markdown`), `/llms.txt` or
  `/llms-full.txt` (`llms`), or an RSS, Atom or JSON feed (`feed`). A `GET` answered `404` with
  HTML is counted as `not_found`, apart from page views.
- Not counted: other methods, the admin and other non-public paths, the API prefixes,
  `exclude_paths` (a prefix covers whole path segments), and signed-in staff who hold
  `analytics.view` (everyone signed in with `exclude_signed_in`).
- Of the query string only `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`,
  `utm_term`, `ref` and `query_allowlist` are kept. A referrer is kept as host and path, and
  only when it is another site.

Each request is classed, the first match winning: `ai` (a declared AI agent), `bot` (a known
bot, a client that names itself as a bot or tool such as an automated browser or a monitor, an
empty user agent), `suspected` (an outdated or forged browser, a datacenter network, a missing
`Accept` or `Accept-Language`, an HTTP library), else `visitor`. The reasons are kept with each
request as short signals (`ai:GPTBot`, `dd:Googlebot`, `hdr:no-lang`, …).

## Days, lists and re-scoring

A day is the date in the analytics timezone. Its totals grow as requests come in. Two hours
after the day ends, `pages:work` finalises it: the totals are rebuilt from the raw rows, the day
is marked final and its salt is deleted. `pages:work` also deletes raw rows older than
`retention_days`, but never those of a day that is still open. Run `pages:work` from cron every
minute (see `preflow/devtools`).

- `preflow analytics:lists` downloads the network lists into `lists_dir` and imports them:
  DB-IP's free ASN list (monthly) and the AWS, Google Cloud, Oracle and DigitalOcean ranges. A
  network is a datacenter when it comes from a cloud list or its name matches a datacenter name
  (the shipped list plus `datacenter_names`). A source that fails keeps its last import. Run it
  monthly.
- `preflow analytics:rescore <from> [<to>]` classes the raw rows of those days again with the
  current lists and rules, then rebuilds their totals. A final day stays final. A day whose raw
  rows were pruned is refused. The IP is never stored, so a row keeps the network it had: it
  becomes a datacenter only when its stored network name matches a datacenter name now.
- `preflow analytics:prune` deletes old raw rows now, by the same rule as `pages:work`.

## Configuration

| Key | Default | |
|---|---|---|
| `enabled` | `false` | Count requests. |
| `storage` | `'analytics'` | The storage, see above. |
| `retention_days` | `30` | How long raw request rows are kept, for re-scoring. Day totals are kept. |
| `exclude_paths` | `[]` | Path prefixes that are never counted. |
| `exclude_signed_in` | `false` | Leave out everyone signed in, not only staff with `analytics.view`. |
| `query_allowlist` | `[]` | Query parameters kept besides `utm_*` and `ref`. |
| `timezone` | `null` | The timezone days are counted in; `null` takes the app's. |
| `lists_dir` | `'storage/analytics/lists'` | Where downloaded network lists are kept. |
| `ai_agents` | `[]` | More AI agent tokens: `'Token' => ['family' => 'Name', 'kind' => 'crawler']` (or `'user'`). |
| `datacenter_names` | `[]` | More network names that mark a datacenter. |

## Permissions

`analytics.view` reads the stats; `analytics.manage` re-scores days and updates lists. Both are
declared in the group "Analytics" when `preflow/auth` is installed.

## Licence

MIT. Uses `matomo/device-detector` (LGPL-3.0).
