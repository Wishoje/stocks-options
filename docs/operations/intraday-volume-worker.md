# Routing intraday option volumes to worker MySQL

Both releases normally use the web database. The optional `intraday_worker` connection owns only `intraday_option_volumes`. It serves contract ingestion, IV and volatility reads, the regression baseline, index inspection and management, temporary benchmark tables and the existing daily prune. Expirations, counters, totals, refresh states, queues, alerts and every other table keep their existing connections.

A row represents a contract at a UTC capture second. A retry or correction can change an existing `(contract_symbol, captured_at)` row without increasing its ID. Bulk chunks commit independently. If a chunk fails, the refresh job withholds that symbol's publication on web. A retry can update the committed chunks. There is no distributed transaction, dual write or fallback to web.

## Preflight

1. Record both current revisions, the previous configuration, the restore procedure and verified backup references. Coordinate an off-hours window outside the 03:00 ET prune and the 04:00 ET disk job. Confirm neither job nor a manual index operation is running. Keep the existing scheduler, file locks and shared storage links.
2. Have the database operator provision a distinct MySQL schema on worker using the current table definition. Compare the engine, UTC timestamp handling, column types, primary key, auto-increment position, `u_contract_at`, individual indexes including `intraday_option_volumes_symbol_index` and any deployed `idx_intraday_symbol_capture_strike`. Check available data and temp space on **both** database hosts for the retained rows, indexes, logs, staging and rollback. The web copy remains allocated during verification. This release runs no transfer and redirects no migrations. Never run the application's full migrations on worker.
3. Use private connectivity from both hosts to the same worker instance. Restrict access to the application hosts and a dedicated non-root account with `SELECT`, `INSERT`, `UPDATE` and `DELETE` on this table. Keep DDL and temporary-table privileges out of the runtime account. Use verified TLS across hosts or a protected private tunnel. Keep credentials in protected host configuration and protect the generated configuration cache. Do not print connection arrays or pass passwords on command lines.
4. Stage the same routing-capable release on web and worker with `INTRADAY_VOLUME_DB_CONNECTION=default` or unset. Rebuild both configuration caches. Update **both** private script copies (`disk_maintenance.py` and `disk-maintenance-db.php` under each site's `.disk-maintenance/bin`) from the release. These copies survive release switches. Keep database maintenance enabled only on web. See [daily maintenance](daily-disk-maintenance.md).

| Setting | Value when selecting worker |
| --- | --- |
| `INTRADAY_VOLUME_DB_CONNECTION` | Exactly `intraday_worker`. The only other accepted value is `default`. |
| `INTRADAY_VOLUME_DB_HOST` | Explicit RFC 1918 IPv4 or loopback address. Loopback must terminate at the intended worker instance or tunnel. |
| `INTRADAY_VOLUME_DB_PORT` | Explicit TCP port from 1 to 65535. |
| `INTRADAY_VOLUME_DB_DATABASE` | Dedicated schema distinct from the effective main database. Use letters, digits, hyphens or underscores. |
| `INTRADAY_VOLUME_DB_USERNAME` | Dedicated non-root login. |
| `INTRADAY_VOLUME_DB_PASSWORD` | Required private value. |
| `INTRADAY_VOLUME_DB_SSL_CA` | Readable local CA file for verified TLS. Omit when using a protected tunnel. |

Leave `DB_CONNECTION`, `DB_URL`, socket, main credentials, queue settings and ingestion flags unchanged. The dedicated connection is registered only on opt-in. An invalid selector or incomplete settings fail configuration loading. A successful configuration build alone cannot establish connectivity or table readiness.

## Coordinated activation

1. Drain the site's intraday writers, including interactive, bootstrap, scheduled and manual entry points. Hold new requests and queue consumption for the switch. Let active jobs finish. Preserve queued jobs and retries. Verify no old CLI writer, prune or DDL process remains. Do not disable or reschedule cleanup.
2. Have the migration owner finalize and verify the retained dataset while writes are stopped. Include Tuesday, December 22, 2026, and every other retained capture. Compare counts, UTC bounds, keys and values by time range, including corrected rows, against a consistent source snapshot. Record the reconciliation point. Stop if there is any gap. Keep the web copy intact.
3. Set the selector and worker settings on **both** hosts. Run `php8.3 artisan config:cache` in each current release. Check the active selector, default and selected connection names and table presence on each host without printing credentials.

   ```sh
   php8.3 artisan tinker --execute='dump(config("database.intraday_volume_connection"), \Illuminate\Support\Facades\DB::connection()->getName(), \App\Support\IntradayVolumeStore::connection()->getName(), \App\Support\IntradayVolumeStore::hasTable());'
   ```

   Expect `intraday_worker`, the original main connection name, `intraday_worker` and `true`. Privately verify server identity and schema against the migration record from both processes. Check the same known retained capture. Inspect `php8.3 artisan gex:indexes:intraday` without `--apply`. Any future index change requires backup and free-space evidence from the selected database host.
4. Reload the site's web PHP processes. Restart the site's long-lived queue consumers on every host through the existing process manager, including heavy, bootstrap, default and export lanes. Restart any persistent scheduler process. Verify new PIDs, release paths and effective configuration before resuming traffic and work. A queue restart signal alone does not prove old workers exited. Never run mixed old and new writers.

## Verification

- Observe an ordinary completed refresh. Verify new captures and corrections on worker only. Check that web contract rows remain at the recorded state and that web counters, totals and freshness continue to advance. Check delayed provider timestamps separately from capture and completion times. Investigate connection errors, `ingestError`, `intradayTableFull`, `publicationWithheld`, job retries or stagnant completion times immediately.
- Compare a known symbol and expiry in the volatility API and strikes view with the retained records. Allow the usual one-minute volatility settling delay. IV, volatility, composite, repriced and index caches have separate worker keys. A warm response alone cannot verify a write or the source schema.
- Preview the installed web disk job. Its plan must exclude `intraday_option_volumes`, even while the old copy exists. No disk job on web may rebuild worker storage. Keep the worker's database compaction option off.
- Inspect the next normal `intraday:prune-option-volumes --hours=24 --batch=10000 --sleep-ms=25` run at 03:00 America/New_York. Only rows strictly older than the startup cutoff on worker qualify. At 03:00 ET Wednesday, December 23 the cutoff is Tuesday, December 22 at 08:00 UTC. Tuesday's regular-session data and rows exactly at the cutoff remain. Later runs age them out normally. Verify the result and unchanged web copy without a second prune.

## Rollback

1. Stop new work and drain writers again. Confirm the last committed worker changes, including partial chunks from unsuccessful refreshes and any ordinary prune. Preserve both copies and record their state. Before any worker changes, an unchanged verified web copy can resume immediately after the coordinated configuration rollback.
2. **After any worker changes**, reconcile the authoritative retained worker state back to web under the migration owner's control before enabling web writes. Match by `(contract_symbol, captured_at)`, including updates to old IDs, new rows and deletions from completed prunes. Preserve timestamps and identity, check for conflicting web writes, and verify the next auto-increment value. Compare retained ranges, counts and contents again. If worker state is unavailable or parity cannot be demonstrated, keep writes held and recover it first.
3. Set `INTRADAY_VOLUME_DB_CONNECTION=default` on both releases, rebuild both caches and repeat the coordinated reload and process checks. Verify the selected connection now matches the main one. Invalidate only affected pre-switch response keys or allow them to refresh before evaluating parity. Verify the next ordinary write and prune on web. Keep worker data protected until reconciliation is signed off. An older code release can be restored only after all writers agree on web.
