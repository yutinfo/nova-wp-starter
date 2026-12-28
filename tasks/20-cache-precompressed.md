# Task 20 — Page cache: store compressed, serve without recompressing (Codex)

Read `AGENTS.md` and the PageCache contract in `docs/DECISIONS.md` (D1, "Page cache eligibility") first.
Your files: `wp-content/plugins/nova-core/dropins/advanced-cache.php`, `wp-content/plugins/nova-core/src/PageCache.php`,
new `scripts/dev/test-page-cache.sh`. Touch nothing else; other people are editing `src/Admin/**`, `assets/**`,
`docker/**` and `scripts/setup.sh` right now.

## Why (measured by the lead, 16 concurrent clients, cache HIT on `/`, 181 KB of HTML)
| request | requests / second |
|---|---|
| no `Accept-Encoding` | 2017 |
| `Accept-Encoding: br` | 866 |
| `Accept-Encoding: gzip` | 865 |
Every hit is compressed again by Apache (mod_brotli quality 5 / mod_deflate). Real browsers always ask for it, so
the cache runs at 40 % of what it can do. Fix: compress once when the page is stored, serve those bytes as they are.

## What to build
1. **Entry format.** One Redis **hash** per page under the same key as today (`nova:pc:<gen>:<sha256>`), fields:
   - `meta` — JSON: `status` (200), `time` (int), `headers` (list, same rules as today), `etag` (16 hex chars from
     `hash('sha256', $body)`), `length` (int, bytes of the uncompressed body)
   - `gz` — `gzencode( $body, 6 )`
   - `br` — `brotli_compress( $body, <quality>, BROTLI_TEXT )`, only when `function_exists( 'brotli_compress' )`
     (the extension is being added to the image by the lead; the drop-in must work without it).
     Quality: constant `NOVA_PAGE_CACHE_BR_QUALITY` if defined (int 0–11), default 9.
   No uncompressed copy is stored. If `gzencode` fails, do not store.
   Do not cache a body larger than 2 MiB (`strlen( $body ) > 2 * 1024 * 1024` → skip).
2. **Store atomically.** Keep the existing guard (generation unchanged **and** lock token still ours) in the Lua
   script; inside it `DEL` the key, `HSET` the fields, `EXPIRE` with the TTL. An entry in the old format (a plain
   string under the same key) must simply be replaced.
3. **Lookup = one round trip for the entry.** Pick the encoding from the request first, then
   `HMGET key meta <br|gz>`. Keep the existing generation re-check. A reply that is not usable — missing field,
   bad JSON, `WRONGTYPE` from an old string entry — is a **miss** (render and store), never `BYPASS`.
   `wait_for_entry()` uses the same reader.
4. **Negotiation** (`Accept-Encoding`, case-insensitive, comma separated, optional `;q=`):
   - `br` if stored and acceptable (`q` > 0), else `gzip` / `x-gzip` if acceptable, else identity;
   - `*` counts for encodings not named; `q=0` means not acceptable; a malformed header means identity;
   - identity is served by `gzdecode( $gz, $meta['length'] )`; if that fails or the length differs → miss.
   The header only selects among stored variants. It must never become part of the cache key.
5. **Response headers on a HIT** (in addition to the stored ones, `X-Nova-Cache: HIT` and `Age`):
   - `Content-Encoding: br|gzip` (none for identity), `Content-Length: <bytes sent>`, `Vary: Accept-Encoding` (always)
   - `ETag: "<etag>-br"`, `"<etag>-gz"` or `"<etag>"`, and `Cache-Control: no-cache` (the browser may keep the
     page but must revalidate; nothing here is private — logged-in requests never reach this code)
   - `If-None-Match` that contains the current ETag for the chosen encoding (exact, or with a `W/` prefix, or in a
     comma list, or `*`) → `304` with `ETag`, `Vary`, `Cache-Control`, `X-Nova-Cache: HIT`, the stored
     `Content-Security-Policy*` headers, and no body. `HEAD` → headers, no body.
   - Apache must not compress again: when sending `br`/`gzip` call
     `apache_setenv( 'no-gzip', '1' )` and `apache_setenv( 'no-brotli', '1' )` if the function exists.
6. **Redis over a unix socket.** In `RedisStore::connect()`: when the constant `WP_REDIS_PATH` is defined and not
   empty, connect to that socket (`$redis->connect( WP_REDIS_PATH, 0, 0.2, null, 0, 0.5 )`); otherwise host/port as today.
7. **`PageCache::status()` / the settings screen / `wp nova cache status`** keep working with hash entries
   (counts must not break on the new type). Show whether brotli is available on the settings screen (one line).

## Keep exactly as it is
Eligibility rules, host validation, tracking-parameter handling, cookie bypass list, the lock (`NX PX`) and the
300 ms wait, the generation scheme and floor key, `quietly()`, which headers are stored, `DONOTCACHEPAGE` /
`nova_page_cache_bypass` / `nova_page_cache_enabled`, the checks in `store()` before caching, the TTL filter.
A Redis failure anywhere still falls through to a normal WordPress response.

## `scripts/dev/test-page-cache.sh` (the lead runs it; you cannot)
`bash scripts/dev/test-page-cache.sh [base-url]` (default `http://localhost:8080`), bash + curl + docker compose,
exit code = number of failures, same `ok`/`bad` style as `scripts/security-check.sh`. Purge first with
`MSYS_NO_PATHCONV=1 docker compose run --rm -T wpcli wp nova cache purge`. Check at least:
1. first GET `/` → `X-Nova-Cache: MISS`, second → `HIT`;
2. HIT with `Accept-Encoding: br`, `gzip`, none, `identity`, `br;q=0, gzip`, `gzip;q=0`, `*`, garbage `;;,q=x` →
   expected `Content-Encoding` each time, and the decoded body (`curl --compressed`) has the same sha256 in all cases;
3. exactly one `Content-Encoding` header and one `Vary` value containing `Accept-Encoding`; `Content-Length` equals bytes received;
4. `If-None-Match` with the returned ETag → 304 and empty body; with another value → 200; ETag differs per encoding;
5. `HEAD` → 200, no body;
6. a request with a `wordpress_logged_in_x=1` cookie → `BYPASS`; `/?utm_source=x` → `HIT`; `/?x=1` → `BYPASS`;
7. old-format entry: write a plain string to the current key with
   `docker compose exec -T redis redis-cli` (password from `$REDIS_PASSWORD` in the container, db 1), request → `MISS`,
   request again → `HIT` (skip with a `WARN` if the key cannot be computed);
8. purge → next request is `MISS`.

## Deliver
Files changed, why, what you could not verify. No PHP on this machine: re-read the PHP for syntax, `bash -n` the
script. Do not commit.
