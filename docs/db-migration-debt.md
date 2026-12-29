# Database migration debt — duty roster (phlix-hub)

> **What this file is.** The in-repo record of every deliberately-KEPT deprecated SQL
> construct in `migrations/`, with its re-verification duty and the sanctioned cure path.
> It is *not* a schema guide (that is `README.md` + the per-file migration headers) and it
> is *not* a TODO list — each row is a conscious KEEP with a written reason, re-checked on
> the stated date at the earliest.

## Stance: why a shipped migration keeps `VALUES()`

MySQL 8.0.20 deprecated the `VALUES()` column reference inside `ON DUPLICATE KEY UPDATE`
(engine Warning 1287); the modern replacement is the row-alias form (`INSERT … AS new_row
… ON DUPLICATE KEY UPDATE col = new_row.col`, MySQL 8.0.19+). MariaDB does **not** support
the row-alias form at all, so `VALUES()` remains the only upsert-update syntax that is
portable across both engines.

That portability is exactly the migration contract: `MigrationRunner` states that
migration files use plain MySQL 8 / MariaDB-portable DDL, so a shipped `.sql` that
uses `VALUES()` in an ODKU clause is **intentional**, not oversight. Runtime PHP code
takes the other side of the split: every live upsert that reads back an inserted column
value in its ODKU arms goes through the shared `UpsertSyntax::adapt()` kernel, which
engine-detects (HUB-S14 in `src/Common/Database/PhlixMySQLConnection.php`) and emits the
warning-clean row-alias arm on MySQL while keeping `VALUES()` only where the target
engine demands it. The one raw runtime ODKU outside that kernel — the login-rate-limit
counter upsert in `src/Common/RateLimit/DbRateLimiter.php` — is safe by construction,
not by routing: its ODKU arms are `IF()`/arithmetic expressions with no `VALUES()`
column reference, so it can never emit Warning 1287 on either engine. A future
re-verify pass auditing raw ODKU sites should confirm that construction holds.

## The immutability rule for applied migrations

`MigrationRunner` records a comment-normalised md5 `checksum` per applied file
(HB-4.11, migration `041_migrations_checksum`). Editing an already-applied file is a
"rewrite-class" change: on the next run the recorded checksum **diverges**, the runner
logs a WARNING and **re-applies the whole file**, then refreshes the checksum. For a
pure-DDL file whose statements are already `IF NOT EXISTS`-guarded, that re-apply is a
no-op. For a file that **moves data** it is not.

That is the case for the only row on this roster. The `043` backfill copies the
most-recent non-default throttle out of `relay_user_quotas` — but the file's own header
declares that column *no longer read for throttle after this migration*: from then on
`relay_user_settings` is the source of truth and the quotas column is frozen at its
last period-scoped value. Re-executing that `INSERT … SELECT … ON DUPLICATE KEY UPDATE`
on an existing database could therefore resurrect a stale quotas value over a newer
admin-set `relay_user_settings.throttle_bps` — a silent data regression manufactured
purely by touching a byte of the file. Keeping the file checksum-immutable guarantees
divergence never fires and the backfill never re-runs. Editing it to silence Warning
1287 would be the *less* safe change.

## Duty roster

| Site | Construct | Why it stays | RE-VERIFY-BY |
| --- | --- | --- | --- |
| `migrations/043_relay_user_settings.sql:47` | `ON DUPLICATE KEY UPDATE throttle_bps = VALUES(throttle_bps)` (engine Warning 1287 on MySQL 8.0.20+) | Cross-engine portability (MariaDB has no row-alias form) **and** checksum immutability: editing the applied file triggers the runner's warn + re-apply, and the re-run backfill reads a column that is no longer authoritative after `043`. **Hazard shape changed by `072` (hub-tunnel-049, 2026-12-28):** `072` drops `relay_user_quotas.throttle_bps` as the chain's end state, so a checksum-divergence re-apply of `043` now fails LOUD (1054 unknown column) and wedges the chain for operator repair instead of silently resurrecting a stale period-scoped throttle over the durable value — the safer failure. The file stays byte-frozen; `072` runs after `043` in filename order, so the historical apply and the fresh-chain replay are both unaffected. | 2027-06-04 |

No other `VALUES()` upsert site exists in this repository's migrations; the remaining
`VALUES()` text in `src/` is comment prose describing this very debt
(`src/Hub/HeartbeatHandler.php`, `src/Common/Database/PhlixMySQLConnection.php`).

## Cure path

**A shipped migration is never edited.** If a future MySQL release *removes* `VALUES()`
in ODKU clauses (which would turn the warning into an error on migrated databases), or
if behavior must change for any other reason, the cure is a **new forward migration**
(`0NN_….sql`) that performs the needed adjustment as its own applied-once step — the
estate VALUES()-retirement posture: forward migration only on behavior change, the
historical file kept byte-frozen as the record of what actually ran. On the re-verify
date above, re-check MySQL and MariaDB support windows for both upsert forms and
whether the MySQL removal timeline has firmed up; if `VALUES()` is removed, ship the
forward migration instead of the edit. Steady state expects no action.
