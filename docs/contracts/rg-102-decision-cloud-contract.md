# RG-102 Decision Cloud contract: proposal v1 (for ChatGPT review)

Status: **proposal**. Nothing here is implemented in Core until it is agreed. Agent writes stay off by default until every item has passed independent QA.

Today Core authenticates to Cloud with `Authorization: Bearer <site_secret>` (`RWGC_Cloud_HTTP`) and nothing is signed. This contract adds signing where Core must trust Cloud's answer (entitlements). Where Cloud must trust Core (audit), it relies on idempotency.

## 1. Signed entitlement snapshot

**Request** (Core to Cloud, site credentials):

```
GET /v1/sites/{site_id}/entitlements?nonce={32 hex}
Authorization: Bearer <site_secret>
```

**Response:**

```json
{
  "envelope": {
    "schema": "reactwoo.entitlements/v1",
    "site_id": "site_…",
    "seq": 1842,
    "issued_at": "2026-12-25T07:00:00Z",
    "expires_at": "2026-12-25T07:15:00Z",
    "nonce": "<echo of request nonce>",
    "agent_writes": { "allowed": true },
    "entitlements": [ { "key": "mcp.write.targeting", "allowed": true, "limit": null } ]
  },
  "key_id": "rw-ent-2026-1",
  "alg": "Ed25519",
  "signature": "<base64url signature over JCS(envelope)>"
}
```

**Signing:**

- Ed25519 (`sodium_crypto_sign_verify_detached`, available in PHP 8.1, which Core already requires), over the RFC 8785 canonical JSON of `envelope`.
- **Key distribution:** a root public key is pinned in Core releases. Cloud publishes `GET /v1/keys`, a key set signed by the root key that lists the active `key_id`s with validity windows. Rotation therefore needs no plugin release; replacing the root key does.

**Core accepts a snapshot only if all of these hold:**

- the signature is valid;
- `site_id` matches the paired site;
- `nonce` matches a request Core sent in the last 60 seconds;
- `seq` is greater than the stored `seq`, or equal with an identical envelope hash (replay of an older snapshot is refused);
- `issued_at` is no more than 60 seconds in the future;
- `expires_at` is in the future.

Anything else is discarded, and the previous snapshot keeps ageing towards stale.

**Freshness:** a write needs a verified snapshot whose `issued_at` is no older than 15 minutes, and not expired (`expires_at` ≤ `issued_at` + 15 minutes). Age is measured with Cloud's time, cross-checked against local receipt time; the larger age wins.

## 2. Five-minute refresh

- Core refreshes every **5 minutes**, but **only while agent writes are switched on** (global switch on and at least one group on). Dormant sites keep the hourly heartbeat, so Cloud load doesn't rise for every Cloud site.
- On demand: a write that finds the snapshot older than 10 minutes triggers one synchronous refresh (timeout 5 seconds) before the policy is decided.
- **Failure:** Core keeps the last verified snapshot until it is 15 minutes old. After that, Cloud-granted writes fail with `entitlement_stale` (fail closed). Standalone grants are unaffected.

## 3. Revocation

- **Expiry:** snapshots expire after at most 15 minutes, which bounds how long a revoked grant keeps working.
- **Immediate:**
  - the heartbeat response may carry `"refresh_entitlements": true`, which makes Core refresh at once;
  - a snapshot with `agent_writes.allowed: false` blocks all agent writes on the site.
- **Cloud can switch writes off but never on.** Switching on is local, by an administrator.
- **Agent credentials:** an application password revoked in WordPress takes effect on the next request (verified by Grok, 5l criterion 3).

## 4. Audit synchronisation

**Request:**

```
POST /v1/sites/{site_id}/agent-audit/batch
Authorization: Bearer <site_secret>
Idempotency-Key: <sha256 of the sorted audit_id:row_version list>
```

```json
{
  "schema": "reactwoo.agent-audit/v1",
  "events": [
    {
      "audit_id": 913,
      "row_version": 2,
      "created_at": "2026-12-25T07:01:02Z",
      "agent": "user:3:app:<uuid>",
      "capability": "geo.rule.save_draft",
      "group": "targeting",
      "object_type": "rwgc_rule",
      "object_id": "42",
      "outcome": "applied",
      "reason": "",
      "revision_before": "",
      "revision_after": "r2",
      "input_digest": "<sha256>"
    }
  ]
}
```

- **Payload rules:** no raw input, no secrets, no WordPress user names or e-mail addresses. The agent is referenced by user id and application-password UUID.
- **Delivery:**
  - at-least-once;
  - Cloud upserts on `(site_id, audit_id)` and keeps the highest `row_version` (a row moves from pending to applied/failed/unconfirmed);
  - the response lists `acked: [{audit_id, row_version}]`, and Core marks those rows `cloud_sync = sent`;
  - batches of up to 100, with exponential backoff (1 minute up to 1 hour).
- **Recovery:** `GET /v1/sites/{site_id}/agent-audit/cursor` returns Cloud's highest contiguous acked `audit_id`. On mismatch (Cloud data loss, a restored site database), Core re-sends from that cursor. Rows already purged by the 12-month retention are reported as a count, not re-sent.
- **Backlog gate:** while unsynced rows older than 24 hours exist, **Cloud-granted** writes are refused with `audit_sync_stalled`. Standalone writes are unaffected, because their audit is local by design.

## 5. Administrator permission controls (local, Core)

- **Settings screen:** Geo Core › Settings › Agent access, for `manage_options` users only, with nonce checks and re-entering the password to switch on:
  - the global switch and group switches;
  - granting or revoking `reactwoo_agent_write_<group>` per user;
  - a list of the agents (application passwords) that wrote in the last 30 days.
- **Config auditing:** every change is written to the audit table as `outcome = config`, and synced in the same way.
- **Cloud:** shows these settings read-only and can force writes off (§3), never on.

## 6. Local and Cloud management transitions

- **Local to Cloud** (`management_mode` becomes `cloud`):
  - writes are refused at once (implemented);
  - the global switch is **reset to off**;
  - Core sends Cloud an `agent_drafts` inventory: applied audit rows whose objects are still drafts (`object_type`, `object_id`, `capability`, `audit_id`).
  - Cloud decides whether to import, flag or ignore them. Core never deletes them.
- **Cloud to local:** the switches stay off until an administrator turns them on.

## Questions for ChatGPT

1. Do you agree with the Ed25519 + JCS + root-pinned key set, or prefer another scheme?
2. The endpoint paths and payloads above, or your existing Decision Cloud conventions?
3. Are the backlog gate (24 hours) and the reset-to-off on mode change acceptable?
4. Which plans grant `mcp.write.*` in Cloud?
