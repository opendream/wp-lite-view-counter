# SPEC — wp-lite-view-counter

Source: `REQUIREMENTS.md` (2026-12-16). That file keeps the reasons; this file is what `build` implements. Scope v1 only.

## §G

WordPress plugin. Counts views of single posts and ranks posts by them, safe on busy cached sites: no cookie, no MySQL write per view when Redis is there, no postmeta writes, no `GROUP BY` on ordered queries. Works on any single-site install, with or without Redis, REST open or blocked.

## §C

- C1: PHP 8.1+, WordPress 6.4+. No implicit nullable parameters.
- C2: single site only. Multisite network activation out of scope.
- C3: lifetime totals only. No per-day/week/month history, no charts, no unique-visitor de-duplication, no rate limiting. wp-admin gets one read-only list (I.admin, 2026-12-21). Per-day history (period filter on I.admin) = v1.1 design item.
- C4: v1 buffer backends: `redis` and `direct`. `apcu` dropped; `file` and CSV import in v1.1 (REQUIREMENTS.md "Out of scope").
- C5: config by constants only, no settings page: `LVC_BACKEND` (`redis`|`direct`), `LVC_ENDPOINT` (`rest`|`ajax`, default `rest`), `LVC_REDIS_DB` (default 15), `LVC_FLUSH_INTERVAL` (seconds, default 300), `LVC_POST_TYPES` (comma list, default `post`). Unset `LVC_BACKEND` → `redis` when the `Redis` class exists and a host is configured, else `direct`.
- C6: Redis connection from `LVC_REDIS_HOST`, `LVC_REDIS_PORT`, `LVC_REDIS_PASSWORD`, falling back to `WP_REDIS_HOST`, `WP_REDIS_PORT`, `WP_REDIS_PASSWORD`. phpredis only. Object-cache db = `WP_REDIS_DATABASE` (default 0), read only for the V21 check.
- C7: table `{prefix}lite_view_counts`, name overridable by `LVC_TABLE`. Columns `post_id` bigint unsigned PK, `initial_value` bigint unsigned default 0, `views` bigint unsigned default 0, `total` = `initial_value + views` stored generated + indexed (MySQL 5.7+ / MariaDB 10.2+). Older server → `total` plain indexed column kept by every write (V5).
- C8: batch insert uses `ON DUPLICATE KEY UPDATE views = views + VALUES(views)`. One statement for all servers; MySQL 8.0.20+ deprecation warning accepted.
- C9: known gap: anyone can POST to the endpoint and inflate counts. Accepted for a display counter.
- C10: known limit: crash between a batch commit and its removal from Redis counts that batch twice. Accepted, documented.
- C11: displayed counts come from MySQL only; lag ≤ one flush interval.
- C12: WP-cron runs only on traffic. Sites with `DISABLE_WP_CRON` run `wp lvc flush` from system cron. Documented.
- C13: Redis `maxmemory-policy` must not be `allkeys-*` (unflushed keys have no TTL). Many managed hosts and Redis Cluster allow only db 0 → `SELECT` fails → every view goes `direct`. Both documented.
- C14: index on `total` serves display lookups. Ordering a joined listing by `COALESCE(total, 0)` sorts in memory; fine at ~4,500 posts.
- C15: popular-posts relative time frames mean "published in that window, ranked by lifetime views", not "views in that window". Documented.
- C16: theme compat = docs only: themes switch `class_exists('Post_Views_Counter')` / `pvc_get_post_views()` to `function_exists('lvc_get_post_views')`. Never define a fake `Post_Views_Counter` class. Themes keep their own display rules (e.g. Overflow's `csco_minimum_views` hides counts below N); core has no display threshold.
- C17: test harness: Docker Compose with PHP 8.1 + phpredis, MySQL 8.0, Redis 7; PHPUnit via `wp-phpunit/wp-phpunit`. Verification command `composer test`. Browser checks (T8, T11) via Playwright against a WordPress container with a page-cache plugin.
- C18: adapters live in their own files under `adapters/`; core never names a theme or widget plugin.
- C19: known limit: `orderby=post_views` works through `posts_clauses`, which WordPress skips when `suppress_filters` is true (`get_posts()` default) → those queries sort by date. Callers use `WP_Query`, or `get_posts()` with `'suppress_filters' => false`. Documented. Reference site unaffected: every view-ordered query there is `WP_Query`.
- C20: known limit: Redis unreachable by dropped packets (not refused) → each view waits up to connect timeout (`RedisBuffer::TIMEOUT`, 1 s), then goes `direct` (V9), one `error_log` line per view. Failure remembered per request only: no cross-request memory, since V2 forbids option writes per view. Accepted v1, documented. Cross-request circuit breaker = v1.1 design item (pre-release review 2026-12-16).

## §I

- I.beacon: inline script printed in `wp_footer` on singular views of counted types; not for logged-in users or previews. Carries post id and endpoint URL; no nonce. Skips when `navigator.webdriver` or `sessionStorage` holds `lvc:<id>`; else sets it and sends one POST with `navigator.sendBeacon`, fallback `fetch(url, {method:'POST', keepalive:true, credentials:'omit'})`.
- I.rest: `POST /wp-json/lvc/v1/views/<id>` → 204 empty body (counted or bot), 404 (not a published post of a counted type). Public, no auth.
- I.ajax: `POST /wp-admin/admin-ajax.php?action=lvc_view&id=<id>`, registered for `nopriv` and logged-in. Same answers as I.rest.
- I.read: `lvc_get_post_views( int $post_id = 0 ): int` → `total`, 0 when no row. `$post_id = 0` → current post.
- I.query: `WP_Query` arg `orderby=post_views`, `order=DESC|ASC`. Plugin adds query var `lvc_bucket` = `intdiv(time(), interval)`.
- I.filters: `lvc_post_types` (string[]), `lvc_bot_pattern` (regex string), `lvc_flush_interval` (int seconds).
- I.action: `do_action('lvc_flushed', array $counts)` after each flush that wrote rows; `$counts` = post_id → views added.
- I.redis: db `LVC_REDIS_DB`. Keys `lvc:pending` (hash post_id → count), `lvc:flushing` (hash), `lvc:flush_lock` (string, `SET NX EX 300`).
- I.cron: event `lvc_flush` on custom schedule `lvc_interval` (= flush interval).
- I.cli: `wp lvc status` (backend, why `direct` if Redis fell back, pending size, next flush time, table row count), `wp lvc flush`, `wp lvc import pvc`, `wp lvc import table <table> --id-column=<col> --value-column=<col>` (migrate from another counter's table: post id column → value column into `initial_value`).
- I.schema: option `lvc_schema_version` (install marker, not view data).
- I.uninstall: `uninstall.php` drops the table only when `LVC_DROP_TABLE_ON_UNINSTALL` is true.
- I.pvc: source `{prefix}post_views` rows with `type = 4` and `period = 'total'`.
- I.admin: wp-admin page Dashboard › View counts (`add_dashboard_page`, slug `lvc-views`), capability `edit_others_posts`. Lists published posts of counted types, 20 per page: title (Edit, View links), type, published date, `initial_value` (Imported), `views` (Counted), `total`. Sort: `orderby` ∈ `total` (default) | `title` | `date`, `order` ∈ `asc` | `desc` (default `desc` for `total` and `date`, `asc` for `title`); `title` and `date` end with an `ID` tie-break (`total`: V13). Filters: `lvc_has` ∈ `all` (default) | `with` (`total` > 0) | `none` (no row or `total` = 0) as view links with counts; `lvc_type` (a counted type; dropdown only when > 1 counted; not `post_type`, which `wp-admin/admin.php` reads into `$typenow`); `m` (publish month `YYYYMM`, month 01–12); `cat` (term id, digits only, child categories included; dropdown only when `post` counted); `s` (title search). Search or filter submit → page 1. Status line: backend, with `direct_reason` when `direct`; when `redis` also flush interval, pending posts and views, next flush; same report as `wp lvc status`. No counted types → notice, no list query.
- I.powerkit: adapter on `powerkit_widget_featured_posts_args` mapping `orderby=pk_post_views` → cached `post__in`.

## §V

- V1: no plugin response sets a cookie. Beacon never reads or writes cookies. Fetch fallback sends no credentials (`credentials:'omit'`). `sendBeacon` carries same-origin cookies by browser design; endpoint ignores them (no auth, no nonce).
- V2: no view data in postmeta or options. A counted view causes zero postmeta or option writes (checked with `SAVEQUERIES`).
- V3: missing row = 0 views everywhere (read, ordering).
- V4: writing `initial_value` never changes `views`.
- V5: `total = initial_value + views` for every row after every statement, generated column or not.
- V6: endpoint id not a published post of a counted type → 404, no buffer write.
- V7: empty user agent or user agent matching the bot pattern (bot, crawl, spider, slurp, preview, headless, lighthouse, curl, wget, python, http libraries) → 204, no buffer write.
- V8: accepted view → exactly one buffer write and nothing else; 204, empty body. With `redis` backend, zero MySQL writes.
- V9: Redis counts never live in the object-cache db. Connect failure, `SELECT` failure, or any `RedisException` → that view goes `direct`; never a 500.
- V10: at most one flush runs at a time.
- V11: flush moves `lvc:pending` aside with `RENAMENX` to `lvc:flushing`; an existing `lvc:flushing` is processed first.
- V12: flush writes batches of ≤ 500 posts, one statement each. A batch leaves Redis (`HDEL`) only after its insert succeeds. Insert failure → stop; the rest stays for the next run.
- V13: `orderby=post_views` → `LEFT JOIN` on the table, order `COALESCE(total, 0)` in the requested direction, then `post_date DESC`, then `ID DESC` (unique tie-break: pages never repeat or skip a post). Posts without a row appear. Plugin adds no `GROUP BY` or `DISTINCT`.
- V14: two view-ordered queries in different flush intervals get different object-cache keys.
- V15: install runs on `plugins_loaded`, is idempotent (`CREATE TABLE IF NOT EXISTS`), and saves `lvc_schema_version` only after every step (create table, PVC seed per V22) succeeds. Failure → logged, retried on next request.
- V16: imports touch only `initial_value`, via `ON DUPLICATE KEY UPDATE`; running twice gives the same table. PVC and table imports skip non-counted types and missing posts.
- V17: no IP address or user agent stored anywhere.
- V18: beacon fires at most once per post per tab; never for logged-in users, previews, or `navigator.webdriver`; still fires on a page served from a full-page cache.
- V19: counts for all posts of a query load in ≤ 1 `SELECT ... WHERE post_id IN (...)` (`the_posts` filter, per-request static cache).
- V20: uninstall keeps the table unless `LVC_DROP_TABLE_ON_UNINSTALL` is true.
- V21: `WP_REDIS_HOST` set, resolved LVC host + port equal to `WP_REDIS_HOST` + `WP_REDIS_PORT` (default 6379), and `LVC_REDIS_DB` equal to the object-cache db (C6) → backend `direct`, `direct_reason` names the clash. No Redis connection made.
- V22: install with `lvc_schema_version` unset and `{prefix}post_views` present seeds `initial_value` from PVC (V16 rules) as an install step. PVC table missing → seed skipped, step succeeds. Marker saved → seed never runs again from install.
- V23: table import: `<table>`, `--id-column`, `--value-column` each match `^[A-Za-z0-9_]{1,64}$`, else error before any query. Missing table or column → error, no write. Source rows with value NULL or < 0 skipped. Never runs from install (only PVC seeds, V22).
- V24: I.admin page load writes nothing (no INSERT/UPDATE/DELETE, no option, meta or transient write; checked with `SAVEQUERIES`). User without `edit_others_posts` → no page, no query. Request param outside its I.admin allowlist → that param's default; raw values never reach SQL. Missing row shows 0 and sorts as 0 (V3).

## §T

| id | status | task | cites |
|---|---|---|---|
| T1 | x | scaffold: plugin main file, `composer.json`, Docker Compose test env (C17), PHPUnit bootstrap, one smoke test; `composer test` green | C1,C17 |
| T2 | x | config: read constants + filters, backend detection | C5,C6,I.filters |
| T3 | x | schema install on `plugins_loaded`, generated column or fallback; test: create, rerun, forced `CREATE` failure leaves version unset (acceptance 1, part) | V5,V15,C7,I.schema |
| T4 | x | `direct` backend: `INSERT ... ON DUPLICATE KEY UPDATE views = views + 1` | V5,V8 |
| T5 | x | read: `lvc_get_post_views()` + `the_posts` priming | V3,V19,I.read |
| T6 | x | ordering: `orderby=post_views` + `lvc_bucket` query var (acceptance 6, 7) | V3,V13,V14,I.query |
| T7 | x | REST endpoint: validation, bot filter, 204/404, one buffer write (acceptance 2, 10) | V1,V2,V6,V7,V8,V17,I.rest |
| T8 | x | beacon script; browser test behind page cache (acceptance 9) | V1,V18,I.beacon |
| T9 | x | `redis` backend: own db, checked `SELECT`, exceptions → `direct` (acceptance 4, 5) | V8,V9,C6,C13,I.redis |
| T10 | x | flush: cron schedule, lock, `RENAMENX`, leftover first, batches of 500, `HDEL` after insert, `lvc_flushed` action (acceptance 3) | V4,V10,V11,V12,I.cron,I.action |
| T11 | x | `ajax` endpoint mode; browser test with anonymous REST blocked (acceptance 8) | V6,V7,V8,I.ajax |
| T12 | x | PVC import into `initial_value`; fresh install seeds from PVC when its table exists (acceptance 1, rest) | V4,V5,V15,V16,V22,I.pvc |
| T13 | x | WP-CLI: `status`, `flush`, `import pvc` | I.cli,C13 |
| T14 | x | uninstall | V20,I.uninstall |
| T15 | x | Powerkit adapter: top `N + 20` ids in a 15-min transient keyed on widget args (relative time frames as text), `post__in` + `orderby=post__in`, exclusions in PHP, uncached fallback when exclusions use up the list | C15,C18,I.powerkit |
| T16 | x | README: config constants, system cron, Redis policy and db 0 hosts, double-count limit, theme migration, widget time frames, `get_posts()` ordering limit, rollout lessons | C10,C12,C13,C15,C16,C19 |
| T17 | x | object-cache db guard: `LVC_REDIS_DB` clash with the object-cache db on the same server → `direct` with reason; test clash, other db, other host | V9,V21,C6 |
| T18 | x | generic table import: `wp lvc import table <table> --id-column --value-column` into `initial_value`; identifier check, skip rules, idempotent; README "migrating from another counter" | V4,V5,V16,V23,I.cli |
| T19 | x | admin stats page: Dashboard › View counts list (filters, sort, status line); tests: capability, allowlist fallback, each sort, each filter, zero writes; browser screenshot vs design; README line on the page | V3,V13,V24,I.admin,C3 |

## §B

| id | date | cause | fix |
|---|---|---|---|
| B1 | 2026-12-16 | V1 said beacon request sends no credentials; `sendBeacon` always sends same-origin cookies (credentials mode `include`). T8 Playwright: cookie on sendBeacon path, none on fetch path | V1 reworded: no-credentials applies to fetch fallback only; T8 browser test asserts both paths |
