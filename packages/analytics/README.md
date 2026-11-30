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
