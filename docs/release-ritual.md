# Release ritual (phlix-hub)

Prepared by S-hub-once-04 for finding `phlix-hub-once-002`: the hub shipped every
green master merge as "the current version" while no annotated release tag past the
pre-versioning-scheme `v1.0.0` (cut 2026-05-19 at `c3450faa`, when the tree's own
VERSION said `0.1.0`) had ever existed, releases `0.2.0`/`0.4.0`/`0.5.0` were never
tagged, the self-update command tracked trunk, and every image consumers could pin
was `:latest` — a pointer that moved on each merge.

This document is the ritual. **Cutting and pushing the tag is an OWNER action**
(estate law; `VersionLockstepGuardTest` records the same disposition); nothing here
happens automatically, and the workflow guards below exist to make a wrong tag LOUD,
not to cut one.

## 1. The lockstep trio (what a release is named by)

One value, three places, mechanically pinned:

| surface | path | pinned by |
| --- | --- | --- |
| version constant | `src/Version.php:28` | `tests/VersionTest.php`, `tests/Unit/VersionLockstepGuardTest.php` |
| update marker | `VERSION` (bare semver, one line) | `tests/Unit/VersionLockstepGuardTest.php` |
| newest released heading | `CHANGELOG.md` first `## [x.y.z]` heading (newest-first law) | `tests/Unit/VersionLockstepGuardTest.php`, `VersionTest::testVersionMatchesChangelogHeading` |

`master`'s `VERSION` file is therefore *metadata about the newest release* — that is
what lets `config/updates.php`'s `update_command` and the update-check path resolve
the release tag from a trunk read without ever installing trunk.

## 2. The ritual (owner, in order)

1. **Decide the version** — free choice (`0.5.1` patch-era fold, `0.6.0` feature
   fold, …); the series naming stays an owner call. Compute it against the trio
   above, not against the stale `v1.0.0`.
2. **The release commit** (one commit, prepared by the fold lane — `CHANGELOG.md`
   has a single writer per estate law):
   - `VERSION` and `src/Version.php` line 28 carry the new bare semver;
   - the CHANGELOG `[Unreleased]` content is FOLDED under a new
     `## [<version>] — YYYY-MM-DD` heading (em-dash form per the 2026-11-10
     declared convention; the date is RELEASE DAY — verbatim-history law forbids
     projected dates: entries never get rewritten, only the new heading is cut,
     and a fresh empty `[Unreleased]` stays on top);
   - CHANGELOG structure check: `grep '^## ' CHANGELOG.md` — the LIVE heads at
     the top of the file show one `[Unreleased]`-on-top with newest released
     heading first, and the grep yields exactly one `## [Unreleased]` in the
     whole file. The recorded mid-history duplicate (the 0.4.0-era one that sat
     between the `## [0.4.0]` and `## [0.2.0]` headings) was re-headed to
     `## [Pre-0.5.0 Snapshot — Phase 6 / Web UI]` on 2026-12-24 by plan step
     phlix-hub__once::S-once-027 (`9245b6f7`), as mandated by the cum-d23gn
     reopen whose Acceptance was exactly one `## [Unreleased]`. The re-heading
     is heading-only: the block content — including its own 2026-11-10
     Disambiguation blockquote, which stands verbatim as the record of the
     earlier state — was not rewritten, and the live `[Unreleased]` carries the
     entry naming the change. `tests/Unit/VersionLockstepGuardTest.php` is
     unaffected (its released-heading regex requires a digit after the bracket).
     The standing law is unchanged for everything else: a release commit
     deletes and re-heads nothing in recorded history — the CHANGELOG's header
     keeps deviations already in the history "recorded, not rewritten."
3. **Gate the commit**: full CI at the exact release-commit SHA — all thirteen
   `ci.yml` jobs AND the `docker.yml` chain (`docker-boot-gate` boots the image,
   `docker-build` publishes the per-sha tag). A release is a commit that BOOTED.
4. **Cut the annotated tag from that exact commit**:
   `git tag -a v<version> <sha> -m "phlix-hub v<version>"` then
   `git push origin v<version>`. The tag name must equal `v` + the commit's own
   `VERSION` — step 5 enforces it. Never move a pushed tag (immutable-tag law);
   wrong tag → cut the next number.
5. **Images follow the tag**: the `docker.yml` Compute-tags leg publishes
   `:<version>` and moves `:latest` ONLY on a tag push whose ref is `v<semver>`
   AND matches the tree's `VERSION` file; anything else fails the job loudly.
   Verify the publish: `docker pull ghcr.io/detain/phlix-hub:<version>`.
6. **Announce** (GitHub release notes are generated from the tag; the CHANGELOG
   heading is already the text of record).

## 3. What `:latest` means now (stop-`:latest`-as-stable)

Before this ritual: every merge to `master` moved `:latest` — any consumer pinning
`:latest` was deploying unbooted trunk. Now:

- `:latest` moves **only** when a step-4/5 release tag publishes — it is the stable
  pointer, and it is always an image that passed `docker-boot-gate` at that tree;
- a `master` push publishes ONLY its immutable per-sha tag
  (`ghcr.io/detain/phlix-hub:<sha12>`) — the channel for operators who deliberately
  want trunk-by-commit;
- a hub that wants trunk continuously installs with `install.sh --branch master`
  (an explicit, documented choice — README *Updating an existing install*).

## 4. Rotation surfaces (what a release commit moves)

| surface | how it rotates |
| --- | --- |
| `VERSION`, `src/Version.php:28`, CHANGELOG heading | step 2 above (guard-pinned trio) |
| `config/updates.php` → `update_command` | **self-maintaining** — resolves `v$(master/VERSION)`; must NOT grow a hard-coded version literal |
| `openapi.yaml` `info.version` | rotates to the new bare semver (owned by S-hub-once-05's spec step; acceptance: equals `VERSION`) |
| `src/Common/Container/Providers/HubServicesProvider.php` fallback defaults (`marker_url`/`update_command` literals, ~:1276-1284) | still carry the master-form bootstraps — the config file is canonical and ships in every install (the provider arms fire only on a broken config-less boot); rotate them if their shape ever changes |
| README *One-line install* / *Updating* commands | deliberately trunk-tracking bootstrap lines — see §5 |

## 5. Known companion gap (named, not silently half-fixed)

`scripts/install.sh --update` fetches `origin/<branch>` and resets to
`origin/<branch>` — a ref form that **cannot resolve a tag** (`origin/v0.5.0` does
not exist; `git checkout <tag>` fails before the reset). Consequences:

- `update_command` (§4) already passes `--branch "v${V}"`, which is the correct
  end-state posture: fresh installs and existing installs whose installer gains tag
  resolution update by release tag;
- on today's installer, an existing install running that command dies LOUDLY at the
  checkout/reset — it can never silently install trunk; until the installer leg
  lands, operators following README's trunk one-liner keep the (working,
  documented) master behavior;
- the installer fix belongs to a `scripts/install.sh` step (fetch the named ref as
  `refs/tags/…:refs/tags/…`-aware, or resolve via `git ls-remote` + reset to
  `FETCH_HEAD`) — recorded here so the closeout collector carries it.

## 6. History disposition

`v1.0.0` stays exactly where it is — a pre-versioning-scheme artifact; deleting or
reusing it is an owner call and Compute-tags refuses it (ref ≠ tree VERSION). The
untagged `0.2.0`/`0.4.0`/`0.5.0` eras are not retro-tagged; the first cut of this
ritual starts the series forward from the release commit's own trio.

The stray mid-history `## [Unreleased]` heading (the 0.4.0-era one between
`## [0.4.0]` and `## [0.2.0]`) was re-headed to `## [Pre-0.5.0 Snapshot —
Phase 6 / Web UI]` on 2026-12-24 by phlix-hub__once::S-once-027 (`9245b6f7`).
This paragraph previously declared that duplicate recorded-and-protected and
off-limits to re-heading; the plan step and the cum-d23gn reopen superseded
that instruction, and this is the reconciliation. The heading is gone from the
grep; the block beneath it — including its 2026-11-10 Disambiguation
blockquote, which still reads as written then and is now superseded by the
2026-12-24 entry under the live `[Unreleased]` — stands verbatim, and the trio
guard is untouched. Step 2's structure check in §2 now yields exactly one
`## [Unreleased]`; a release commit still neither deletes nor re-headers
recorded history.
