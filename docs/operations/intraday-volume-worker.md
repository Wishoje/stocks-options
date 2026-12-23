# Routing intraday option volumes to worker MySQL

The selector defaults to `default`. Both releases then use the web database. An explicit `intraday_worker` selection moves only `intraday_option_volumes` access. It covers contract ingestion, IV and volatility, the regression baseline, index management, temporary benchmark tables and the ordinary prune. Counters, totals, refresh states, expirations, queues and alerts keep their existing connections. This release runs no transfer, dual write, fallback or worker migration.

## Preconditions for activation

- Record both revisions, current settings and protected copies of both last-good environment files and config caches. Verify current backup and restore evidence for **both** databases. Plan a quiet window clear of the 03:00 ET prune, the 04:00 ET disk job and DDL. Preserve shared storage, scheduler locks and queued work.
- Measure peak market-hours memory on worker, including all queue processes, Redis, the scheduler, MySQL connections and temporary buffers, and the OS. Budget and cap `innodb_buffer_pool_size` with headroom for concurrent peaks. Check data, temp and log space on both servers for the full indexes, retained copies, staging, backups and rollback. Stop on insufficient margin, swap pressure or OOM events.
- Confirm clock synchronization on both application and database hosts. Compare `@@global.time_zone`, `@@system_time_zone`, `@@session.time_zone`, `NOW()` and `UTC_TIMESTAMP()` through both application connections and the transfer sessions. Web inherits its MySQL time zone and worker pins `+00:00`. Verify the same UTC instant for a known `captured_at` TIMESTAMP and the prune boundary. Resolve any shift before copying or switching.
- Have the migration owner compare the actual MySQL 8 table definitions, engine, columns, primary key, auto-increment position, `u_contract_at`, `intraday_option_volumes_symbol_index` and any deployed `idx_intraday_symbol_capture_strike`. Provision matching indexes before loading. See the [offline index procedure](gex-023-025-rollout.md#phase-1-additive-index) for an approved change. Never run the application's migrations or a benchmark on this target.
- Verify the existing scheduler and queue topology. All writes, including bootstrap, manual runs, retries and the scheduled prune, must execute under the worker login. Confirm the web host cannot win the prune's `onOneServer` election with a read-only login. If it can, stop activation and resolve ownership first. Do not add another scheduler, skip a run or change retention.
- Update both private scripts (`disk_maintenance.py` and `disk-maintenance-db.php` in each site's `.disk-maintenance/bin`). They survive release swaps. Keep [database maintenance](daily-disk-maintenance.md) enabled only on web.

## Connection settings and permissions

Leave `DB_CONNECTION`, `DB_URL`, sockets, main credentials, market timing and ingestion flags unchanged. Verify the existing authenticated tunnel from a loopback-only web listener to worker MySQL. Require a pinned host key, restricted forwarding credentials, supervision, `ExitOnForwardFailure=yes`, and bounded `ServerAliveInterval` and `ServerAliveCountMax`. A listening socket alone does not prove the far end can answer. Keep MySQL private. Worker connects locally over loopback.

Use separate MySQL usernames even if both appear to come from loopback. On each host check `CURRENT_USER()`, `DATABASE()`, server identity and `SHOW GRANTS` privately. Web needs **SELECT only** on this table. Worker needs **SELECT, INSERT, UPDATE and DELETE** on this table. Neither runtime account gets DDL or temporary-table privileges. Keep secrets in protected host configuration. Do not dump connection arrays or pass credentials on command lines.

| Setting | Value for the candidate release on each host |
| --- | --- |
| `INTRADAY_VOLUME_DB_CONNECTION` | Exactly `intraday_worker`. Leave unset or set to `default` for web routing. |
| `INTRADAY_VOLUME_DB_HOST` | Explicit loopback IPv4 for this setup. The parser also accepts RFC 1918 IPv4. |
| `INTRADAY_VOLUME_DB_PORT` | Explicit TCP port from 1 to 65535. Use the forwarded port on web and the local MySQL port on worker. |
| `INTRADAY_VOLUME_DB_READ_TIMEOUT` | Set `2` on web and `30` for local worker processes, including scheduled jobs. Accepts whole seconds from 1 to 30. Omission defaults to 2. An empty or invalid value makes the selected worker unavailable. |
| `INTRADAY_VOLUME_DB_DATABASE` | Same dedicated schema on both hosts, distinct from effective main. Use letters, digits, hyphens or underscores. |
| `INTRADAY_VOLUME_DB_USERNAME` | Host-specific non-root login with the grants above. |
| `INTRADAY_VOLUME_DB_PASSWORD` | Required private value for that login. |
| `INTRADAY_VOLUME_DB_SSL_CA` | Readable local CA file for verified MySQL TLS. Omit when using the authenticated tunnel and local loopback. |

## Validate outside the live paths

1. On each host stage a private, inactive copy of the reviewed release with its own candidate environment, dependencies and writable cache directory. Check resolved paths and inherited process overrides. No shared live `.env` symlink, live cache path or running service may point there. Use the same PHP build and permissions as the service. Require PDO MySQL with mysqlnd and a writable `mysqlnd.net_read_timeout` in CLI and PHP-FPM.
2. Set `APP_CONFIG_CACHE` in the staging shell to a fresh, absent file under the private release. Laravel clears the target before building it. Check both uncached and cached behavior in separate processes. For example, from that copy only, with a protected umask, run

   ```sh
   umask 077
   export APP_CONFIG_CACHE=bootstrap/cache/candidate-config.php
   test ! -e "$APP_CONFIG_CACHE" || exit 1
   check_volumes() {
     php8.3 artisan tinker --execute='dump(app()->configurationIsCached(), config("database.intraday_volume_connection"), DB::connection()->getName(), \App\Support\IntradayVolumeStore::connection()->getName(), \App\Support\IntradayVolumeStore::hasTable(), config("database.connections.intraday_worker.read_timeout"));'
   }
   check_volumes
   php8.3 artisan config:cache
   check_volumes
   php8.3 artisan gex:indexes:intraday
   ```

3. Require `false` then `true` for the cache flag. Both checks must report `intraday_worker`, the original main connection name, `intraday_worker`, `true` for table presence and the host's read timeout (web 2, worker 30). Check a known capture or a verified empty table through each account and confirm the same target and indexes. Validate a separate `default` rollback candidate too. Neither `/up` nor a successful cache build proves worker readiness. An invalid selector or setting leaves the worker unavailable while unrelated routes continue to boot. Abort on any discrepancy. Keep the last-good environment and cache pair intact.
4. Protect generated caches as credentials. Promote only the corresponding host's verified environment and matching cache into its intended inactive release path. Verify the effective paths under the service environment without relying on the staging shell. Never rebuild a live cache in place to try candidate settings.

## Coordinated activation

1. Hold new requests and dispatches that could write, drain active jobs and hold consumption without discarding retries. Include all scheduled, interactive, bootstrap and manual entry points. Verify no old writer, DDL, prune, transaction or in-flight commit remains. Keep the hold throughout reconciliation and the switch.
2. Take fresh consistent snapshots of both tables under the hold. Have the migration owner reconcile **every retained row**, including Tuesday captures still present. Compare counts, UTC bounds, IDs, keys and content by range, including corrections under existing IDs. Record the snapshot point, checksums, next auto-increment and any conflicts. A quiet weekend is an option only after observing the normal prune and verifying both tables are empty and writers remain stopped. Never clear rows to make the switch easier.
3. After parity, have the database operator **fence stale writers before resuming**. Reversibly rename the web table to a unique protected name such as `intraday_option_volumes_preworker_<change>`. Verify the original web name is absent, the preserved copy matches the snapshot and no old process can recreate it. Record the exact inverse operation. Keep both copies and backups. Stop on any unexplained write or mismatch.
4. Switch both releases together under the hold. Reload web PHP and restart every long-lived consumer through its process manager, including heavy, default, bootstrap and export lanes. Restart any persistent scheduler. Confirm every old PID exited, replacement PIDs use the intended release and cached settings, and pending CLI and cron invocations resolve the new paths. A restart signal alone is insufficient. Repeat the connection and grant checks from both runtime environments. Verify the web fence and scheduler owner again before resuming.

## Observe the switch

- Record the first ordinary successful scheduled refresh with a **new observed worker write**. Match the symbol, capture time, request and any correction to advancing main counters, totals and completion state. Check the frozen web copy is unchanged and the old name remains absent. A warm cache, empty weekend or successful process exit cannot establish a write. Keep verification open through the next active session if necessary.
- Compare a known symbol and expiry in strikes and volatility with stored captures after the usual one-minute settling interval. Preserve provider delay, one-minute checks and normal polling. Distinguish source, capture and completion clocks. Check fresh reads after the selected cache keys refresh. Inspect queue retries, `ingestError`, `intradayTableFull`, `publicationWithheld`, `intraday.volume_read_unavailable`, tunnel health, disk and memory.
- The dedicated connection uses a two-second TCP connect timeout on both hosts. The host-specific read limit applies to socket inactivity, including the MySQL greeting and time waiting for statement results. Laravel may retry a lost read once. A stalled query on web can take about four seconds. Check actual high-percentile and maximum durations for contract chunks, prune pages and heavy-symbol IV and volatility reads. A timed-out statement may still be running on MySQL. Investigate slow operations before increasing any limits.
- Healthy hits remain usable. Optional reads back off for five seconds on the affected host after connection or login failure. After a query failure only the affected read key backs off. Cold strikes and repriced GEX identify the existing 20% fallback with `iv_status=unavailable` and `no-store`. A separate five-second entry limits repeated builds. After a failed deferred refresh, the last good snapshot keeps its original age and the next build waits one fresh window (90 seconds during market hours). Publication clears both holds. Volatility returns HTTP 503 with `status=unavailable`, `no-store` and `Retry-After: 5`.
- Failed ingestion withholds that symbol's publication. Bulk chunks already committed can remain visible to raw readers. Replaying the same `(contract_symbol, captured_at)` can update those rows. A fresh fetch usually has a new capture time. Investigate ambiguous commits before retrying or reversing the switch.
- Observe the next ordinary `intraday:prune-option-volumes --hours=24 --batch=10000 --sleep-ms=25` on worker at 03:00 America/New_York. Match the scheduled exit and surviving captures to the worker log event `intraday.volume_prune.completed` with `target=intraday_worker`, `cutoff_utc` and `affected_rows` (including zero). Each worker DELETE runs in a single-attempt transaction. If the connection drops, check for an uncertain commit, previously committed pages and missing completion evidence. Do not rerun the prune to verify it.
- Only rows strictly older than 24 hours at startup qualify. Wednesday's run retains Tuesday's regular session and rows at the cutoff. Later runs age them out normally. Verify the 04:00 ET web disk plan excludes volumes and worker database compaction stays off.

## Rollback

1. Hold and drain all writers again. Verify old processes and transactions have exited. Take fresh protected snapshots of the worker and frozen web copy. Fence worker writes reversibly before resuming web, for example with a recorded operator rename of the worker table under the hold. Verify the worker name is unavailable to stale processes. Keep both originals and their backup references.
2. If fresh comparison proves no changes, the operator can reverse the original web rename. **After any change**, reconcile the authoritative worker state into a separate web restore table. Include post-switch inserts, updates to old IDs, partial commits and the effects of completed normal prunes. Compare the frozen web copy against its recorded baseline. Resolve any unexpected divergence explicitly. Verify UTC values, keys, IDs, contents, indexes and next auto-increment before the operator publishes the reconciled table under the original name. Record the inverse rename. Never merge by high-water ID alone. If worker state or parity cannot be established, keep the hold and recover evidence first.
3. Activate the staged `default` release and cache pair on both hosts. Repeat the coordinated reload, process, schema, grant and scheduler checks before releasing the hold. Confirm volumes now resolve to the original main connection. Expire only affected response keys or wait for fresh results. Observe the next actual web write, main publication and ordinary prune, with the worker copy unchanged. Keep rollback evidence and both copies protected until sign-off. A later switch requires fresh reconciliation. Restore older code only after every process agrees on web.
