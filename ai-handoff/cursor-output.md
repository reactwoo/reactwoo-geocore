# Cursor output

## Status
needs-review

RG-102 PR #146 rebased onto Geo Core 1.9.37 (`edf620fe`) and R3-1 through R3-4 closed. Not merged, tagged, or released.

## Files changed
- `includes/agent/class-rwgc-agent-write-guard.php` — executable comments refused; `--` comments only with whitespace; depth-0 SET/WHERE; unbounded/JOIN/subquery/derived-table posts updates refused; posts DELETE refused; live-post content/meta SQL refused; hook/shutdown isolation; hold until shutdown.
- `includes/agent/class-rwgc-agent-writes.php` — live snapshot around prepare/apply; hook drift is `prepare_wrote`; live-page saves throw instead of rewriting to draft; revisions (`inherit`) are not force-drafted; previously live posts restore to the snapshot.
- `includes/agent/class-rwgc-agent-draft-store.php` — live snapshot and restore on the post port.
- `includes/agent/class-rwgc-agent-writes-bootstrap.php` — shutdown release of the hold guard.
- `tests/Agent/RWGC_AgentWriteGuardTest.php`, `tests/Agent/RWGC_AgentWritesTest.php` — R3 regression cases.
- `docs/architecture/RG-102-AGENT-WRITE-FOUNDATION.md`, `CHANGELOG.md` — guard contract and unreleased security note.
- Rebase kept plugin header/readme at 1.9.37 from `main` (R2-7). No 1.10.0 bump.

## Not changed
- R3-5 outbound mail/HTTP, R3-6 audit `object_id` on `audit_incomplete`, R3-7 discovery pruning, R3-8 empty connection array.
- Version bump / release.

## Commands
- `git rebase origin/main` — CHANGELOG conflict resolved; branch is on `edf620fe`.
- `vendor/bin/phpunit` — 580 tests, 23575 assertions, 0 failures, 0 errors, 1 skipped.
- `composer test:all` — exit 0.

## Remaining errors
- Independent isolated-WordPress retest still required before merge.

