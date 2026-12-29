# RG-102: agent write foundation (Geo Core)

Status: **implemented on branch `feat/rg-102-agent-write-foundation`, not released.**

- Implements decisions D1–D7 from `RG-102-MCP-WRITE-DEPENDENCIES.md` (approved by Paul, 24 Dec 2026) and the 15 approved requirements.
- Dormant by default. The kill switches are off, the dedicated capabilities are granted to no role, and Core registers no write capability of its own.
- RG-99 (Pro) and RG-100 (Commerce) stay held until independent security QA.

## What is in Core

| Piece | File | Does |
|---|---|---|
| Write registry | `includes/agent/class-rwgc-agent-write-registry.php` | Satellites register write **capabilities**, never abilities, through `reactwoo_register_agent_writes`. **Only ReactWoo Geo plugins may register** (Core, Pro, Commerce, Optimise). A capability **does not write**: it declares `post_types` and `meta_keys` allowlists, plus a `prepare()` that turns the input into a draft spec, and an `authorize_object()` ownership rule. A definition with `execute` is refused, as are WooCommerce and core post types, price-like or core meta keys, and a commerce scope that touches prices, discounts, coupons, checkout, payments, shipping, tax, orders or inventory (normalised). Another provider can't take an existing id. **Code origin:** `prepare()` and `authorize_object()` must be declared in a file inside the provider plugin's own folder (`RWGC_PATH`, `RWGCP_PATH`, `RWGCM_PATH` or `RWGO_PATH`), checked by reflection, so naming a ReactWoo provider is not enough. |
| Policy | `includes/agent/class-rwgc-agent-write-policy.php` | One pure `decide(facts)` for every satellite, with checks in a fixed order and one reason code per refusal. `facts()` reads WordPress. Missing or odd facts fail closed. |
| Freshness | `includes/agent/class-rwgc-agent-entitlement-snapshot.php` | Age of the grant behind the write. A Cloud grant is aged from the authenticated sync that stored it. A standalone grant is aged from `rwgc_standalone_entitlements_confirmed_at`, which Pro supplies. Unknown or future times count as stale. |
| Audit | `includes/agent/class-rwgc-agent-audit.php` | Table `{prefix}rwgc_agent_audit`, not autoloaded. Rows hold a digest of the input with secret-looking keys removed, never raw input. Retention is 12 months (daily purge). It is also the source for rate limits. |
| Runner | `includes/agent/class-rwgc-agent-writes.php` | Lock, facts, idempotency, decide, then a pending audit row (the write is refused if it fails). `prepare()` runs under the publish guard. The spec is validated, **Core writes the draft**, and every post saved during the call is re-read. The row is closed, with a retry, or `audit_incomplete` is returned. |
| Write guard | `includes/agent/class-rwgc-agent-write-guard.php` | **Prevents publication and side effects before the state changes (R2-1/2/3, R3-1/3/5).** It is active only while an agent write runs.

**During `prepare()`:**
- Only reads are allowed.
- Mail (`pre_wp_mail`) and outbound HTTP (`pre_http_request`) are blocked.

**During Core's draft write (apply), the `posts` and `postmeta` tables are allowlisted.** Only the statement shapes `$wpdb` builds are accepted, and only for Core's own draft. That means the update target plus the posts Core's write inserts, learned from `insert_id`: the new draft and its revisions. The accepted shapes are:
- `INSERT INTO posts (cols) VALUES (literals)` with a literal non-live `post_status`, never missing (the column defaults to publish);
- `UPDATE posts SET col = literal, … WHERE ID = n`, with a non-live status;
- `DELETE FROM posts WHERE ID = n`, for revisions of the draft only;
- postmeta `INSERT … VALUES`, `UPDATE … WHERE post_id = n [AND meta_key = …]`, `UPDATE … WHERE meta_id = n`, and `DELETE … WHERE meta_id IN (…)`, with the owners looked up.

**Always refused:** joins, subqueries, derived tables, multi-table statements, REPLACE, INSERT…SELECT, ON DUPLICATE KEY, prepared SQL, CALL, SET, DDL and multiple statements. Other tables are not restricted.

**Parsing:**
- Executable comments (`/*!`, `/*!50000`, `/*M!`) are refused in every phase, because MySQL and MariaDB run them.
- `--` is a comment only when followed by whitespace or the end, as in MySQL.

**Hooks:**
- A transition to publish, future or private throws from the earliest listener, so no publication listener runs.
- `wp_insert_post_data` refuses (throws) any save of a post that is live now, rather than downgrading it to draft (R3-4).

**On any refusal:** the call fails with `publish_blocked` (audit reason `publish_prevented`, or `prepare_wrote` in `prepare()`) and the group is switched off. |
| Safety nets | `RWGC_Agent_Writes`, `RWGC_Agent_Live_Port` | **Hook snapshot (R3-2):** every callback on every hook is recorded before `prepare()`. Anything `prepare()` added (for example a `shutdown` callback or a late `query` filter) is removed, and anything it removed (for example the guard) is put back. Either counts as `prepare_wrote`.

**Live-set fingerprint (R3-1/R3-3):**
- Before `prepare()` and after apply, Core records every published, scheduled or private post (excluding revisions). For each it takes the status plus an MD5 of its modified time, slug, parent, order, password, type, title, content and excerpt.
- Any difference counts as a breach:
  - a post newly live goes back to draft;
  - a post that stopped being live gets its earlier status back directly, without hooks;
  - a changed one is reported.
- This also catches paths the guard can't see, such as a separate database connection.

**Defence in depth:** only posts that became live (publish, future or private) and weren't live before are put back to draft. Revisions (`inherit`) and already-live posts are left alone (R3-4).

**R3-6:** the pending audit row records the draft's id as soon as it exists.

**Known limits:**
- Code with its own database connection is only detected (for live posts), not prevented. Only first-party code from the plugin's own folder may register.
- A concurrent legitimate edit to a live post by another request during the few milliseconds of a write would also trip the group (fail closed).
- A stored database function called from a SELECT is outside the guard. |
| Draft store | `includes/agent/class-rwgc-agent-draft-store.php` | **The only writer.** It accepts title, content, excerpt and allowlisted meta for allowlisted post types, and refuses status, date, password, author, slug, parent and order. It inserts or updates with `post_status = draft` passed explicitly, and updates only posts whose **stored** status is draft. It computes the revision itself, from the post plus allowlisted meta. |
| Abilities bridge | `includes/platform/class-rwgc-wp-abilities-adapter.php` | Write abilities are listed only when their group is switched on and the site is managed locally (an exact `local`; null, empty or any other stored value counts as Cloud, R2-6). An application-password user is only known after the REST request is authenticated, so on `rest_pre_dispatch` the abilities the user may not use are unregistered. On `rest_post_dispatch`, any listing still holding them is filtered, and a single lookup returns 404 (R2-5). They carry `readonly: false` and the `destructive` flag, plus the common `object_id`, `expected_revision`, `status` (`draft` only) and `confirm` (destructive only) inputs. |
| Entitlement keys | `includes/entitlements/class-rwgc-standalone-license-provider.php` | Standalone mapping: `mcp.write.targeting` and `mcp.write.page_versions` come from Pro; `mcp.write.experiments` from an Optimise licence; `mcp.write.commerce` from a Commerce licence. The Cloud mapping comes from the Cloud snapshot. |

## Policy checks, in order

| # | Reason | Rule |
|---|---|---|
| 1 | `writes_disabled` | Global switch `reactwoo_agent_writes_enabled` is on (default off). |
| 2 | `group_disabled` | `reactwoo_agent_write_groups[group]` is on (default off). |
| 3 | `unknown_capability` | The capability is registered. |
| 4 | `agent_unauthenticated` | Called with an **application password**: `user:<id>:app:<uuid>`. A browser session is not an agent. |
| 4a | `idempotency_key_required` | Every write carries an `idempotency_key` (16–64 characters, `[A-Za-z0-9_-]`). |
| 5 | `capability_missing` | The user has the dedicated `reactwoo_agent_write_<group>` **and WordPress's own capability for this object**: the post type's `create_posts` for a new draft, or `edit_post` for an existing one. A role downgrade therefore removes access (RG102-9) **without requiring broad rights such as `manage_options`**. No role has the dedicated capability by default. |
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

**Publication is prevented before the state change.** Reverting after the fact is not enough: publish hooks, notifications, webhooks, pings and indexing may already have run.

1. **Capabilities don't write.** `prepare()` returns a description: title, content, excerpt and allowlisted meta. Anything else (`status`, `post_status`, dates, other post types, other meta) is refused as `invalid_spec`, and nothing is written.
2. **Core writes the draft.** `RWGC_Agent_Draft_Store` calls `wp_insert_post` or `wp_update_post` with `post_status => draft` set explicitly. A live status is never passed to WordPress, so no publish transition happens.
3. **Live objects are never edited.** An update needs the stored status to be `draft` (`object_not_draft`), and an agent can't make an existing live page or rule a draft either.
4. **Defence in depth:**
   - while `prepare()` and the write run, `wp_insert_post_data` turns `publish`, `future` and `private` into `draft`;
   - `save_post` records every post saved during the call, and all of them are re-read afterwards;
   - anything live is reverted with `force_draft`, the group is switched off and `reactwoo_agent_write_contract_breach` fires;
   - a `prepare()` that wrote anything is refused (`prepare_wrote`), even if what it wrote was a draft.
5. **Residual risk:** code that calls `wp_publish_post()` directly bypasses the post-data filter, because it updates the database itself. Only first-party ReactWoo plugins can register capabilities, and that call is still detected by the re-read: reverted, recorded and the group switched off.

**Idempotency (no duplicate mutations):**

- The key is unique per agent.
- A retry with the same key and the same input returns the stored result (`replayed: true`) **without running again**. A replay can't change anything, so the revision and rate-limit checks are waived for it; every other check, such as writes being switched on, still applies.
- The same key with different input is refused: `idempotency_conflict`.
- A key whose earlier attempt didn't finish cleanly is **never re-run**: `idempotency_unresolved`. That covers an attempt left pending after `audit_incomplete`, later marked unconfirmed, or one that failed.
- Refused attempts don't use up the key.

**Audit close-out (RG102-3):** if the closing update fails twice, the call returns `audit_incomplete` (503) rather than success. The pending row stays as evidence. The daily job marks rows still pending after 15 minutes as `unconfirmed` and fires `reactwoo_agent_audit_unconfirmed`. These rows still count against rate limits.

**Other robustness fixes from Grok's QA:**

- **Scope names (RG102-4):** compared after normalising case, spacing and plurals. Synonyms are covered too: pricing, sale, gateway, stock.
- **Cloud setting:** a corrupt `rwgc_cloud_connection` option counts as Cloud-managed (RG102-7).
- **Locking:** where `GET_LOCK` is unsupported (the SQLite drop-in), an atomic option row with a 30-second expiry is used instead (RG102-8).
- **Listing:** a known user without the capability doesn't see write abilities. An application-password user who isn't resolved yet still sees the definitions, and every call is refused (RG102-5).

**Audit schema v2:** adds `idempotency_key` with an index `(agent_id, idempotency_key)`, applied by `dbDelta` on `admin_init`.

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

**R2 additions:**

- `tests/Agent/RWGC_AgentWriteGuardTest.php` (6 tests) checks the SQL guard. It allows Core's draft writes as `$wpdb` builds them, including content containing `'publish'`. It refuses every publish path: `wp_publish_post()`'s UPDATE, aliases, CONCAT, variables, subqueries, comments, a JOIN, inserts that default to publish, multi-row inserts, INSERT…SELECT, ON DUPLICATE KEY, REPLACE, prepared SQL, CALL, DDL, multiple statements and unterminated SQL. During `prepare()` it allows reads only. It also checks that the transition throws, and that multisite table names match exactly.
- `RWGC_AgentWritesTest` adds 9 tests:
  - in `prepare()`: SQL publish refused before reaching the database; `wp_publish_post()` stopped before its listeners; any write trips the group;
  - from a save listener: `wp_publish_post()` on the new draft (the id is recorded); direct SQL publishing another post; publish followed by an exception;
  - a harmless listener is undisturbed; the guard is off outside agent writes; the capability code-origin check.
- `tests/test-rwgc-agent-surface.php` (21 checks) covers R2-6 (null, empty, other and corrupt management modes count as Cloud) and R2-5 (pruning on pre-dispatch, filtered listings, single lookup 404, per-group).
- Mutation checks: each of the following made tests fail:
  - the filter never refusing;
  - the transition never throwing;
  - the runner ignoring refusals in apply or in prepare;
  - dropping the ids seen in transitions.

  The old `management_mode()` fails the null case.

Real WordPress checks still needed (QA): with `transition_post_status` and `publish_*` listeners attached, confirm that a refused `wp_publish_post()` UPDATE leaves the row a draft and that no listener after the guard runs.

**Decision 433: declarative draft handlers, 100% local.** Basic MCP/Abilities draft writes in Geo Core free run entirely on the site, with no call-home and no ReactWoo-side execution. Decision Cloud is optional and opt-in on top, and calls the site's own allowlisted endpoints.

Capabilities are **data only**:
- `post_types` (the first is used when creating);
- `fields` (`title`, `content`, `excerpt`), each with `input`, `max`, `required`, `format` (`text` or `html`) and `description`;
- `meta`, keyed by meta key, each with `input` and `type` (`string`, `integer`, `boolean` or `json`), plus `max`, `min`, `enum`, `pattern`, `required` and `description`;
- `scope`: `own_drafts` (the default) or `any_draft`.

**Registration refuses:**
- `prepare`, `authorize_object`, `execute` and `callback`;
- any object or closure anywhere in the definition;
- unknown options;
- reserved input names (`object_id`, `expected_revision`, `idempotency_key`);
- Core's own `_rwgc_agent*` meta.

**What Core does (`RWGC_Agent_Declarative`):**
- derives the input schema (`additionalProperties: false`) and the meta keys; any `input_schema` or `meta_keys` supplied is ignored;
- validates type, length, range, enum and pattern;
- sanitises (`wp_kses_post` for html, `sanitize_textarea_field` for text);
- canonicalises JSON;
- builds the draft. That step is pure, so no extension callback runs inside the guarded write.

**Object permission is Core's own:**
- **Create:** the post type's create capability.
- **Update:** `edit_post`, an allowed post type, and, under `own_drafts`, Core's provenance stamp `_rwgc_agent_provider` matching the provider. Core writes that stamp on every draft it creates.

Input refusals return 400 with reason `unknown_property`, `missing_property`, `invalid_property` or `nothing_to_write`, plus the field name.

What remains in-process is WordPress itself and other plugins' save hooks during the draft write. The allowlist, the hold, the apply-hook restore, the cron refusal and the final check below cover those.

**R4-1: nothing deferred escapes (Grok 5ac).**
- **Hold.** Once an agent write starts, the guard holds for the rest of the PHP request and is never released. While holding:
  - every `posts` or `postmeta` write is refused (`hold_post_write`);
  - a move to a live status throws before any publication listener runs;
  - new cron events are refused.

  So `shutdown` callbacks at any priority, `register_shutdown_function()` and `__destruct()` that code queued during the write cannot publish or change posts. Mail and HTTP are allowed again after the write. Core's own repairs (revert to draft, restore an earlier status) run through `RWGC_Agent_Write_Guard::as_core()`.
- **Apply hooks.** Hooks added by other plugins during the draft write (for example `shutdown`, `rest_post_dispatch`, `rest_pre_serve_request`) are removed afterwards. Removing an existing hook during the write is a breach.
- **Cron.** `pre_schedule_event` and `pre_reschedule_event` refuse new events during prepare, apply and the hold. From `prepare()` this is a breach; from other plugins' save hooks it is skipped and listed in `cron_skipped()`. Cron already queued before the write is unaffected, and cron runs in another request, outside every in-process guard. The independent Cloud audit is the control for that (ChatGPT's contract).
- **Final check.** A `register_shutdown_function()` callback (re-queued up to three times, so it runs after callbacks queued later) compares the live set with the one recorded when the write settled. If anything was refused while holding, or the live set changed:
  - it reverts what it can;
  - it switches the group off;
  - it marks the audit row `failed` (`deferred_blocked` or `deferred_changed`) through `note_breach()`.

**R6: after the last in-process check (Grok 5ah).** PHP runs destructors after the last shutdown function, and code with its own database connection bypasses `$wpdb`, so no check inside the agent's request can see or stop it (R6-1). A crashed shutdown callback can also skip the final check (R6-3), and destructor refusals happen after it (R6-2). `RWGC_Agent_Request_Check` covers these from the **next** request on the site, still 100% local (Decision 433):

- **The record.** At the end of the agent request, Core stores:
  - the time;
  - the live-set fingerprint the write settled on;
  - the request's writes (audit ids, groups);
  - `state: pending`;
  - the hold-refusal count.

  It goes in a non-autoloaded option, with an autoloaded flag so other requests pay nothing. The final check sets `final_ok` or `final_breach`.
- **Hold refusals** (R6-2) are counted with one atomic `INSERT … ON DUPLICATE KEY UPDATE`, so a refusal in a destructor is counted while `$wpdb` is alive.
- **The next request** (`init` at -100, never inside an agent write) checks the record when it is at least 5 s old, or 60 s if still `pending`, so the agent's own request can finish:
  - still `pending` → `final_check_incomplete` (R6-3);
  - more refusals than the final check saw → `post_request_blocked` (R6-2);
  - a different live set, for posts whose `post_modified_gmt` is no later than the agent request plus 5 s → `post_request_changed` (R6-1). Newly live posts go back to draft and lost ones get their status back. A later legitimate WordPress edit has a newer modified time and isn't blamed.
- **On any of these:** the groups are switched off, the audit rows are marked `failed` with the reason, and the record is removed.
- **Remaining limit:** code with its own connection that also forges a later `post_modified_gmt`, or changes only live meta, isn't attributed. That is for the optional, independent Cloud audit. The full threat boundary is below (R7).

**R7-1 / R7-5: back-to-back agent requests (Grok 5am).** A second agent request used to replace a record that the next request had not checked yet. Its own `init` check is deferred while the first record is under 5 s old, so it re-baselined on a live set that already held the first request's destructor publish, and a `pending` record lost its `final_check_incomplete`. Now `put()` never replaces an unverified record from another request; it **carries it forward**:
- the **baseline** (fingerprint) of the oldest unverified request, since agent writes only change drafts and the baseline stays valid;
- its **writes**, so every request's audit rows fail together;
- the **lowest refusal count**, so a refusal in request 1's destructor is still a breach even though request 2's final check counted it;
- every **still-pending request** with its own time. It is reported as `final_check_incomplete` once its 60 s grace has passed. A request whose final check finishes late clears only its own entry: `update()` is bound to the request id and never changes another request's state.
- **Attribution windows.** A change is attributed when its modified time is no later than the first request plus 5 s, or within 5 s either side of any of the carried requests, **unless a person saved it last** (R8-1, below). Timing alone cannot tell an editor's publish in those seconds from a late agent change, so before R8-1 an editor's publish within about 5 s of an agent write was put back to draft.

**R8-1: a person's own save is not taken for a late agent change (Grok 5cf).** When a post is saved through WordPress (`wp_after_insert_post`) in a request that is **not** an agent request, Core stores the post's fingerprint (the live-snapshot hash: status, modified time, slug, parent, order, password, type, title, content, excerpt) in the post meta `_rwgc_agent_editor_change`. The check treats a changed post as the person's, not the agent's, only while that mark still **equals the post's current fingerprint**, so a later change by any path is attributed again. The mark is written only when all of these hold:
- agent writes are on, or a record is waiting;
- the request has no agent write or hold (the agent's shutdown callbacks and destructors run while holding, so they never mark);
- it is not cron and not authenticated with an application password (the agent's credential);
- a logged-in user who may edit that post made the save.

The key is under the `_rwgc_agent` prefix, so the hold refuses an agent request's own `$wpdb` write of it (R7-6 keeps that prefix refused). Not covered: an editor's **permanent deletion** within the window (no post is left to carry the mark) is still treated as the agent's; that fails closed (group off, audit `failed`).

**Before switching agent writes on (operator note, N9-1).** A person's change is only recognised as theirs when it is saved in a normal logged-in session. A change saved through an **application password** (the WordPress mobile app, an external editor, a deployment or sync tool) is treated like the agent's: if it lands within about 5 s of an agent write (up to about 60 s while a request is pending), the post is put back to draft and that agent write group is switched off. This fails closed, but on sites where people publish through application passwords, switch writes on only for groups whose content those tools don't touch, or keep that publishing away from agent activity. Check the agent audit log for `post_request_changed` before switching a group back on.

**Uninstall (N9-2).** Removing Geo Core deletes its `_rwgc_agent_*` post meta (provenance and editor marks), the post-request record, flag and refusal counter, the write lock option, the agent write switches (so a reinstall starts dormant) and the scheduled audit purge, on every site of a network. The agent audit table is **kept** on purpose: it is the 12-month evidence of what agents changed. Drop `{prefix}rwgc_agent_audit` by hand if that evidence is no longer needed.

**R8-3.** The run writes the record (`put()`) **before** releasing the write lock, and the next request's check judges and clears the record **under the same lock** (or defers when an agent request holds it). Two agent requests, or a check and an agent request, can no longer overwrite or clear each other's record.

**R8-2: what "pending" costs (documented, not changed).** While any carried request is still `pending`, the whole check waits for its 60 s grace. A later request's destructor publish therefore stays public for **up to about 60 s**, not 5 s. And one breach fails **every** audit row in the carried chain, including requests that were clean. Both fail closed.

**R7-6.** A plugin's deferred (`shutdown`) meta save on the agent's **own** draft is allowed while holding, as long as the draft is not live: insert, update and delete by `meta_id` or `post_id`, looked up as in apply. Posts-table writes, meta of any other post, a draft that has gone live, and Core's own `_rwgc_agent*` keys stay refused (`hold_post_write`).

**Threat boundary of the post-request check (Decision 439a).** It is **detection and partial recovery on the next request, not prevention.** On site, Core can't see or stop code running **after** its last shutdown function (destructors) **over its own database connection**. Paul accepted that class as residual risk, covered by next-request detection and the optional Cloud audit (Decision 439a). Within it:

| Path | What happens |
|---|---|
| A publish or unpublish of a post | Detected on the next request at least 5 s later (**up to about 60 s** while a carried request is still `pending`, R8-2). Reverted (back to draft, or the status restored); group off; audit `failed`. **The post is publicly live until then (R7-4):** on an idle site until any request, and page caches, CDNs or crawlers may keep a copy. |
| A live content edit or deletion | Detected (group off, audit `failed`), **not restored**: the fingerprint holds hashes, not content (R5-2). |
| A change written more than 5 s after every agent request, with a real `NOW()` modified time, for example a slow destructor (R7-2) | **Not attributed**: indistinguishable from a later editor's change. |
| A change to live post meta only, for example `_elementor_data` (R7-3) | **Not detected**: the fingerprint covers post rows, not meta. |
| A forged future `post_modified_gmt` | **Not attributed.** |
| A forged editor mark: writing `_rwgc_agent_editor_change` with the post's new fingerprint over its own connection (R8-1) | **Not attributed.** Same class as a forged modified time: it needs its own connection, which the hold cannot see. |
| An editor's change near an agent write (R8-1) | **Not blamed** when the person saved it last in their own request. A permanent deletion in the window is still blamed (fails closed). |
| Tampering with the check itself (R7-7): deleting `rwgc_agent_request_check`, setting `rwgc_agent_request_check_pending` to 0, rewriting `sum`/`ids`, or resetting `rwgc_agent_hold_refusals` | **Not detected.** On-site evidence can be rewritten by code that has the database. |

Everything in the table needs first-party code (only reviewed ReactWoo plugins can register capabilities) to run its own connection from a destructor. The independent Cloud audit (optional, opt-in) is the control for these; Core never calls home for it (Decision 433).

**R6-4.** Revision pruning follows a chain of revision parents (up to five levels) back to the draft. That covers a pruned revision that is itself a child of a revision: re-parenting to that revision, its row and its meta.

**R6-5.** Hooks other plugins add during the draft write are now **kept**, so their deferred saves run. Their post writes are still refused by the hold; options, other tables and (R7-6) meta on the agent's own non-live draft work. Removing a hook (for example the guard) is still a breach and is undone.

**R5-1 (revision limits).** `wp_delete_post()` of one of the draft's own revisions is allowed:
- the two re-parent statements, `UPDATE posts SET post_parent = <draft> WHERE post_parent = <revision> AND post_type = 'attachment'|'revision'`, but only when the revision's parent is the draft;
- the revision's meta (`DELETE … WHERE meta_id = n`, owner looked up);
- the revision row itself.

**R5-3.** An UPDATE of the draft may not change its `post_type` or `post_parent` (current values are looked up), and only a revision may become `inherit`.

**R5-2 (accepted limit).** A live-content change made through a separate database connection is detected and trips the group, but is not restored: the fingerprint holds hashes, not content. The same applies to live post meta changed that way. Only reviewed first-party code may register capabilities.

**R3 history:** the Cursor agent's `0cea9f4` (blocklist of live-post ids, a full `get_posts()` live snapshot, and a hold until shutdown) was replaced by the allowlist above in the next commit. Probes against `0cea9f4` showed these statements allowed:
- `WHERE ID = n OR 1=1`, and `… OR post_status = 'publish'` (rewrites or unpublishes every post);
- `post_id = n OR post_id = live`, and `DELETE FROM postmeta WHERE meta_key = …` (meta of live posts).

Two further problems in that version:
- `guard_post_status()` read `$data['ID']`, which `wp_insert_post_data` never contains, so the live-post check didn't run;
- the snapshot loaded every live post's content and meta twice per write.

The allowlist refuses all of these before the database.

**R3 additions (Grok 5x):**

- `RWGC_AgentWriteGuardTest` (11 tests):
  - every SQL string in Grok's #146 comment, section 6, plus the `/*!50000` form;
  - Core's own draft writes as `$wpdb` builds them, including revisions, guid updates, revision pruning and all four meta shapes;
  - R3-3 writes to other posts (content, delete, a revision of another post, meta by `post_id`, `meta_id` and `meta_key`, OR or `post_parent` targeting, every row, joins);
  - MySQL comment rules, learning the inserted id, mail and HTTP, and hook restore.
- `RWGC_AgentWritesTest` adds 7 tests:
  - R3-2: a `shutdown` callback registered in `prepare()` is removed and the group trips;
  - R3-3: content, delete and meta on a live post from a listener;
  - R3-4: updating a live post is refused, not taken offline; a trashed live post gets publish back; revisions are not force-drafted;
  - the live-set check catches a publish that bypasses the guard;
  - R3-6.
- **Mutation checks:** ten defences were each disabled in turn, and every one made a test fail.
- **R3-7 (Info):** discovery is unchanged (dedicated capability). **R3-8 (Info):** an empty connection record or one with no `management_mode` counts as never configured, so `local`. That is intended.
