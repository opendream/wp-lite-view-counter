# WP Lite View Counter: requirements

Status: draft, 2026-12-16. Derived from a production replacement of Post Views Counter on a high-traffic news site, plus a survey of a second site with different constraints. This document is the starting point; it holds no code.

## Goal

A WordPress plugin that counts post views and ranks posts by them, without the costs that make common view counters unsafe on busy, cached sites:

- no cookie, so full-page caches keep working;
- no database write per view when a fast buffer is available;
- no postmeta writes, so WordPress's cached query results stay valid;
- no `GROUP BY` added to ordered queries.

It must work on any single-site WordPress install, with or without Redis, with the REST API open or blocked.

## Why existing counters hurt

Observed on the reference sites:

| Problem | Effect |
|---|---|
| Counter sets a cookie on every view | Page caches skip those responses, so every view reaches PHP |
| Counting in PHP on page render | Views served from a page cache (WP Super Cache, WP Fastest Cache, Cloudflare) are never counted |
| One MySQL write per view | Constant write load on small managed databases |
| View count stored in postmeta | Every `update_post_meta` bumps the posts `last_changed` key, which invalidates every cached `WP_Query` result in the object cache |
| Ordering by views with `GROUP BY` / `DISTINCT` | Slow listing queries; sites added hacks to strip the `GROUP BY` |
| Popular-posts widget with a relative time frame ("1 month ago") | The resolved timestamp changes every second, so the query result is never cached |

## Scope

In scope:

- counting views of singular posts (post types configurable);
- storing totals per post;
- reading counts for display;
- ordering `WP_Query` by views;
- importing starting values from other sources;
- small integration points for themes and widget plugins.

Out of scope for v1:

- per-day, per-week or per-month history (only lifetime totals). Added in v1.1 (2026-12-22): editors asked to see views by day, month and year with filters, then for From–To ranges. Per-day and per-month tables are written with the totals, because summing raw day rows on every admin page was too slow on a small managed database (32 MB buffer pool); see SPEC C23;
- charts in wp-admin (a read-only list of lifetime totals was added on 2026-12-21: editors asked to see which posts are read without running WP-CLI; v1.1 adds a period choice to it and a per-post history table with inline bars, still no charts);
- multisite network activation;
- exact de-duplication of unique visitors;
- an `apcu` buffer backend (dropped 2026-12-16: each server keeps its own counts, a PHP-FPM restart loses unflushed counts, and APCu cannot move the pending set aside atomically for a flush);
- the `file` buffer backend and CSV import (moved to v1.1 on 2026-12-16: the file backend's flush has a race that can lose views and must be fixed in this spec first, and go-live needs only the PVC import).

## Data model

One table, `{prefix}lite_view_counts` (name configurable):

| Column | Type | Meaning |
|---|---|---|
| `post_id` | bigint unsigned, primary key | Post ID |
| `initial_value` | bigint unsigned, default 0 | Starting value from an import (old counter, analytics). Can be replaced later without touching `views` |
| `views` | bigint unsigned, default 0 | Views counted by this plugin |
| `total` | stored generated column `initial_value + views`, indexed | Used for display and ordering |

Rules:

- Never write view data to postmeta or options.
- A missing row means 0 views.
- Replacing `initial_value` (for example with more accurate analytics numbers) must not change `views`.
- Requires MySQL 5.7+ or MariaDB 10.2+ for stored generated columns. If not available, maintain `total` in every statement that writes `views` or `initial_value` (direct writes, flushes and imports) instead.

## Counting

### Client side

- Print a small inline script only on singular views of counted post types.
- Do not print it for logged-in users or previews. Logged-in users normally get uncached pages, so this needs no client check.
- Send one POST per page view with `navigator.sendBeacon`, falling back to `fetch(..., {keepalive: true, credentials: 'omit'})`.
- Skip repeat views of the same post in the same tab with `sessionStorage`. No cookies, no localStorage identifiers.
- Skip when `navigator.webdriver` is true.
- The script must work inside cached HTML: it carries the post ID and endpoint URL and needs no nonce.

### Endpoint

Two modes, selectable per site:

| Mode | URL | When |
|---|---|---|
| `rest` (default) | `POST /wp-json/<namespace>/v1/views/<id>` | REST API open to anonymous requests |
| `ajax` | `POST /wp-admin/admin-ajax.php?action=<name>&id=<id>` | Sites that block anonymous REST (for example with "Disable REST API" plugins) |

The endpoint must:

- validate that the ID is a published post of a counted type, and answer 404 otherwise;
- drop requests with an empty user agent or a known bot pattern (bot, crawl, spider, slurp, preview, headless, lighthouse, curl, wget, python, http libraries) and answer 204;
- answer 204 with no body on success;
- never set a cookie;
- do one buffer write per accepted view, and nothing else.

Known gap: anyone can POST to the endpoint and inflate counts. v1 accepts this for a display counter. Rate limiting is optional and must not add a database write per request.

## Buffering

Pluggable backends, chosen by configuration or detected:

| Backend | Write per view | Requirements |
|---|---|---|
| `redis` | `HINCRBY <prefix>:pending <post_id> 1` | phpredis; connection settings from `WP_REDIS_*` constants or plugin constants |
| `file` (v1.1) | append the post ID to a buffer file with `LOCK_EX` | writable directory outside the web root or protected from download |
| `direct` | `INSERT ... ON DUPLICATE KEY UPDATE views = views + 1` | none; the fallback |

Redis rules (each one fixed a real failure in the reference deployment):

- Use a Redis database separate from the object cache (default 15). Object-cache plugins run `FLUSHDB` on their own database on every cache flush; counts kept there are lost.
- Check the result of `SELECT`. If it fails, do not fall back to the object-cache database; use the `direct` backend for that request.
- Catch `RedisException` on connect and on every command; a Redis error must never turn a beacon into a 500.
- Many managed Redis hosts and Redis Cluster allow only database 0. There `SELECT` fails and every view falls back to `direct`; `wp lvc status` must report this.
- Document that `maxmemory-policy` must not be `allkeys-*`, or unflushed counts can be evicted. `noeviction` or `volatile-*` is safe because the keys have no TTL.

## Flushing

- Run from WP-cron every 5 minutes (interval configurable). Document that WP-cron runs only on traffic; sites with `DISABLE_WP_CRON` need a system cron, and a WP-CLI command must exist for it.
- Take a lock (`SET NX EX 300` for Redis, an equivalent for other backends) so two flushes never run at once.
- Move the pending set aside atomically (`RENAMENX pending flushing` for Redis, rename the file for the file backend).
- If a `flushing` set already exists, a previous run stopped early: process it first.
- Write in batches of up to 500 posts with one `INSERT ... VALUES (...),(...) ON DUPLICATE KEY UPDATE views = views + VALUES(views)`. Keep `VALUES()`: it runs on MySQL 5.7, MySQL 8 and MariaDB; MySQL 8.0.20+ only logs a deprecation warning, and one statement for every server is simpler than detecting the version.
- Remove each batch from the buffer only after its insert succeeds. On failure, stop and leave the rest for the next run.
- Known limit: a crash between a batch commit and its removal counts that batch twice. Acceptable for v1; document it.

## Reading

- `lvc_get_post_views( $post_id = 0 ): int` returns `total`.
- Prime counts for all posts of a query in one `SELECT ... WHERE post_id IN (...)`, via the `the_posts` filter, kept in a per-request static cache.
- Displayed counts come from MySQL only and may lag by up to one flush interval.

## Ordering

- `WP_Query` with `orderby=post_views` adds `LEFT JOIN {table} ON post_id = posts.ID` and orders by `COALESCE(total, 0) DESC`, then `post_date DESC`. Honour `order=ASC` for the view ordering only; ties stay newest first (`post_date DESC`).
- The index on `total` serves display lookups, not this query: ordering a joined listing by `COALESCE(total, 0)` sorts in memory. That is acceptable at the reference site's size (about 4,500 posts).
- Posts with no row must still appear.
- Never add `GROUP BY` or `DISTINCT`.
- WordPress 6.1+ caches `WP_Query` results in the persistent object cache, and only post or term changes invalidate them. Add a query var to view-ordered queries that changes every flush interval (`intdiv(time(), interval)`), so cached rankings expire with the flush.

## Install and upgrade

- Create the table and run any configured import on `plugins_loaded`, not `init`. Other plugins run `WP_Query` during `init`, and the read path would hit a missing table.
- Idempotent: `CREATE TABLE IF NOT EXISTS`, imports with `ON DUPLICATE KEY UPDATE`.
- Save the schema version only after every step succeeds; on failure, log and retry on the next request.
- Uninstall keeps data by default; a constant or setting allows dropping the table.

## Imports into `initial_value`

- Post Views Counter: copy lifetime totals (`{prefix}post_views`, `type = 4`, `period = 'total'`) for counted post types only. The query uses PVC's primary key and was measured at about 40 ms for 4,500 posts.
- CSV (v1.1): `post_id,value` or `path,value` (resolve paths with `url_to_postid`), for analytics exports such as GA4 "Pages and screens".
- Both run through WP-CLI and must be safe to run again (overwrite `initial_value` only).

## Integration points

The core plugin must not know any theme. It exposes:

- the function `lvc_get_post_views()`;
- `orderby=post_views` on `WP_Query`;
- filters: counted post types, bot pattern, flush interval (no display threshold: the theme prints counts and keeps its own rule, for example Overflow's `csco_minimum_views`);
- an action after each successful flush (for cache invalidation in adapters).

Adapters stay small and live in their own files. Two known cases:

- Theme templates that check `class_exists('Post_Views_Counter')` or call `pvc_get_post_views()`: change the checks to `function_exists('lvc_get_post_views')`. Do not define a fake `Post_Views_Counter` class: themes and plugins call its internals (`Post_Views_Counter()->query`) and other plugins switch features off when they see it.
- Popular-posts widgets that order by their own view table (for example Powerkit's `powerkit_widget_featured_posts_args` filter with `orderby=pk_post_views`): map the ordering to `post_views`, cache the top `N + 20` IDs in a transient for 15 minutes keyed on the widget args (with relative time frames kept as text), return `post__in` with `orderby=post__in`, apply exclusions in PHP, and fall back to the uncached query when exclusions use up the cached list. Relative time frames change meaning: PVC's "last month" counts views made in the last month, while this plugin has only lifetime totals, so it becomes "posts published in the last month, ranked by all-time views".

## WP-CLI

- `wp lvc status`: backend, pending size, next flush, table row count.
- `wp lvc flush`: run one flush now.
- `wp lvc import pvc`, and `wp lvc import csv <file>` in v1.1.

## Non-functional requirements

- PHP 8.1+ (no implicit nullable parameters; PHP 8.4 deprecates them). WordPress 6.4+.
- Per view, with a buffer backend: one PHP request and one buffer write; no MySQL write.
- Per listing: at most one extra `SELECT` to prime counts.
- No cookies, no IP addresses or user agents stored.
- Works behind full-page caches and CDNs; the beacon is the only thing that runs per view.
- Configuration by constants (`LVC_BACKEND`, `LVC_ENDPOINT`, `LVC_REDIS_DB`, `LVC_FLUSH_INTERVAL`, `LVC_POST_TYPES`), so it needs no settings page in v1.

## Link and download clicks (v1.2)

Added 2026-12-22. Editors want to know how often uploaded files (reports, forms) are downloaded and which links in an article readers follow.

What is counted:

- Files: links into the uploads folder with a download extension (PDF, ZIP, office documents, and so on; the list is a filter), clicked on any front-end page.
- Links: links to another site that are in a post's own content, clicked on that post. Links in menus, widgets or added by other plugins are not counted.

How:

- The browser reports the click, in the same way the view beacon reports a view: `sendBeacon`, no cookie, no nonce, so it works on pages served from a full-page cache. The click is never delayed.
- The server accepts a file only when it exists in the uploads folder, checked on disk with no database query. It accepts a link only when the source post contains it. Without these checks, anyone could send made-up URLs and fill Redis and the tables without limit. That is worse than inflated counts, which v1 already accepts.
- A click is one buffer write, like a view. Clicks share the Redis hash and the flush with views, and the flush writes both in one transaction.
- Clicks are stored per target URL, source post and day, with a monthly rollup, as view history is, so the same period queries serve both.

Rejected:

- Counting a download as a view of its attachment post. Links have no post, finding the attachment from a URL scans postmeta, and attachments would leak into post listings.
- Redirect URLs that count on the server and then send the file. They would also count direct hits, but they change every link, run PHP for every download, and stop the web server or CDN from serving the file directly.

Known limits: the plugin counts clicks, not finished downloads. It does not count someone who opens a file from a search engine, an email or a shared link. It does not count links in a password-protected post. A download is credited to a post only when that post's content links the file; other downloads count under no post.

## Acceptance tests

1. Fresh install with an existing PVC table: the table is created and seeded, the import skips non-counted types and missing posts, and a forced `CREATE` failure leaves the version unset.
2. A beacon for a published post answers 204 and increases the buffer by 1; a draft, page or missing ID answers 404; a bot user agent answers 204 and is not counted.
3. A flush moves buffered counts into `views`, removes them from the buffer, and leaves `initial_value` unchanged.
4. Counts in the Redis buffer survive `FLUSHDB` on the object-cache database.
5. With Redis unreachable or `SELECT` failing, the view is written with the `direct` backend and nothing is written to the object-cache database.
6. `orderby=post_views` returns posts by total, then by date, including posts without a row, and the SQL has no `GROUP BY` added by the plugin.
7. Two view-ordered queries in different flush intervals get different object-cache keys.
8. With `ajax` mode and anonymous REST blocked, counting still works.
9. On a page served from a full-page cache, the beacon still fires once per tab.
10. The plugin adds no postmeta or option writes per view (check with `SAVEQUERIES` or the slow log).

## Rollout lessons

- Pre-create and seed the table from the CLI before the code goes live, so the first live requests do not race to seed.
- Cached HTML has no beacon until the page cache and CDN are purged or expire. Purge the page cache first, then the CDN, or the CDN refills from stale page-cache files.
- Hook removal and similar changes must be verified with real page requests, not CLI checks (some plugins register hooks only on web requests).
- Separately from this plugin: a Redis object-cache drop-in that is not configured to fail gracefully takes the whole site down when Redis is down; check this before relying on Redis.
