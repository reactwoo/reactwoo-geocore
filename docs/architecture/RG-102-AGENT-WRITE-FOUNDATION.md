# RG-102: agent write foundation (Geo Core)

Status: **implemented on branch `feat/rg-102-agent-write-foundation`, not released.**

- Implements decisions D1–D7 from `RG-102-MCP-WRITE-DEPENDENCIES.md` (approved by Paul, 24 Dec 2026) and the 15 approved requirements.
- Dormant by default. The kill switches are off, the dedicated capabilities are granted to no role, and Core registers no write capability of its own.
- RG-99 (Pro) and RG-100 (Commerce) stay held until independent security QA.

## What is in Core

| Piece | File | Does |
|---|---|---|
| Write registry | `includes/agent/class-rwgc-agent-write-registry.php` | Satellites register write **capabilities**, never abilities, through the `reactwoo_register_agent_writes` action. Each capability needs an `authorize_object` callable (object-level authorisation), a `current_revision` callable (optimistic concurrency) and an `execute` callable that returns a draft. A capability that `touches` prices, coupons, checkout, payments, shipping, tax, orders or inventory is refused (commerce v1 scope). Another provider can't take an existing id. |
| Policy | `includes/agent/class-rwgc-agent-write-policy.php` | One pure `decide(facts)` for every satellite, with checks in a fixed order and one reason code per refusal. `facts()` reads WordPress. Missing or odd facts fail closed. |
| Freshness | `includes/agent/class-rwgc-agent-entitlement-snapshot.php` | Age of the grant behind the write. A Cloud grant is aged from the authenticated sync that stored it. A standalone grant is aged from `rwgc_standalone_entitlements_confirmed_at`, which Pro supplies. Unknown or future times count as stale. |
| Audit | `includes/agent/class-rwgc-agent-audit.php` | Table `{prefix}rwgc_agent_audit`, not autoloaded. Rows hold a digest of the input with secret-looking keys removed, never raw input. Retention is 12 months (daily purge). It is also the source for rate limits. |
| Runner | `includes/agent/class-rwgc-agent-writes.php` | Lock, then facts, then decide. A refusal is audited and returned. Otherwise a pending row is written (the write is refused if this fails), the executor runs, the result is verified as a draft, and the row is closed. |
| Abilities bridge | `includes/platform/class-rwgc-wp-abilities-adapter.php` | Write abilities are listed only when their group is switched on and the site is managed locally. They carry `readonly: false` and the `destructive` flag, plus the common `object_id`, `expected_revision`, `status` (`draft` only) and `confirm` (destructive only) inputs. |
| Entitlement keys | `includes/entitlements/class-rwgc-standalone-license-provider.php` | Standalone mapping: `mcp.write.targeting` and `mcp.write.page_versions` come from Pro; `mcp.write.experiments` from an Optimise licence; `mcp.write.commerce` from a Commerce licence. The Cloud mapping comes from the Cloud snapshot. |

## Policy checks, in order

| # | Reason | Rule |
|---|---|---|
| 1 | `writes_disabled` | Global switch `reactwoo_agent_writes_enabled` is on (default off). |
| 2 | `group_disabled` | `reactwoo_agent_write_groups[group]` is on (default off). |
| 3 | `unknown_capability` | The capability is registered. |
| 4 | `agent_unauthenticated` | Called with an **application password**: `user:<id>:app:<uuid>`. A browser session is not an agent. |
| 5 | `capability_missing` | The user has `reactwoo_agent_write_<group>` **and** the group's base capability: `manage_options` for targeting and experiments, `edit_pages` for page versions, `manage_woocommerce` for commerce. A role downgrade therefore removes access even when the dedicated capability was granted to the user directly (RG102-9). No role has the dedicated capability by default. |
| 6 | `cloud_managed` | `management_mode` is `local`. Anything unreadable counts as Cloud. |
| 7 | `not_entitled` | `RWGC_Entitlements::allows('mcp.write.<group>')`, the same answer for a standalone licence or a Cloud plan. |
| 8 | `entitlement_stale` | The grant was confirmed no more than 15 minutes ago. |
| 9 | `draft_only` | The requested status is `draft`. Publishing is a human action. |
| 10 | `confirmation_required` | A destructive capability needs `confirm: true`. Unknown destructiveness counts as destructive. |
| 11 | `object_forbidden` | The capability's `authorize_object` allows this user and object. |
| 11a | `object_not_draft` | An existing object can be changed only while its **stored** status is draft. Agents never edit a live object; they create a new draft. |
| 12 | `revision_required` / `revision_conflict` | Changing an existing object needs an `expected_revision` that matches the current one (constant-time compare). |
| 13 | `rate_limited_site` | Fewer than 10 writes in the last minute for the site. |
| 14 | `rate_limited_agent` | Fewer than 100 writes today (UTC) for this agent on this site. |
| 15 | `audit_unavailable` | The audit store can be written. If the pending row still fails, the write is refused. |

**Human publication is enforced by Core (RG102-1), not trusted to the executor.** Capabilities must also provide `object_status` (the stored status, where `draft` means not live) and `force_draft`:

1. **While the executor runs,** `wp_insert_post_data` turns any `publish`, `future` or `private` save into `draft`.
2. **Afterwards,** Core reads the stored status of the object the executor names and of the object the call targeted, whatever the executor returned and even if it threw an exception. An unreadable status counts as live.
3. **If anything is live,** Core calls `force_draft` and checks again. It records `publish_reverted` or `publish_revert_failed`, returns `publish_blocked`, switches the capability's group off and fires `reactwoo_agent_write_contract_breach`.

**Audit close-out (RG102-3):** if the closing update fails twice, the call returns `audit_incomplete` (503) rather than success. The pending row stays as evidence. The daily job marks rows still pending after 15 minutes as `unconfirmed` and fires `reactwoo_agent_audit_unconfirmed`. These rows still count against rate limits.

**Other robustness fixes from Grok's QA:**

- **Scope names (RG102-4):** compared after normalising case, spacing and plurals. Synonyms are covered too: pricing, sale, gateway, stock.
- **Cloud setting:** a corrupt `rwgc_cloud_connection` option counts as Cloud-managed (RG102-7).
- **Locking:** where `GET_LOCK` is unsupported (the SQLite drop-in), an atomic option row with a 30-second expiry is used instead (RG102-8).
- **Listing:** a known user without the capability doesn't see write abilities. An application-password user who isn't resolved yet still sees the definitions, and every call is refused (RG102-5).

**Decision recorded (RG102-6):** the daily limit is per agent credential (application password), as specified ("100 writes/day/agent/site"). Each password is created and revoked by an administrator. A per-user cap across passwords can be added if Paul wants it.

Other runner outcomes are `busy` (another agent write holds the lock), `invalid_result` (the executor broke the draft contract: recorded as failed and reported) and `execution_failed`.

**Commercial defaults:** no per-write billing in v1. Denied calls are audited as `denied` but never count towards limits. Only `pending` and `applied` rows do.

## Migration notes

- **Install.** The table is created on `admin_init` by `dbDelta` (`rwgc_agent_audit_db` = 1). Nothing else changes until an administrator turns on a switch **and** grants a capability.
- **Local to Cloud management.**
  - As soon as `management_mode` becomes `cloud`, write abilities are no longer listed and direct calls return `cloud_managed`. Read abilities stay.
  - Drafts already created by agents stay local drafts, and audit rows identify them (`object_type`, `object_id`, `agent_id`).
  - How Cloud imports or discards those drafts is an open question for ChatGPT (below).
- **Cloud to local.** Writes become possible again only if the switches are still on. The switches aren't changed by mode changes.
- **RG-99 rebase (Pro 0.1.64):**
  - Pro's five abilities become `reactwoo_register_agent_writes` registrations.
  - Pro's own gate, audit option and per-call licence login are removed.
  - Pro supplies `rwgc_standalone_entitlements_confirmed_at` from its last successful licence check.

## Rollback

- **Immediate:** set `reactwoo_agent_writes_enabled` off. All abilities disappear on the next request, and calls are refused.
- **Contract breach:** the group is switched off automatically. An administrator turns it back on after fixing or removing the offending capability.
- **Code:** reverting the release leaves the audit table in place, which is harmless and keeps the evidence. Drop `{prefix}rwgc_agent_audit` and the `rwgc_agent_audit_db` option only if Paul approves deleting the audit evidence.
- No existing table, option or behaviour is changed.

## Not in this branch (needs the Decision Cloud contract first)

- **Cloud audit forwarding.** Rows carry `cloud_sync = pending` and the runner fires `reactwoo_agent_write_audited`. Nothing is sent: the existing `/events/batch` queue only accepts visitor event types, and the agent-audit event shape isn't agreed yet.
- **Five-minute entitlement refresh.** The Cloud heartbeat runs hourly today. Until Cloud confirms an endpoint and cadence, Cloud-granted writes are refused as `entitlement_stale` more than 15 minutes after a heartbeat. That is safe but restrictive.
- **Signed snapshots.** The snapshot is trusted because it arrives over the site-credential channel. If Cloud signs snapshots, Core will verify the signature before storing.
- **Admin UI** for the switches and for granting the dedicated capabilities. Until then they are set by an administrator (options, role editor or WP-CLI).

## Questions for ChatGPT (Decision Cloud contract)

1. **Audit event:** the name and fields for agent-audit events. Proposed: the audit row minus `user_id`, plus `site_id`. Delivery is at-least-once, idempotent on `(site_id, audit_id)`. Is it a new endpoint or a new type on `/events/batch`?
2. **Entitlements:** is there an endpoint for the 5-minute refresh (or a heartbeat cadence change)? Are snapshots signed (key distribution, algorithm)?
3. **Plan keys:** confirm the `mcp.write.*` keys and which plans grant them.
4. **Migration:** how Cloud treats agent drafts on a site that switches to Cloud management (import, flag, or ignore).

## Tests

`tests/Agent/RWGC_AgentWritesTest.php` (18 tests) covers:

- every reason, in check order;
- fail-closed facts;
- draft-only, including an executor that publishes;
- concurrency and object authorisation;
- audit fail-closed, and no secrets in the audit;
- rate limits that refusals don't consume, and the per-agent daily allowance;
- the lock, 12-month retention, registry scope rules and snapshot age.

Mutation checks were run on the audit fail-closed, draft-result and denial-accounting guards.
