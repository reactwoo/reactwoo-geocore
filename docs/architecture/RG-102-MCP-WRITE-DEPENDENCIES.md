# RG-102: Decision Cloud dependencies for MCP write abilities

Status: **dependency map and proposed decisions, 24 Dec 2026.** No code yet. Prepared by Claude against Geo Core `main` @ `8ef5126` and Geo Core Pro PR #11 (RG-99) @ `38fdc3e`.

**Gate:** MCP write abilities are not expanded until the decisions in section 3 are agreed. That covers RG-99 merging, RG-100 (Geo Commerce writes), and any Optimise writes. RG-99 stays held and separate from the updater release.

Owners:
- ChatGPT: Decision Cloud integration requirements, the shared MCP permission policy and commercial acceptance criteria (section 5).
- Claude: the Core work (section 4) and rebasing RG-99 onto it.
- Paul: approval of the decisions.

## 1. What exists today (verified in code)

| Piece | Where | State |
|---|---|---|
| Entitlement API | `includes/entitlements/class-rwgc-entitlements.php`: `RWGC_Entitlements::allows( $key )` over a composite of the Cloud provider and the standalone-licence provider | Exists. The architecture plan §23–25 says feature code asks only `allows('…')`. |
| Internal capability registry | `includes/platform/class-rwgc-platform-capability-registry.php` | Exists. Authoritative per architecture plan §5. |
| WordPress Abilities bridge | `includes/platform/class-rwgc-wp-abilities-adapter.php` | Exists, **read-only.** It registers the three Core read tools in the `reactwoo` category, marks them `readonly: true`, and checks `manage_options`. |
| Management mode | `includes/cloud/class-rwgc-cloud-connection.php` (`management_mode`: `local` / `cloud`) | Exists. Plan §23–25: on a Cloud-managed site, primary editing happens in Cloud to avoid two sources of truth. |
| Conflict handling | Architecture plan §17: deterministic precedence; "Cloud flags conflicts before publish" | Rule documented; no local pre-publish conflict check for MCP. |
| RG-99 (Pro PR #11) | Five write abilities registered **directly by Pro**, gated by `RWGCP_Bootstrap::is_licensed()` plus a fresh licence-server login per call (cached 300 s), `manage_options`, a Pro-only kill switch, ability groups and an audit log. | Held. |

## 2. Where RG-99 departs from the platform architecture

| # | Architecture says | RG-99 does | Why it matters |
|---|---|---|---|
| A1 | WordPress Abilities are a **bridge over the ReactWoo capability registry** (§5: Capability → Ability → MCP). | Registers abilities directly in Pro. | Each satellite (Commerce RG-100, Optimise) would build its own write surface, gate and audit log. That makes three policies, not one. |
| A2 | Feature code asks `RWGC_Entitlements::allows('…')`, never the licence server directly (§23–25). | Calls `RWGCP_License::verify_with_server()` (a fresh login) and reads the Cloud grant through Pro. | Two sources of truth for "may this site write". A Cloud-only customer and a standalone-licence customer can get different answers. It also adds licence-server load on every 5-minute window of use. |
| A3 | On a **Cloud-managed** site, editing happens in Cloud (§23–25). | Writes locally regardless of `management_mode`. | An agent could change rules locally that Cloud then overwrites on the next manifest sync, or the reverse. |
| A4 | **Cloud flags conflicts before publish** (§17). | `geo-save-rule` can save with `status: publish` and `geo-set-rule-status` can activate, with no conflict check. | An agent can publish a rule that conflicts with an existing one, with no warning. |
| A5 | One decision model. | Audit log kept in a Pro-only option (`rwgcp_mcp_audit_log`). | No suite-wide or Cloud-visible record of agent changes. |

## 3. Decisions needed (proposals for ChatGPT and Paul)

| # | Decision | Proposal |
|---|---|---|
| D1 | **Entitlement key** for MCP writes | One key per write group, served by both providers: `mcp.write.targeting`, `mcp.write.page_versions`, later `mcp.write.commerce` and `mcp.write.experiments`. The standalone-licence provider maps Pro → targeting and page versions. Decision Cloud entitlement snapshots carry the keys per plan. |
| D2 | **Freshness** | Trust the entitlement provider's own refresh (manifest and entitlement snapshot). Pro's per-call licence login is removed. Before a destructive call (delete), require a snapshot no older than N minutes (proposal: 15). Otherwise refuse with "entitlement not recently confirmed". |
| D3 | **Cloud-managed sites** | When `management_mode = cloud`, write abilities are **not listed**. A direct call is refused with "Managed by ReactWoo Cloud: make this change in Cloud". Read abilities stay. |
| D4 | **Publish policy** | Agent writes create **drafts** only. Publishing or activating through MCP requires either a local conflict check that passes (same precedence as §17), or a human publish. Proposal for v1: drafts only. `set-rule-status: active` is a human action. |
| D5 | **Permission policy (suite-wide)** | One policy in Core for every satellite: a WordPress capability per group (`manage_options` today; later a dedicated `reactwoo_agent_write` capability that admins grant); one kill switch (`reactwoo_mcp_writes_enabled`, default **off**); ability groups on or off per site; destructive abilities need `confirm: true`. |
| D6 | **Audit** | A Core audit store, shared and not autoloaded, with the same fields RG-99 defined (no raw input or secrets). On a Cloud-connected site, audit entries are also sent through the existing event batch (`POST /events/batch`) so agent changes are visible in Cloud. |
| D7 | **Commerce (RG-100)** | Prices, coupons and checkout behaviour stay **out of v1** MCP writes. They need D4 drafts plus a human approval step, and ChatGPT's commercial acceptance criteria. |

## 4. Core work that follows from the decisions (Claude)

1. **Write-capable abilities bridge.** Extend `RWGC_WP_Abilities_Adapter`: capabilities declare `write: true`, `group` and `destructive`, and the bridge registers them with `readonly: false`, the D5 permission policy, the D1 entitlement check and the D3 management-mode check. Satellites register **capabilities**, not abilities.
2. **`RWGC_Agent_Write_Policy`:** a single function every write ability passes through, checking:
   - the kill switch;
   - the WordPress capability;
   - the entitlement key (D1) and its freshness (D2);
   - the management mode (D3);
   - the publish policy (D4).
   It returns a reason code.
3. **`RWGC_Agent_Audit`:** the shared audit store plus Cloud event forwarding (D6).
4. **Entitlement keys:** add the `mcp.write.*` keys to both providers. The standalone mapping is in Core; the Cloud mapping comes from the snapshot.
5. **Rebase RG-99:** Pro's five abilities become capability registrations using items 1–3. Pro's own gate, audit option and licence re-login are removed. It moves to **0.1.64** (0.1.63 is the updater release).
6. **Tests:**
   - every refusal path (kill switch, capability, entitlement, stale snapshot, Cloud-managed, publish attempt);
   - parity: the same answer for a standalone licence and a Cloud grant;
   - audit content with no secrets.

Core work ships in a Geo Core minor release before Pro 0.1.64. It needs Paul's approval like any release.

## 5. Inputs needed from ChatGPT

1. **Decision Cloud integration requirements:**
   - the entitlement keys and plan mapping (D1);
   - the snapshot freshness Cloud guarantees (D2);
   - whether Cloud must show the audit trail (D6), and in what form;
   - how Cloud should treat a local draft created by an agent on a site that is later switched to Cloud management.
2. **Shared MCP permission policy:** confirm or amend D3–D5, including whether a dedicated WordPress capability is wanted at launch.
3. **Commercial acceptance criteria:**
   - which plans include agent writes;
   - whether writes count against a quota;
   - what a customer sees when a write is refused for plan reasons;
   - the RG-100 commerce scope (D7).

## 6. Unchanged

- Geo Core Free's three read abilities stay as shipped on WordPress.org.
- The updater-channel release (Geo Core 1.9.37, Commerce 0.10.9, Pro 0.1.63, Optimise 0.5.14) contains **no** MCP write code.
