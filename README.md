# Lite View Counter

A WordPress plugin that counts views of single posts and ranks posts by them, built for busy sites behind page caches.

- **No cookie.** Full-page caches and CDNs keep serving cached pages.
- **Counted in the browser.** A small inline script sends one request per view, so pages served from a cache are counted too.
- **No MySQL write per view when Redis is there.** Views are buffered in Redis and written to MySQL in batches.
- **No postmeta writes.** Counting a view does not invalidate WordPress's cached query results.
- **No `GROUP BY`.** Ordering by views adds one `LEFT JOIN` and nothing else.

> **Status: 0.4.0, early release.** Fully tested in Docker (PHPUnit, WP-CLI and browser tests). Views and per-day history (0.3.0) run in production; link and download clicks (0.4.0) have run only on trial sites so far. The Powerkit adapter has not yet been tested against a real Powerkit install. Please report problems in the issue tracker.

It keeps a lifetime total per post and, since 0.3.0, a count per post per day. There is no unique-visitor de-duplication and no multisite network activation. The one wp-admin screen, Dashboard › View counts (editors and admins), lists the posts of every counted post type (pages too, when counted) with their imported, counted and total views, with sort, filters, a period choice (day, month or year range) and the flush status. Its History link opens one post's daily, monthly or yearly counts (see [Per-day history](#per-day-history)).

Requirements: PHP 8.1+, WordPress 6.4+, single site. MySQL 5.7+ or MariaDB 10.2+ is recommended (older servers work, see [Data](#data)). Redis is optional and needs the phpredis extension.

## Contents

- [Install](#install)
- [Configuration](#configuration)
- [Using the counts in a theme](#using-the-counts-in-a-theme)
- [Migrating from Post Views Counter](#migrating-from-post-views-counter)
- [Migrating from another counter](#migrating-from-another-counter)
- [Redis](#redis)
- [Flushing and system cron](#flushing-and-system-cron)
- [Popular-posts widgets (Powerkit)](#popular-posts-widgets-powerkit)
- [WP-CLI](#wp-cli)
- [Data](#data)
- [Per-day history](#per-day-history)
- [Link and download clicks](#link-and-download-clicks)
- [Known limits](#known-limits)
- [Rollout lessons](#rollout-lessons)
- [Uninstall](#uninstall)
- [Design documents](#design-documents)
- [Development](#development)

## Install

1. Copy the plugin to `wp-content/plugins/wp-lite-view-counter` and activate it.
2. Set any constants you need in `wp-config.php` (see below). With no constants it counts the `post` type, uses Redis if it can find one, and otherwise writes straight to MySQL.
3. Check the result with `wp lvc status`.

The table is created on `plugins_loaded`, on the first request after activation. If that fails, the error goes to the PHP error log and the plugin tries again on the next request.

## Configuration

All settings are constants in `wp-config.php`. There is no settings page.

| Constant | Values | Default | What it does |
|---|---|---|---|
| `LVC_BACKEND` | `redis`, `direct` | `redis` when phpredis is installed and a Redis host is set, else `direct` | Where each view is written first. `direct` writes to MySQL on every view. An unknown value means `direct`. |
| `LVC_ENDPOINT` | `rest`, `ajax` | `rest` | Where the browser sends views. Use `ajax` when anonymous REST requests are blocked (for example by a "Disable REST API" plugin). |
| `LVC_POST_TYPES` | comma list, e.g. `'post,news'` | `post` | Post types that are counted. |
| `LVC_FLUSH_INTERVAL` | seconds | `300` | How often buffered Redis counts are written to MySQL. Also how long cached view-ordered queries live. |
| `LVC_REDIS_DB` | integer | `15` | Redis database for the counts. Must not be the object-cache database (see [Redis](#redis)). |
| `LVC_REDIS_HOST` | host name or IP | `WP_REDIS_HOST` | Redis server for the counts. |
| `LVC_REDIS_PORT` | integer | `WP_REDIS_PORT`, then `6379` | |
| `LVC_REDIS_PASSWORD` | string, or `[user, password]` | `WP_REDIS_PASSWORD` | |
| `LVC_TABLE` | full table name | `{prefix}lite_view_counts` | Table name. Used as given, without the table prefix. Letters, digits and `_` only. |
| `LVC_DROP_TABLE_ON_UNINSTALL` | `true` | not set | Delete the counts table when the plugin is deleted (see [Uninstall](#uninstall)). |

Example:

```php
define( 'LVC_BACKEND', 'redis' );
define( 'LVC_POST_TYPES', 'post,news' );
define( 'LVC_REDIS_DB', 15 );
```

Keep the Redis password in an environment variable or in the existing `WP_REDIS_PASSWORD`, not in a file under version control.

### Filters and action

| Hook | Type | Use |
|---|---|---|
| `lvc_post_types` | filter, `string[]` | Change the counted post types after `LVC_POST_TYPES`. |
| `lvc_bot_pattern` | filter, regex string | Replace the bot pattern. Requests with an empty user agent or one that matches are answered 204 and not counted. The default matches bot, crawl, spider, slurp, preview, headless, lighthouse, curl, wget, python and common HTTP libraries. |
| `lvc_flush_interval` | filter, int seconds | Change the flush interval after `LVC_FLUSH_INTERVAL`. |
| `lvc_download_extensions` | filter, `string[]` | Change which file extensions count as downloads (see [Link and download clicks](#link-and-download-clicks)). |
| `lvc_flushed` | action, `array $counts` | Runs after each flush that wrote rows. `$counts` maps post ID to views added. Use it to clear caches. |

## Using the counts in a theme

```php
// Lifetime views (imported starting value + counted views). 0 when the post has none.
$views = lvc_get_post_views( get_the_ID() ); // or lvc_get_post_views() for the current post
```

Counts for all posts of a query are loaded in one `SELECT` when the query runs, so calling `lvc_get_post_views()` in a loop costs no extra queries.

Displayed counts come from MySQL. With the Redis backend they can be up to one flush interval behind.

The plugin has no display threshold. If the theme hides small counts (for example Overflow's `csco_minimum_views`), that rule stays in the theme.

### Ordering by views

```php
$popular = new WP_Query( array(
	'orderby'        => 'post_views',
	'order'          => 'DESC', // or ASC
	'posts_per_page' => 5,
) );
```

Posts are ordered by total views, then newest first. Posts with no views yet are included (as 0).

**`get_posts()` does not order by views by default.** `orderby=post_views` works through the `posts_clauses` filter, and `get_posts()` turns filters off (`suppress_filters` is `true`). Those queries sort by date instead. Use `WP_Query`, or pass `'suppress_filters' => false`:

```php
$popular = get_posts( array(
	'orderby'          => 'post_views',
	'suppress_filters' => false,
) );
```

## Migrating from Post Views Counter

1. **Copy the old totals.** On a fresh install, if the Post Views Counter table (`{prefix}post_views`) exists, its lifetime totals are copied into this plugin's `initial_value` column automatically. To copy them again later, run `wp lvc import pvc`. The import is safe to run again: it only overwrites `initial_value`, never the views this plugin counted. It skips post types that are not counted and posts that no longer exist.
2. **Update the theme.** Change Post Views Counter checks and calls to this plugin's function:

   ```php
   // Before
   if ( class_exists( 'Post_Views_Counter' ) ) {
   	echo pvc_get_post_views( $post_id );
   }

   // After
   if ( function_exists( 'lvc_get_post_views' ) ) {
   	echo lvc_get_post_views( $post_id );
   }
   ```

   Do not define a fake `Post_Views_Counter` class to keep old code working. Themes and plugins call its internals (`Post_Views_Counter()->query`), and other plugins switch features off when they see it.
3. **Change view-ordered queries** from Post Views Counter's ordering to `'orderby' => 'post_views'` (see [Ordering by views](#ordering-by-views)).
4. Deactivate Post Views Counter. Keep its table until you are sure you no longer need it.

## Migrating from another counter

If your old counter keeps one row per post in its own table, copy its numbers into `initial_value`:

```sh
wp lvc import table wp_old_view_counts --id-column=post_id --value-column=total
```

- `<table>` is the full table name, including the prefix.
- `--id-column` holds the post ID. `--value-column` holds the number to start from. If the old table splits counts (for example a seeded value and its own views), choose the lifetime column, usually `total`.
- The table needs one row per post ID. If it has several, which row wins is not defined. In that case, sum or choose the rows into a new table first, and import from that table.
- Names may contain only letters, digits and `_` (at most 64 characters). A missing table or column is an error, and nothing is written.
- Rows with a NULL or negative value are skipped, as are post types that are not counted and posts that no longer exist.
- The import is safe to run again. It only overwrites `initial_value`, never the views this plugin counted.
- It never runs on its own. On a fresh install, the plugin first seeds from the Post Views Counter table if that table exists. Run `wp lvc import table` after activation, and do not run `wp lvc import pvc` after it, because that would overwrite the values you imported.
- If the old counter buffers views (for example in Redis), flush that buffer into its table before you import. Views that are still in the buffer are not copied.

Then update the theme and view-ordered queries as in steps 2 and 3 above, and turn the old counter off.

## Redis

With Redis, each view is one `HINCRBY` and no MySQL write. A WP-cron job writes the counts to MySQL every flush interval.

The plugin reads `WP_REDIS_HOST`, `WP_REDIS_PORT` and `WP_REDIS_PASSWORD` (as used by Redis object-cache plugins) when its own `LVC_REDIS_*` constants are not set. It uses phpredis only.

### Use a separate database

Counts live in Redis database `LVC_REDIS_DB` (default 15), not in the object-cache database. Object-cache plugins run `FLUSHDB` on their database whenever the cache is flushed, which would wipe unflushed counts.

If `LVC_REDIS_DB` is the same database as the object cache on the same server (`WP_REDIS_DATABASE`, default 0), the plugin does not connect to Redis and uses `direct`. `wp lvc status` names the clash.

### Hosts that allow only database 0

Many managed Redis hosts, and Redis Cluster, allow only database 0. There `SELECT 15` fails, so **every view is written with `direct`**. Nothing breaks, but you get one MySQL write per view. `wp lvc status` shows `backend: direct` with the `SELECT` error and a warning.

If you use such a host, either set `LVC_BACKEND` to `direct` on purpose, or use a separate Redis server for the counts (`LVC_REDIS_HOST`).

### Eviction policy

Set Redis `maxmemory-policy` to `noeviction` or a `volatile-*` policy. **Do not use `allkeys-*`.** The count keys have no TTL, so `allkeys-lru` and similar policies can evict counts that were not flushed yet. `wp lvc status` prints the policy (when `CONFIG GET` is allowed) and warns on `allkeys-*`.

### Failures

If Redis cannot be reached, `SELECT` fails, or any Redis command throws, that view is written with `direct`. A Redis problem never turns a view request into an error.

Keys, all in `LVC_REDIS_DB`: `lvc:pending` (post ID → count), `lvc:flushing` (a batch being written), `lvc:flush_lock` (expires after 300 s).

## Flushing and system cron

The flush runs from WP-cron (event `lvc_flush`) every `LVC_FLUSH_INTERVAL` seconds. It takes a lock so only one flush runs at a time, moves the pending counts aside, and writes them in batches of up to 500 posts. A batch is removed from Redis only after MySQL accepted it; if a write fails, the flush stops and the rest waits for the next run.

**WP-cron runs only when the site gets traffic.** If `DISABLE_WP_CRON` is set, nothing flushes on its own. Run the flush from system cron instead, at the same interval:

```cron
*/5 * * * * cd /path/to/wordpress && wp lvc flush --quiet
```

`wp lvc status` warns when `DISABLE_WP_CRON` is set with the Redis backend.

The `direct` backend writes to MySQL on every view and needs no flush.

## Popular-posts widgets (Powerkit)

The `adapters/powerkit.php` adapter makes the Powerkit "Posts" widget rank by this plugin's counts when the widget is set to order by views. It ranks the top posts once every 15 minutes, keeps the result in a transient, and fetches only those posts. The widget's query then stays cacheable.

**Relative time frames mean something different.** Post Views Counter's "last month" counts views made in the last month. This plugin keeps only lifetime totals, so "last month" becomes **"posts published in the last month, ranked by all-time views"**. Check that this is acceptable for each widget that uses a time frame.

## WP-CLI

| Command | What it does |
|---|---|
| `wp lvc status` | Backend in use, why it is `direct` if Redis fell back, Redis db and `maxmemory-policy`, pending counts, next flush time, table row count, first history day, number of click targets, warnings. |
| `wp lvc flush` | Run one flush now. |
| `wp lvc import pvc` | Copy Post Views Counter lifetime totals into `initial_value`. Safe to run again. |
| `wp lvc import table <table> --id-column=<col> --value-column=<col>` | Copy another counter's values into `initial_value` (see [Migrating from another counter](#migrating-from-another-counter)). Safe to run again. |

## Data

The lifetime counts are in one table, `{prefix}lite_view_counts`. The history tables are described in [Per-day history](#per-day-history) and the three click tables in [Link and download clicks](#link-and-download-clicks). All six tables are created together (schema version 3):

| Column | Meaning |
|---|---|
| `post_id` | Post ID (primary key) |
| `initial_value` | Starting value from an import. Can be replaced without touching `views`. |
| `views` | Views counted by this plugin |
| `total` | `initial_value + views`, indexed. Used for display and ordering. |

A post with no row has 0 views. On MySQL 5.7+ / MariaDB 10.2+ `total` is a stored generated column; on older servers the plugin keeps it up to date in every write.

No view data is stored in postmeta or options. The only option is `lvc_schema_version`, the install marker. No IP address or user agent is stored, and no cookie is set.

## Per-day history

From 0.3.0 the plugin also counts views per post per day and per month. Dashboard › View counts can show the views in a day, month or year range, and each row's History link opens one post's daily, monthly and yearly counts.

- **History starts when 0.3.0 is installed.** Earlier views are in the lifetime total but have no dates. Imported counts (`initial_value`) never have dates, and imports never write history.
- **Days are in the site timezone.** A view belongs to the day it was recorded (the endpoint request), not the day it was flushed. Changing the site timezone later does not move stored rows.
- **Two more tables:** `{prefix}lite_view_counts_days` (one row per post per day) and `{prefix}lite_view_counts_months` (one row per post per month, kept so month and year ranges do not scan day rows). If you set `LVC_TABLE`, both names follow it.
- **Writes are atomic on InnoDB.** Each view (`direct`) or flush batch (`redis`) updates the lifetime count, the day row and the month row in one transaction, so they stay equal. On MyISAM the writes still run but a failure can leave them out of step. The plugin assumes InnoDB.
- **Size.** About 119 bytes per day row including indexes, measured on one site: roughly 55 MB a year at about 1,250 distinct posts viewed a day. The month table adds at most about 6.4 MB a year at about 4,700 posts. These are one site's numbers; yours scale with how many posts get views each day.
- **No retention.** History is kept forever. Nothing is deleted or rolled up; a retention setting is a later design item.
- **History page limits.** The Daily tab lists at most 366 days at a time; use Monthly or Yearly for longer ranges. Rows before the first recorded day show "no history". Reading history does not write anything.
- **Upgrading from 0.2.x.** The plugin creates the two tables on the first request after the update. If that fails (for example the database user cannot `CREATE TABLE`), counting views fails until the tables exist, because every write includes them. The plugin retries the install on every request and logs the failure, so either give the database user the right to create tables or create the two tables by hand (the statements are in `includes/Schema.php`). `wp lvc status` shows the history start day, or "none yet".
- **Buffered views at upgrade.** Views Redis buffered before the update (field `<post_id>`, no day) count toward the lifetime total only.
- **Downgrading to 0.2.x.** Run `wp lvc flush` until `wp lvc status` shows nothing pending, then `wp option update lvc_schema_version 1`, then install the old files. 0.2.x drops buffered `<id>:<date>` fields as malformed, so anything still pending is lost. 0.2.x also re-seeds the table from Post Views Counter over `initial_value` when the schema marker is not `1`, unless you reset it first. On a site with several servers, stop cron and flushing on the old nodes during a rolling deploy, because a 0.2.x node that holds the flush lock would drop the new fields.
- **Table name length.** `LVC_TABLE` must be at most 51 characters, because the name `{table}_click_months` must fit MySQL's 64-character identifier limit. A longer name makes the install fail and counting stops.

## Link and download clicks

From 0.4.0 the plugin also counts clicks on files and on links in post content. It works the same way as views: the click is sent from the browser, so pages served from a page cache are counted too.

**What is counted**

- **Files.** A link to a file under the uploads folder whose extension is on the download list, clicked on any front-end page (a post, a page, the home page, an archive).
- **Links.** A link to another site (`http` or `https`) that is written in the content of a post. The post must be published and of a counted type, and the click must happen on that post's own page.

A click is a click on the link in the browser. It is not a finished download. Clicks from logged-in users, previews, and automated browsers (`navigator.webdriver`) are not counted, and requests that match the bot pattern are answered 204 and dropped, as for views.

**How it works**

One small inline script in the footer listens for clicks, including middle clicks. It sends the link with `navigator.sendBeacon` (or `fetch` with `keepalive` when there is no beacon). The browser queues that request and follows the link at once, so the click is never delayed. No cookie is set. The same link clicked again in the same browser tab is not counted again. The server checks every request: a file must exist under the uploads folder, and a link must be in the content of the post it says it came from. A download is credited to that post only when the post's content links the file; otherwise it counts under no post. The server reads each link the way the browser does, so `https://example.com` and `https://example.com/` are one link, and every spelling of one file (http or https, percent-encoding) is one file.

Counts are buffered and written the same way as views (Redis batches, or `direct`).

**Where to see the counts**

- **Dashboard › Downloads & links** lists every target with its lifetime clicks. It has a kind filter (files or links), a URL search, sorting, and the same day, month or year range choice as View counts.
- **The History page of a post** (Dashboard › View counts › History) has a table "Links and downloads clicked from this post" for the range of the current tab.
- **`lvc_get_clicks( $url )`** returns the lifetime clicks of one file or link URL, and 0 when the URL is not known:

```php
$clicks = lvc_get_clicks( 'https://example.org/wp-content/uploads/2026/12/report.pdf' );
```

- **`wp lvc status`** shows the number of click targets.

**Which files count**

The default extensions are `pdf, zip, rar, 7z, doc, docx, xls, xlsx, ppt, pptx, odt, ods, odp, rtf, txt, csv, epub, mp3, mp4`. Change the list with the `lvc_download_extensions` filter. This example adds `epub3` and removes `txt`:

```php
add_filter( 'lvc_download_extensions', function ( array $extensions ): array {
	$extensions   = array_diff( $extensions, array( 'txt' ) );
	$extensions[] = 'epub3';
	return array_values( $extensions );
} );
```

**Privacy**

No IP address, user agent, referrer or page URL is stored, and no cookie is set. What is stored for a click is the target URL, the post it was clicked from, and the day. For a file the query string is dropped. A link keeps its query string, so do not put secrets in the links of your content.

**Data**

Three tables are added: `{prefix}lite_view_counts_targets` (one row per file or link, with its kind, URL and lifetime clicks), `{prefix}lite_view_counts_click_days` and `{prefix}lite_view_counts_click_months` (clicks per target, source post and day or month). Click counts start when this feature is installed, is kept forever, and is never imported. If you set `LVC_TABLE`, the names follow it. The plugin creates the tables on the first request after the update, like the history tables. Uninstalling with `LVC_DROP_TABLE_ON_UNINSTALL` removes them with the others (see [Uninstall](#uninstall)).

## Known limits

- **Anyone can inflate counts** by sending POST requests to the endpoint. There is no rate limiting. This is accepted for a display counter.
- **A crash can count a batch twice.** If the flush stops after MySQL accepted a batch but before it was removed from Redis, the next flush writes that batch again. This is accepted.
- **A dropped database connection can split a write.** If the connection drops in the middle of a history write, wpdb reconnects and runs the remaining statements outside the transaction, so history can hold views the lifetime count does not. This is rare (a database failover) and is accepted.
- **Counts lag** by up to one flush interval with the Redis backend.
- **A Redis server that silently drops connections slows views.** If Redis is unreachable in a way that drops packets instead of refusing the connection, each view request waits up to 1 second for the connection to time out, then is written with `direct` and logs one line to the PHP error log. The plugin remembers the failure only for that request. On a busy site this ties up PHP workers until Redis is back; watch for `[lvc] redis:` lines in the error log, or set `LVC_BACKEND` to `direct` while Redis is down. A refused connection (Redis stopped, host up) fails at once.
- **Ordering sorts in memory.** `orderby=post_views` joins the table and sorts by `COALESCE(total, 0)`, which MySQL cannot serve from the index. Fine at a few thousand posts (the reference site has about 4,500).
- **`get_posts()`** needs `'suppress_filters' => false` to order by views (see [Ordering by views](#ordering-by-views)).
- **Clicks are not finished downloads.** The plugin counts the click on the link. It does not know whether the file arrived.
- **Direct hits on a file URL are not counted.** A visit to a file URL from a search engine, an email or a shared link never runs the click script.
- **Only links in the post's own content are counted.** Links from menus, widgets, shortcodes or filters are not, because the server checks the raw `post_content` of the post.
- **Links to non-ASCII (IDN) domains need PHP's `intl` extension.** Without it those links are not counted.
- **Links in a password-protected post are not counted.** Its content is not public, so the endpoint answers the same for every link it is sent. Downloads from such a post still count, under no post.
- **A download is credited to a post only when that post's content links the file.** A download from a menu, a widget or a page whose content does not link the file counts under no post, so it is in the file's total but not on any post's History page.
- **Forged clicks can inflate counts**, like forged views. A forged request cannot create a new target unless it names a real file in uploads or a real link in published content, and one file is always one target.
- **Repeat views** of the same post in the same browser tab are not counted again. Views from logged-in users, previews and automated browsers (`navigator.webdriver`) are never counted.

## Rollout lessons

From replacing Post Views Counter on a high-traffic news site:

- **Create and seed the table from the CLI**, not from the first live requests, which would race to seed it: `wp plugin activate wp-lite-view-counter && wp lvc status`. Check that `table rows` is what you expect before purging the page cache.
- **Cached pages have no beacon** until the page cache and CDN are purged or expire, so views are not counted on them until then. Purge the page cache first, then the CDN; otherwise the CDN refills from stale page-cache files.
- **Check with real page requests**, not only WP-CLI. Some plugins register hooks only on web requests, so removing a hook can look done from the CLI and still run on the site.
- **Check the Redis object-cache drop-in** before relying on Redis. If it is not set to fail gracefully, the whole site goes down when Redis is down. This is separate from this plugin, which falls back to `direct` on its own.

## Uninstall

Deleting the plugin keeps the six tables (counts, history and clicks) and the install marker, so a reinstall keeps every count and does not import from Post Views Counter again. To delete the six tables, the marker and the Redis keys as well, set this before deleting the plugin:

```php
define( 'LVC_DROP_TABLE_ON_UNINSTALL', true );
```

## Design documents

Three files at the repo root record why the plugin works the way it does:

- [`REQUIREMENTS.md`](REQUIREMENTS.md): the problems with existing view counters on busy cached sites, and the reasons behind each rule (for example why Redis counts must not share the object-cache database). Start here.
- [`SPEC.md`](SPEC.md): the rules the code is built and tested against. Constraints (§C), interfaces (§I), invariants (§V, cited by the tests), the task list (§T) and a log of spec bugs found while building (§B).
- [`FORMAT.md`](FORMAT.md): the compact notation `SPEC.md` is written in.

A change in behaviour should update `SPEC.md` along with the code and tests.

## Development

Tests run in Docker (PHP 8.1 with phpredis, MySQL 8.0, Redis 7):

```sh
composer test          # PHPUnit
composer test:cli      # WP-CLI smoke test
composer test:browser  # Playwright: beacon behind a page cache, ajax mode with REST blocked
```

## License

Copyright (C) 2026 Opendream.

Licensed under the GNU General Public License, version 2 or (at your option) any later version. See [LICENSE](LICENSE).
