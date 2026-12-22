# preflow/analytics

Counts the visits to your site on the server, so you can answer "how many people came, and what
did the machines read?" without a cookie or a stored IP address. A small script that measures time
on page is optional and off by default.

## The problem it solves

Most site statistics are wrong in two ways.

- **They count machines as people.** Search engines, monitors, scanners and AI crawlers all ask
  for pages. Counted as visitors, they make a quiet site look busy.
- **They watch people to do it.** A cookie or a script in the page follows a visitor around, and
  a log of raw IP addresses is personal data you now have to guard.

`preflow/analytics` counts on the server, from the request the site already answered. Each
request is put into one of four classes, so a person is not mixed up with a crawler. It stores
no raw IP, sets no cookie and starts no session.

Analytics is **off by default**. Off, the package binds a store that keeps nothing and runs
nothing per request.

## What it never stores

- **The IP address.** It is used for two things, in memory, after the response has gone out: to
  make the visitor hash and to look up the network it belongs to. Then it is dropped. It is not
  in a row, a log line or the debug toolbar. A failure is logged by its class name only, because
  a driver's message could quote the address.
- **A cookie or a session.** Nothing is set or started. (To leave out signed-in staff, the
  staff check reads a session the site already has.)

A visitor is this hash, in words: the first 32 hex characters of an HMAC-SHA256 of the client's
network and the user agent, keyed with the day's random salt and the site URL. The "network" is
an IPv4 address as it is, or an IPv6 address by its /64 prefix. The salt is made on the day's
first request and kept only for that day. When the day is final its salt is deleted, so nobody,
you included, can work out which hash an address and user agent would have made. A hash cannot
be linked to a person or to another day.

What is stored per request: the day, the time, the page (host, path, the allowed query
parameters), the kind, the visitor hash, the class and its signals, the user agent, a referrer
from another site (host and path), the network's name and number (ASN), the browser, system
and device the user agent names, the two-letter country code (only with `geo` on and the country
list imported), and where the visit came from: the source and the four campaign values
(`utm_medium`, `utm_campaign`, `utm_content`, `utm_term`). Raw request rows are deleted after
`retention_days`.

An event (see "Recording events from your app") is a row of its own: the day, the time, the
visitor hash, the page view it happened on (when there is one), the class, its name, its
properties and its origin (`app` for your code, `script` for the page script). It has no IP and no
user agent of its own: it is tied to a visitor only by the day's hash, like a page view.

## Install

In this order:

1. `composer require preflow/analytics`
2. Add `Preflow\Analytics\AnalyticsServiceProvider` to `config/providers.php`.
3. Turn it on in `config/analytics.php`:

   ```php
   return [
       'enabled' => true,
   ];
   ```

4. `php preflow migrate`

Turn it on before you migrate: the step that creates the `analytics_*` tables
(`analytics.tables`) is registered only while analytics is on. A request never creates a table.
Until you have migrated, requests are not counted and one warning says so.

- The cron line is the one the site already has for `preflow/devtools`. `pages:work` also runs
  the analytics background work (see "Days"):

  ```
  * * * * * cd /path/to/site/current && php preflow pages:work >/dev/null 2>&1
  ```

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

Each request the site answers is looked at once, whoever answered it: a page, the page cache, a
Markdown view or `/llms.txt`. The work runs after the response has gone out, so a visitor never
waits for it, and if it fails the page is unchanged (one warning is logged).

What it costs: the user agent is read by DeviceDetector, whose rules are YAML that takes about
0.3 s of CPU to parse. The parsed rules are kept as PHP files in `storage/analytics/cache`
(written on the first counted request; opcache keeps them compiled), so a fresh PHP process
classes a request in about 40 to 60 ms instead.

- Counted: a `GET` answered `200` with HTML (`html`), Markdown (`markdown`), `/llms.txt` or
  `/llms-full.txt` (`llms`), or an RSS, Atom or JSON feed (`feed`). A `GET` answered `404` with
  HTML is counted as `not_found`, apart from page views.
- Not counted: other methods, the admin and other non-public paths, the API prefixes, editor
  previews, `exclude_paths` (a prefix covers whole path segments: `/intern` covers `/intern/x`,
  not `/internal`), and signed-in staff who hold `analytics.view` (everyone signed in with
  `exclude_signed_in`). Staff are only recognised with `preflow/auth`; without it nobody is
  left out.
- Of the query string only `utm_source`, `utm_medium`, `utm_campaign`, `utm_content`,
  `utm_term`, `ref` and `query_allowlist` are kept. A referrer is kept as host and path, and
  only when it is another site.

## The four classes

Each request gets one class, the first match winning. The reasons are kept with the request as
short signals (`ai:GPTBot`, `dd:Googlebot`, `hdr:no-lang`, ...), so a day can be classed again.

| Class | Means | Examples |
|---|---|---|
| `ai` | A **declared AI agent**: the user agent names itself as an AI crawler, or as an AI assistant fetching a page for a user. | `GPTBot`, `ClaudeBot`, `PerplexityBot` |
| `bot` | A client that names itself as a bot or tool: a search engine, a monitor, an SEO tool, an automated browser, a chat link preview, an empty user agent. Also a request whose referrer is on the referrer spam list. | `Googlebot`, an uptime monitor, `HeadlessChrome`, a fake referrer |
| `suspected` | Not declared, but unlikely to be a person: an outdated or forged browser, a request from a datacenter network, a missing `Accept` or `Accept-Language`, a very short user agent. | an old IE user agent, a browser request from a cloud provider |
| `visitor` | Everything else. | a browser |

Only what a client says about itself makes it `ai` or `bot`. A browser that looks outdated or
forged, and a request from a datacenter, never say who they are, so they are `suspected`, not
`bot`. The "declared" in "declared AI agent" is the point: the package counts the agents that
say who they are, and does not claim to find the ones that do not.

Add agents the shipped list does not know with `ai_agents`, and network names with
`datacenter_names`.

**Referrer spam.** Some clients request pages with a made-up referrer, so the site's owner sees
an unknown "source" and goes to look at it. No person arrives that way. A request whose referrer
host (or a parent domain of it) is on the referrer spam list is a `bot` with the signal `ref:spam`
and the bot name `referrer spam`, so it never shows up as a source. The list is optional:
`analytics:lists` downloads it as `referrer-spam.txt` into `lists_dir`. Without the file nothing
matches, and everything else works as before. `analytics:rescore` applies a newer list to the
days still kept.

## The page script (optional)

Without it the package counts page views and visits, but cannot tell how long anyone stayed. Turn
it on to get duration and bounce rate:

```php
// config/analytics.php
return ['enabled' => true, 'script' => true];
```

Then print the tag once in your layout, before `</body>` or in `<head>`:

```twig
{{ analytics_script() }}
```

What it sends: `left`, the milliseconds the page was visible (at most 30 minutes), and `engaged`,
whether the person scrolled, pressed a key, clicked or touched the page. It sends them once, when the page is hidden or left, with
`sendBeacon` to `/--p/e`, together with a token that works once.

Since 0.107 it also reports two kinds of click as events, so the navigation does not lose them
(it sends them with `sendBeacon` at the click):

- `outbound`: a click on a link to another host. The tag carries your site's own hosts (the
  request's host and the host of `app.url`), and a link to one of them is never outbound. A
  link to another name of the same site (an alias domain that is neither of those two) counts as
  outbound.
- `download`: a click on a link on your site whose path ends in one of `download_extensions`
  (default `pdf zip docx xlsx pptx odt ods csv dmg exe pkg mp3 mp4`).

Each carries one property, `url`: the host and path of the link, without the query (a query can
hold names or ids) and cut to 200 characters. One page view may report up to 20 of these; more are
dropped silently. A link that is not `http(s)` (`mailto:`, `tel:`, `#anchor`) sends nothing.

What it never does: set a cookie, use `localStorage`, `sessionStorage` or IndexedDB, read the
page's content, or count. A page view without the script is still a page view; the script only
adds time to a row that already exists. The tag prints only on responses that are counted, so
staff and excluded paths get none.

Two things to know:

- Each page carries its own token, so a CDN or shared cache in front of your HTML must not cache
  the pages. The package's own page cache is safe: it fills the token in on every request.
- The script is a separate file, served from your own domain (`/--p/s.js`; its beacon is
  `/--p/e`). The tag carries the request's CSP nonce when there is one. Only that one prefix
  answers; it is a non-public path, so it is never counted.
- The prefix is neutral on purpose: the default `/--p` says nothing about analytics, because
  blocker lists match names like `analytics`. Change it with `script_path` (it must match
  `^/--[a-z0-9][a-z0-9-]*$`, for example `/--stats`; anything else stops the app at boot). A
  blocker can still match a path it learns about, so a blocked script is possible on any name.
- A blocked script leaves a page that printed its token without a beacon. With the script on, the `no_script`
  check can then move a person who uses a blocker, even from one page. After you turn
  the script on, run `preflow analytics:rescore <from> <to> --dry-run` over a few days, and set
  `'no_script' => null` if the check moves real people.

A visit is **measured** when the script reported for one of its pages. The reader says how large a
share of the visits that is (`measured_share`), because duration and bounce rate only describe the
measured ones. A **bounce** is a measured visit of one page that the person did not engage with.

## Where visits came from

"12 visitors" says little until you know whether they came from a search engine, a newsletter or
a link on another site. So each visit gets one **source**, worked out on the server from what the
request already carried. Nothing is added to your links unless you want to.

The first of these that applies is the source:

1. `utm_source` in the page's query (`?utm_source=newsletter`): you tagged the link yourself, so
   that is what you want to see.
2. `ref` in the query (`?ref=producthunt`): the shorter tag many sites add on their own.
3. The referrer's host, grouped: `www.google.ch`, `google.de` and `google.com` all count as
   `Google`, `t.co` and `x.com` as `X`. A host in no group is its own name.
4. `(direct)`: none of these, for example a typed address or a bookmark.

Only the **first page view of a visit** decides. Once someone is on your site, every next page
has your own site as referrer, and a later page view with a referrer must not turn a direct visit
into a referred one. A link from your own pages is never a source. The campaign values
(`utm_medium`, `utm_campaign`, `utm_content`, `utm_term`) come from the same first page view.

Add your own groups with `source_groups`, as `'host' => 'Name'` (the exact host, without
`www.`). They are looked up before the shipped ones, so you can also rename or split a default:

```php
'source_groups' => [
    'news.example.org' => 'Partner newsletter',
    'm.example.org' => 'Partner newsletter',
],
```

A row keeps its query and referrer, so the source can be worked out again. When a day is
finalised (with any behaviour check on, which is the default) and when you run
`analytics:rescore`, the sources are worked out again with the current `source_groups`: a group
you add today also applies to the days whose raw rows are still kept.

## Recording events from your app

Page views tell you what people read, not what they did: a signup, a sent form, a booking. Your
app knows when that happens, so it says so. Inject `Preflow\Analytics\Events\AnalyticsEvents`
and record the event where it happens:

```php
public function __construct(private readonly AnalyticsEvents $events) {}

public function actionSignup(array $params = []): void
{
    // ... create the account ...
    $this->events->record('signup', ['plan' => 'pro']);
}
```

It is always bound, so the same code works with analytics on or off; off, `record()` does
nothing. The event is held until the response is out and then stored with the request, like a
page view, so it never slows the answer down.

Where it works: in any request from outside, whatever the method or answer. That includes a form
post, a component action (`/--component/...`, where most forms post), an API handler and a
non-public path such as a members area. None of those is ever a page view, but they are where
things happen. An event on a page view names that page view.

Where nothing is recorded: a path of `exclude_paths`, the page script's own prefix
(`script_path`), signed-in staff the counting leaves out, and everything while analytics is off.
Also outside a request (a command, a queued job) and in a render the app makes of itself (the
page cache warming a page, a preview): there is no visitor to tie the event to.

The rules, so an event stays a count and never becomes a channel for personal data:

- The name is 1 to 64 of `a-z`, `0-9`, `_`, `.`, `-`, in lower case, so `Signup` and `signup`
  never split one count in two.
- At most 5 properties. A property name is 1 to 32 of `a-z`, `0-9`, `_`; a value is a string of
  at most 200 characters. Nothing nested.
- `outbound` and `download` are reserved for the page script.
- At most 50 events per request.

A call that breaks a rule (a wrong name, a sixth property, a number as a value, even `null` as
the name) drops that event. The first such drop in a process logs one warning with the reason,
never the name or a value; it never throws into the response, so a visitor never sees an error
because of analytics.

**The class of an event.** An event first gets the class of its own request: a form posted by
`curl` is a `bot`'s event, not a visitor's. When the day is finalised or scored, an event takes the
class of its visitor's page view that day (the one it names, else the last one before it, else the
first one after it), so it moves
with its visitor-day: a visitor-day the behaviour checks move to `suspected` takes its events
along. An event whose visitor has no page view that day keeps its own class. The panels and
lists count visitor events only.

## Behaviour checks

Some clients look like a browser but do not act like a person. After a day ends, and when you run
`analytics:rescore`, up to six checks look at how each visitor-day behaved and move it from `visitor` to
`suspected`. A check only ever moves `visitor` rows; `ai` and `bot` rows are never touched, and one
page view alone is never evidence on its own (apart from `no_script`, below, and `swarm` and `burst`,
which look across many visitors).

| Signal | Check | Default |
|---|---|---|
| `beh:volume` | more page views than this in one day | `150` |
| `beh:timing` | a visit of at least `views` page views whose gaps are very even or very short | `['views' => 10, 'median_gap' => 2.0, 'spread' => 0.10]` |
| `beh:crawl` | this many different pages, none twice, none reached by a link on the site | `40` |
| `beh:no_script` | this many pages sent with the script and nothing came back from any of them | `1` |
| `beh:swarm` | one user agent made up almost only of single-page visitors without a referrer | `['visitor_days' => 30, 'share' => 0.9]` |
| `beh:burst` | an hour with `factor` times the usual number of one-page visits without referrer or campaign, and at least `min` | off (`null`); `'burst' => []` turns it on with `['factor' => 5.0, 'min' => 20]` |

```php
'behaviour' => [
    'volume' => 300,     // raise one threshold
    'swarm' => null,     // turn one check off
],
// 'behaviour' => false, // turn all of them off
```

You name only what you change; the rest keeps its default. Five checks are on by default; `burst` is
off until you name it (see below). `no_script` only has something to judge
with `script` on. A check cannot move a row without a reason: every move is written to the row as
its signal.

`no_script` judges from one page because a browser that ran the script always reports back (the
leave report, or an outbound or download event); a client that loaded the page and never did is not
a person's browser. Only the script counts: an event your app records with `record()` does not, so a
bot that loads a page and then posts a form is still caught. Pages sent without the script (script
off, or rows from before you turned it on) never count, so the check changes nothing until a site
turns the script on.

`burst` is **off by default**. It is for sites without the script that see crawlers come in hourly
bursts: a crawler that fetches single pages from many addresses shows up as a spike, at one hour of
the day there are far more one-page visits than at any other. On a real site it also moved many real
people (a newsletter or a shared link brings a crowd of one-page visits in one hour), so it only runs
when you ask for it. Turn it on, then run `analytics:rescore <from> <to> --dry-run` over a few kept
days right away: it shows what the check would move. Leave it on only if that is crawlers, not people.

To turn it on:

```php
'behaviour' => [
    'burst' => [],                  // on, with factor 5.0 and min 20
    // 'burst' => ['min' => 40],    // or with your own values; the rest are the starting values
],
```

How it works: after the other checks, it counts the visitor-days left that are bare single views (one page view, no
referrer, no `utm_*` or `ref` in the query, nothing reported back) per hour of your analytics
timezone. An hour fires when it has at least `factor` times the day's median hourly count (empty hours
count as 0, so on a quiet day the median is 0) and at least `min`; every bare single view of that hour
moves. On a day with a repeated or skipped hour (daylight saving) the 24 hours are still the 24
clock hours: the repeated hour counts both passes together.

Three checks can be wrong about real people, so look before you trust them. If a blocker stops the
script, `no_script` sees pages without a beacon (see "The page script"). `burst` can mistake a real
crowd for a crawler: a link shared in a chat app or a newsletter without tracking parameters brings
many people at once, each reading one page, and that is a burst. Add `utm_source` or `ref` to such
links so they count as a campaign, raise `min`, or leave `burst` off. And `swarm` can mistake a
crowd of real people for one client: frozen user agents (iOS Safari, Chrome with a reduced user
agent) plus clicks without a referrer from a newsletter or a messaging app look like many
one-page visitors of one client. Use the dry run, and raise the `swarm` values or set it to `null`
if it moves real people.

Preview a change before it counts: `preflow analytics:rescore 2026-12-01 2026-12-07 --dry-run`
prints, per day, how many visitor-days and page views would move to suspected per check, how many
would move back to visitor, and the rows classed again, and writes nothing.

The user agent signals are `ua:declared` (a client that says it is a crawler), `ua:lib` (an HTTP
library) and `ua:short` (a very short user agent). A declared crawler or library is now a `bot`.

## Days

A day is the date in the analytics timezone. Its totals grow as requests come in. Two hours
after the day ends, `pages:work` finalises it: the totals are rebuilt from the raw rows, the day
is scored with the behaviour checks and marked final, and its salt is deleted. `pages:work` also deletes raw rows older than
`retention_days`, but never those of a day that is still open.

A day is **provisional** while its numbers may still change. A day without any hit is final once
its end plus 2 hours has passed. A date in the future comes back as a provisional day of zeros.

## Networks, re-scoring and pruning

- `preflow analytics:lists` downloads the network lists into `lists_dir` and imports them:
  DB-IP's free ASN list and country list (monthly; the country list only while `geo` is on), the
  AWS, Google Cloud, Oracle and DigitalOcean ranges, and a public list of referrer spam hosts,
  which is only saved as `referrer-spam.txt` (the classifier reads it). A
  network is a datacenter when it comes from a cloud list or its name matches a datacenter name
  (the shipped list plus `datacenter_names`). A source that fails keeps its last import. Run it
  monthly. An import builds the new list aside, a small batch at a time, and switches to it at the
  end: requests are counted while it runs, and lookups answer from the old list until the switch.
  An import that breaks off leaves the old list in use, and the next one removes what it left. If
  a second import of the same list starts before the first has switched, the second replaces the
  list and the first reports that it was overtaken.
- `preflow analytics:rescore <from> [<to>]` (days as `YYYY-MM-DD`) classes the raw rows of those
  days again with the current lists and rules, scores them with the current behaviour checks,
  then rebuilds their totals. A final day stays final. Add `--dry-run` to see what would move
  (including a `visitor page views: <now> → <after>` line per day) and change nothing. If any day of the range has lost its raw rows to pruning, nothing is re-scored and the
  command names the days. The IP is never stored, so a row keeps the network it had: it becomes a
  datacenter only when its stored network name matches a datacenter name now.
- `preflow analytics:prune` deletes old raw rows now, by the same rule as `pages:work`.

## Configuration

Every key, with its default:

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
| `source_groups` | `[]` | More hosts counted under one source name: `'host' => 'Name'` (exact host, without `www.`). Looked up before the shipped groups. See "Where visits came from". |
| `geo` | `true` | Look up each visitor's country from DB-IP's country list (downloaded by `analytics:lists`). Off, nothing is downloaded or looked up. Only the two-letter country is stored, never the address. |
| `script` | `false` | The optional page script that measures time on page, see below. |
| `script_path` | `'/--p'` | The prefix the script and its beacon answer on: `/--p/s.js` and `/--p/e`. Must match `^/--[a-z0-9][a-z0-9-]*$`. |
| `download_extensions` | `['pdf', 'zip', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'csv', 'dmg', 'exe', 'pkg', 'mp3', 'mp4']` | Links ending in one of these are reported as `download` events by the script. |
| `behaviour` | see below | Thresholds of the behaviour checks. `false` turns all of them off. |

## Reading the stats in PHP

`Preflow\Analytics\AnalyticsReader` is bound whether analytics is on or not (off, it reads
nothing and answers zeros). Dates are `Y-m-d` in the analytics timezone, both ends included, at
most 366 days at once. A bad date, a range over 366 days, an unknown class or a limit out of
bounds throws `\InvalidArgumentException` with the reason.

```php
$reader = $container->get(AnalyticsReader::class);
[$from, $to] = $reader->range(null, null);            // the last 30 days, ending today
$summary  = $reader->summary($from, $to);             // totals, previous period, note
$days     = $reader->timeline($from, $to);            // one entry per day
$overview = $reader->overview($from, $to);            // summary + both periods' days, one read
$pages    = $reader->topPages($from, $to, 'visitor'); // class, family, limit, offset
$entries  = $reader->entryPages($from, $to);          // limit, offset; visitors only
$exits    = $reader->exitPages($from, $to);           // limit, offset; visitors only
$devices  = $reader->devices($from, $to, 'browser');  // 'device' (default), 'browser' or 'os'; limit
$agents   = $reader->aiAgents($from, $to);
$bots     = $reader->bots($from, $to);
$missing  = $reader->notFound($from, $to);
$why      = $reader->suspectedReasons($from, $to);    // suspected page views per signal group
$sources  = $reader->sources($from, $to);             // limit, offset; where visits came from
$referrers = $reader->referrers($from, $to);          // limit, offset; the other sites' pages
$campaigns = $reader->campaigns($from, $to, 'utm_campaign'); // or utm_medium, utm_content, utm_term; limit, offset
$countries = $reader->countries($from, $to);          // limit
$events   = $reader->events($from, $to);              // limit, offset
$props    = $reader->eventProperties($from, $to, 'signup'); // limit, offset
$can      = $reader->availability();                  // what the data can show yet
$rows     = $reader->export('pages', $from, $to);     // a generator: the whole table
```

What to know about the numbers:

- **Visitors are per day.** A period's visitors are the sum of its days' visitors, so every
  answer with a period's visitors carries `visitors_counted_per_day: true` and this note:
  `A person who comes back on another day counts again.`
- **`summary()`** gives totals per class (`visitors`, `visits`, `page_views`) plus `not_found`,
  and the same for the previous period of equal length directly before. `not_found` counts
  visitors only: a scan by a bot does not bury the broken links people hit.
- **`overview()`** answers `summary` together with `timeline` and `previous_timeline` (the
  previous period's days), from one read. Use it when a page shows the totals and a chart of both
  periods (Folio's Analytics page does), instead of `summary()` plus two `timeline()` calls.
- **`engagement`** (in `summary()` and `overview()['summary']`, and `previous_engagement` for the
  comparison period) is `null` when the store cannot measure or no visit of the period is
  measured. Otherwise it has `measured_visits`, `visits` (the period's visitor visits, the number
  in `totals`), `measured_share` (0 to 1), `duration_seconds` (mean per measured visit) and
  `bounce_rate` (0 to 1, of the measured visits). Read the rates together with the share: with few
  visits measured they are a hint, not a count.
- **`suspectedReasons()`** answers, per group, how many suspected page views have a signal of it:
  `datacenter`, `headers`, `user_agent`, `volume`, `timing`, `crawl`, `no_script`, `swarm`, `burst`. All
  keys are always there. A page view can have signals of two groups, so the numbers add up to
  more than the suspected total. A store that cannot tell answers `[]`.
- **`AnalyticsReader::change($now, $before)`** gives the change in percent, rounded to one
  decimal, or `null` when `$before` is 0 (show "new", not a percentage).
- **`entryPages()`, `exitPages()` and `devices()`** count the visitor class only. A visit is one
  visitor's run of page views with gaps of at most 30 minutes; device counts are daily visitors
  added up over the period. A store without `VisitStats` answers `[]`.
- **`sources()`, `referrers()`, `campaigns()` and `countries()`** list where visits came from, most
  visits first, as `name`, `visitors` and `visits`. They count the visitor class only. The first
  page view of a visit decides its source and campaign, so a later page view with a referrer never
  turns a direct visit into a referred one; a link from the site's own pages is never a source. A
  visitor counts under one country per day. The names are stored as they are: `(direct)` (no
  referrer), `(not recorded)` (a page view from before sources were kept, until
  `analytics:rescore` fills it) and `unknown` (no country). Show them in your own words.
- **`events()` and `eventProperties()`** list the events by name (`name`, `count`, `visitors`) and
  one event's property values (`property`, `value`, `count`, `visitors`); an event counts once under
  each of its properties. Visitor class only.
- **`availability()`** answers `countries` (the setting `geo` is on and a country list is
  imported: otherwise a country panel has nothing to show), and `countries_since` and
  `events_since`, the first day with a country or an event (`null` for none). Use it to hide a
  panel or say "from this day on".
- **A store without the matching ability** (`Dimensions`, `EventStore`, `Availability`, `Exports`)
  answers `[]` or "not available", never an error.
- **`provisional_days`** lists the days of the period **and of the previous period** that may
  still change.
- **A day without hits** is zeros. A date in the future is a provisional day of zeros.

## Reading the stats over REST

Routes are registered when analytics is on, the site has an API prefix (`config/api.php`,
`/api` by default) and `preflow/auth` is set up with `config/auth.php`. Without an API prefix
or without configured auth there are no routes at all; the PHP reader above works regardless.

All routes are `GET`, under the first API prefix. They take `from` and `to` (`Y-m-d`; by default
the last 30 days ending today).

| Route | Answers | Extra query |
|---|---|---|
| `/api/analytics/summary` | totals, previous period, `provisional_days` | |
| `/api/analytics/overview` | `summary`, `timeline` and `previous_timeline` (the previous period's days), from one read | |
| `/api/analytics/timeline` | one entry per day | |
| `/api/analytics/pages` | the pages a class viewed most | `class` (`visitor`), `family`, `limit` (10), `offset` (0) |
| `/api/analytics/entry-pages` | the pages visits started on (visitors only) | `limit` (10), `offset` (0) |
| `/api/analytics/exit-pages` | the pages visits ended on (visitors only) | `limit` (10), `offset` (0) |
| `/api/analytics/devices` | visitors by device type, browser or operating system | `dimension` (`device`, `browser` or `os`), `limit` (10) |
| `/api/analytics/ai` | declared AI agents by family and kind | |
| `/api/analytics/bots` | known bots | `limit` (20) |
| `/api/analytics/not-found` | pages that answered not found to visitors | `limit` (20) |
| `/api/analytics/suspected` | suspected page views per reason group (`suspectedReasons()`) | |
| `/api/analytics/sources` | where visits came from | `limit` (10), `offset` (0) |
| `/api/analytics/referrers` | the other sites' pages visits came from | `limit` (10), `offset` (0) |
| `/api/analytics/campaigns` | the values of one campaign dimension | `dimension` (`utm_campaign`, `utm_medium`, `utm_content` or `utm_term`), `limit` (10), `offset` (0) |
| `/api/analytics/countries` | visitors' countries | `limit` (10) |
| `/api/analytics/events` | events by name | `limit` (10), `offset` (0) |
| `/api/analytics/events/properties` | one event's property values | `name` (required), `limit` (10), `offset` (0) |
| `/api/analytics/availability` | what the data can show yet (`availability()`), no period | |
| `/api/analytics/export/{table}.csv` | one whole table as CSV | `from`, `to` |

The list routes (`timeline`, `pages`, `entry-pages`, `exit-pages`, `devices`, `ai`, `bots`,
`not-found`, `suspected`, `sources`, `referrers`, `campaigns`, `countries`, `events`,
`events/properties`) carry the period in `meta`;
`pages`, `devices`, `not-found` and the new lists, which count visitors, also carry
`visitors_counted_per_day` and the note; `entry-pages` and `exit-pages` count visits and don't. `summary` has them in its data, and so does `engagement`. A bad query answers 422 with the reason; a limit is 1 to 100.

## Exporting a table

`/api/analytics/export/{table}.csv?from=&to=` answers one table of the period as CSV
(`text/csv; charset=utf-8`, downloaded as `analytics-<table>-<from>-<to>.csv`). `analytics:export
<table> <from> [<to>] [--output=<file>]` writes the same file to the screen or a file (`to` is
`from` when left out). It is the whole table, not the top 10 or 100 a panel shows: the database is
read in batches as the file goes out, so a year of pages is a long file, not a memory problem. An
unknown table is 404 (the command refuses it).

| Table | Columns |
|---|---|
| `days` | `day`, `class`, `visitors`, `visits`, `page_views`, `provisional` (1 while the day may still change) |
| `pages` | `host`, `path`, `views`, `visitors` |
| `entry_pages`, `exit_pages` | `host`, `path`, `visits` |
| `sources`, `referrers`, `utm_medium`, `utm_campaign`, `utm_content`, `utm_term`, `countries` | `name`, `visitors`, `visits` |
| `devices`, `browsers`, `os` | `name`, `visitors` |
| `events` | `name`, `count`, `visitors` |
| `event_properties` | `name`, `property`, `value`, `count`, `visitors` |
| `ai` | `family`, `kind`, `requests` |
| `bots` | `name`, `requests` |

The lists count the visitor class only, as the panels do; `ai` and `bots` are those classes' own.
Names such as `(direct)` and `unknown` stay as stored.

A text cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading `'`: a
path or a referrer is whatever a visitor sent, and a spreadsheet would run it as a formula.

From PHP, `AnalyticsReader::export($table, $from, $to)` is a generator of rows keyed by
`AnalyticsReader::EXPORT_COLUMNS[$table]`, and `Preflow\Analytics\Export\Csv::stream()` turns it
into CSV lines.

Nobody signed in gets 401, whatever the auth config says: the stats are never public. Someone
signed in without `analytics.view` gets 403.

## Using the reader in GraphQL

A resolver is a plain call to the reader. With any GraphQL library, a field resolves like this:

`$container` is the app's container (`$app->container()`), and `$access` is
`Preflow\Auth\Access\Access` from it (`$container->get(Access::class)`), which exists only with
`preflow/auth`:

```php
'analyticsTopPages' => static function (array $args) use ($container, $access): array {
    if (!$access->can('analytics.view')) {
        throw new \RuntimeException('Not allowed.');
    }
    $reader = $container->get(AnalyticsReader::class);
    [$from, $to] = $reader->range($args['from'] ?? null, $args['to'] ?? null);

    return $reader->topPages($from, $to, $args['class'] ?? 'visitor', null, $args['limit'] ?? 10);
},
```

Engagement and the reasons are the same kind of call:

```php
'analyticsEngagement' => static function (array $args) use ($container, $access): ?array {
    if (!$access->can('analytics.view')) {
        throw new \RuntimeException('Not allowed.');
    }
    $reader = $container->get(AnalyticsReader::class);
    [$from, $to] = $reader->range($args['from'] ?? null, $args['to'] ?? null);

    return $reader->summary($from, $to)['engagement'];
},
'analyticsSuspectedReasons' => static function (array $args) use ($container, $access): array {
    if (!$access->can('analytics.view')) {
        throw new \RuntimeException('Not allowed.');
    }
    $reader = $container->get(AnalyticsReader::class);
    [$from, $to] = $reader->range($args['from'] ?? null, $args['to'] ?? null);

    return $reader->suspectedReasons($from, $to);
},
```

The new lists are the same kind of call. One helper checks `analytics.view` and reads the range, so
no resolver forgets either:

```php
$read = static function (array $args, \Closure $call) use ($container, $access): array {
    if (!$access->can('analytics.view')) {
        throw new \RuntimeException('Not allowed.');
    }
    $reader = $container->get(AnalyticsReader::class);
    [$from, $to] = $reader->range($args['from'] ?? null, $args['to'] ?? null);

    return $call($reader, $from, $to);
};

'analyticsSources' => static fn (array $args): array => $read($args, static fn (AnalyticsReader $r, string $from, string $to): array => $r->sources($from, $to, $args['limit'] ?? 10, $args['offset'] ?? 0)),
'analyticsCampaigns' => static fn (array $args): array => $read($args, static fn (AnalyticsReader $r, string $from, string $to): array => $r->campaigns($from, $to, $args['dimension'] ?? 'utm_campaign', $args['limit'] ?? 10, $args['offset'] ?? 0)),
'analyticsEventProperties' => static fn (array $args): array => $read($args, static fn (AnalyticsReader $r, string $from, string $to): array => $r->eventProperties($from, $to, $args['name'], $args['limit'] ?? 10, $args['offset'] ?? 0)),
'analyticsAvailability' => static fn (array $args): array => $read($args, static fn (AnalyticsReader $r): array => $r->availability()),
```

`referrers()`, `countries()` and `events()` are written the same way. An export is a file, not a
field: use the REST route or `analytics:export`.

The reader does not check who asks: the resolver does, as above.

## In Folio

With `preflow/folio` 0.99.0 or later, list `analytics` in `config/folio/extensions.json` and Folio
shows *Dashboard → Analytics* to everyone who holds `analytics.view`. Analytics must be enabled and
migrated first (`php preflow migrate`); the screen says so in one line when it is not.

Every number on the screen comes from an `AnalyticsReader` call, so a REST client or a GraphQL
resolver sees the same. The screen shows visitors over time with the previous period, top pages, entry
and exit pages, devices, AI agents and bots. It also shows the average visit duration and the bounce rate
with a line saying how many visits were measured, and a "Why suspected" panel with the reasons behind the
suspected requests; these come from the reader's `engagement` and `suspectedReasons()`.

Since 0.107 (with `preflow/folio` 0.107.0 or later) it also shows:

- **Sources**, with three tabs: the sources, the referrers (the other sites' pages) and the
  campaigns (`utm_campaign`). `(direct)` and `(not recorded)` are shown as "Direct" and "Not
  recorded".
- **Countries**, the visitors' countries with the DB-IP credit. The panel is hidden while there is
  nothing to show (`geo` off or no country list imported). When the period starts before the first
  day with a country, a line says "Not recorded before <date>".
- **Events**, with three tabs: your app's events, the outbound links and the downloads (the
  script's `url` values). The same "Not recorded before" line applies.

Each panel and the chart have a small **CSV** link: the whole table of the panel's current tab for
the period on screen (Folio's `/analytics/export/{table}.csv`, the same file as the REST route), not
only the rows the panel shows.

Schema 2 stores entry pages, exit pages and devices; schema 3 stores duration, bounces and the
"Why suspected" groups. Both are made by `preflow migrate`. Migrating rebuilds the final days that still
have raw rows, so they get the new data. Older days, whose raw rows are gone, have no duration, bounce or
Why-suspected data and stay without it.

## Upgrading to 0.107

The page script moved from `/--analytics/` to `script_path` (default `/--p`), and the constants
`ScriptRoutes::PREFIX`, `SCRIPT` and `EVENT` are gone; read the configured prefix from
`AnalyticsConfig::$scriptPath` if your code built the URL itself. The tag that
`analytics_script()` prints already points at the new path.

Then, in this order:

1. `php preflow migrate`: schema 4 adds the source, campaign and country columns and the event
   tables. Migrating also rebuilds the final days that still have raw rows.
2. `php preflow analytics:lists`: downloads the country list (while `geo` is on) and the referrer
   spam list.
3. `php preflow analytics:rescore <oldest kept day> <yesterday>`: works out the sources and
   campaigns of the days whose raw rows are still kept, and applies the spam list to them.

What the panels show in between: until step 3, the page views from before the upgrade count as
source `(not recorded)`. Countries and events start on the day you deploy, because no older row
has them; the panels say "Not recorded before <date>" for a period that starts earlier, and a day
from before countries were looked up has no country totals at all, not a column of "Unknown".

## Never put personal data in event properties

An event's properties are stored as they are and shown to everyone who reads the stats. Put in a
plan name, a form's name or a button's label; never an email address, a name, an account number or
anything else that points at a person. The analytics promise (nothing about a person is stored) is
kept only if the app keeps it, and the export writes every property value out in a file that
travels. At most five properties of at most 200 characters are kept; anything else drops the event.

## Permissions

`analytics.view` reads the stats: the REST routes check it, and a GraphQL resolver checks it
itself (see above). `analytics.manage` is declared for the re-score and list actions, for an
admin screen that offers them; the CLI commands (`analytics:rescore`, `analytics:lists`,
`analytics:prune`) check no permission, as whoever runs them already has the server. Both are
declared in the group "Analytics" when `preflow/auth` is installed. With the default access
resolver every staff user holds `analytics.view`.

## What you don't have to do

For an ordinary site you write no code: turn it on, migrate, keep the cron line. The observer,
the hashing, the classes, finalising days and pruning all happen by themselves.

## One sentence to remember

Analytics counts each request once, on the server, as a person, a bot, a declared AI agent or
something suspicious, and keeps no address, cookie or session that could follow anyone.

## Credits and licence

MIT.

IP data by [DB-IP](https://db-ip.com): the DB-IP Lite ASN list and the DB-IP Lite Country list, licensed CC BY 4.0. It is
downloaded by `analytics:lists`, not shipped.

User agents are read with [matomo/device-detector](https://github.com/matomo-org/device-detector)
(LGPL-3.0).

The referrer spam list is Matomo's [referrer-spam-list](https://github.com/matomo-org/referrer-spam-list),
released into the public domain (no copyright). It is downloaded by `analytics:lists`, not shipped.
