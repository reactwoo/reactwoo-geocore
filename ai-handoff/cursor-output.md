# Cursor output

## Status
needs-review

Honour legacy Elementor hide mode on the frontend. Not merged, tagged, or released.

## Files changed
- `includes/integrations/elementor/class-rwgc-elementor-frontend.php` — read saved Elementor JSON instead of control defaults; drop unsaved `show_if` mode defaults so a pre-split `rwgc_visibility_mode: hide_if` still hides.
- `assets/js/rwgc-elementor-library-bridge.js` — when the new country-mode key was never saved, show hide in the inspector and keep the hidden legacy field aligned after a mode change.
- `tests/Integrations/RWGCElementorLegacyHideModeTest.php` — US hidden / GB shown for legacy hide; explicit new show/hide unchanged.
- `CHANGELOG.md` — unreleased fix note.

## Not changed
- Gutenberg Geo Content legacy `mode: hide` (open PR #150).
- Attribution touch-cookie double encode (open PR #137).
- Version bump, merge, or tag.

## Commands run
- Reproduced before the fix: legacy hide-in-US rendered for US and hid for GB.
- After the fix: US hidden, GB shown. Explicit new `hide_if` / `show_if` unchanged.
- `php /tmp/phpunit-9.6.phar -c phpunit.xml.dist tests/Integrations/RWGCElementorLegacyHideModeTest.php` — 4 tests, OK.
- `php /tmp/phpunit-9.6.phar -c phpunit.xml.dist tests/Integrations/RWGCGeoContentEscapePathsTest.php` — 8 tests, OK.
- `node tests/test-rwgc-elementor-rule-status.js` — OK.

## Remaining errors
None in the files above.

## Prior pass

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

# Cursor output

## Status
done

Geo Core 1.9.34 skips `setcookie()` for `rwgc_rv`, `rwgc_returning`, and attribution snapshots once headers are sent. The Weather Strip page on the clean site no longer prints the warning.

## Files changed
- `includes/context/class-rwgc-context-attribution.php` — `send_cookie()` returns when `headers_sent()` is true.
- Version, readme, and changelog bumped to 1.9.34.
- `tests/Engine/RWGC_ContextAttributionTest.php` — resolve after output still records the visit class.

## Not changed
- Geo Commerce widgets. Cookie values for the current request are still stored in `$_COOKIE`.

## Commands
- Standalone PHP check: first visit sets `rwgc_rv` to `n`; after output, resolve does not emit “headers already sent”.
- Clean site `GET /widget-coverage/`: warning absent, “Weather unavailable” and the progress bar still present.

## Remaining errors
- None from this check.

## Status
done

Gutenberg save no longer strips backslashes from a page that contains an A/B block or an experience slot. Not tagged.

## Files changed
- `includes/integrations/gutenberg/class-rwgc-gutenberg-ab.php` — `sync_on_save()` passes serialized blocks through `wp_slash()` before `wp_update_post()`.
- `includes/integrations/gutenberg/class-rwgc-gutenberg-experience-slot.php` — same slash on the experience-slot sync write.
- `tests/AB/RWGC_AB_StoreTest.php` — `wp_update_post()` stub unslashes, matching core.
- `tests/AB/RWGC_Gutenberg_ABTest.php` — a page with `C:\Users\ada` and query-string URLs still round-trips after the first A/B save.
- `CHANGELOG.md` — Unreleased fixed note.

## Not changed
- No version bump and no tag.
- A/B test title updates, Elementor meta writes, and the REST nonce matcher were not changed.

## Commands
- `php /tmp/phpunit-9.6.phar --bootstrap tests/bootstrap.php --stderr --filter 'RWGC_Gutenberg_ABTest|RWGC_AB_StoreTest'` — 24 tests, 259 assertions, OK.
- The same backslash test without `wp_slash()` failed: saved block JSON no longer decoded (`Undefined array key 0`).

## Remaining errors
- None from this check.

## Status
done

REST cookie nonce bypass on routes other than `POST /reactwoo-geocore/v1/ab/event`. Not tagged.

## Files changed
- `includes/ab/class-rwgc-ab-tracker.php` — `allow_public_event_without_nonce()` follows the route WordPress dispatches (`$wp->query_vars['rest_route']`, else the path after the REST prefix, else plain `rest_route`). A query string that only contains the event path no longer clears `rest_cookie_invalid_nonce`.
- `tests/AB/RWGC_AB_TrackerTest.php` — other REST routes, a prefix match (`ab/eventual`), subdirectory pretty URLs, plain permalinks, and the parsed query var.
- `CHANGELOG.md` — Unreleased security note.

## Not changed
- The event route stays public and still accepts a logged-in browser with no REST nonce.
- No version bump and no tag.
- Fragment render route detection was not changed.

## Commands
- `php /tmp/phpunit-9.6.phar --bootstrap /tmp/rwgc-tracker-bootstrap.php --stderr tests/AB/RWGC_AB_TrackerTest.php --filter 'test_a_different_rest_route_keeps_the_cookie_nonce_error|test_event_route_is_public|test_rest_server_accepts'` — 3 tests, 92 assertions, OK. The bootstrap only supplied `get_option`, `update_option`, and the A/B store and cache stubs that the full suite already loads. `test_server_and_fragment_wrappers_expose_the_click_goal_and_the_beacon_script` still needs `shortcode_atts()` from the shortcode file and was not part of this check.

## Remaining errors
- None from the route check itself.

## Status
done

Geo Core 1.9.28 readiness fixes, including the sticky-arm buffer from #118 and the RG-85 HMAC geo-cache from #120. Not merged and not tagged.

## Files changed
- `includes/ab/class-rwgc-ab-cache.php` — `GET /ab/render` returns the existing 404 (`rwgc_ab_not_running`, `no-store`, `X-LiteSpeed-Cache-Control: no-cache`) when a stored source post fails `is_post_publicly_viewable()` or has a password. Version fallback is 1.9.28.
- `includes/class-rwgc-shortcodes.php`, `includes/integrations/gutenberg/class-rwgc-gutenberg-ab.php`, `includes/integrations/elementor/class-rwgc-elementor-ab.php` — the three HTML providers use the same public-source check. Gutenberg drops the `mt_rand` and `strip_tags` fallbacks. `excerpt_length` and `DONOTCACHEPAGE` have phpcs ignores.
- `includes/ab/class-rwgc-ab-assignment.php` — singular front-end template buffer so `setcookie()` still runs after the theme header. Skips REST, AJAX, cron, feeds, admin, bots, and file or download responses. `rwgc_ab_buffer_template` disables it. Shutdown flushes the buffer and does not discard it.
- `includes/ab/class-rwgc-ab-tests.php` — translators comment on `_n_noop()`, and `suppress_filters` removed.
- `includes/ab/class-rwgc-ab-tracker.php` — `wp_parse_url()` only, and a `DONOTCACHEPAGE` ignore.
- `includes/ab/class-rwgc-ab-db.php` — phpcs ignore on the interpolated daily-table name.
- `admin/views/visibility-rules-edit.php`, `includes/class-rwgc-visibility-rule-editor-presenter.php`, `includes/class-rwgc-shortcodes.php` — phpcs ignores for the country-chip and `[rwgc_if]` `exclude` keys.
- `includes/cloud/class-rwgc-cloud-telemetry.php` — privacy-policy text names `rwgc_ab`.
- `readme.txt`, `CHANGELOG.md`, `reactwoo-geocore.php`, block asset versions, `RWGC_VERSION` fallbacks, and the version checks in tests — 1.9.28. Readme Description, Usage, FAQ, and External services cover free A/B testing and the cookie.
- `composer.lock`, `vendor/composer/ca-bundle/src/CaBundle.php`, `vendor/composer/installed.json`, `vendor/composer/installed.php` — `composer/ca-bundle` 1.6.1.
- `tests/AB/RWGC_AB_CacheTest.php` — draft, private, pending, future, password, trash, non-viewable type, and a published page.
- `tests/AB/RWGC_AB_AssignmentTest.php`, `tests/AB/rwgc-ab-unbuffered-cookie.php` — buffer scope, and a PHP process with `output_buffering=0` where the header makes `headers_sent()` true unless the buffer is already open.
- `tests/AB/RWGC_Elementor_ABTest.php` — the Elementor source page is a published post so the new check can see it.
- `tests/bootstrap.php` — `post_password` on the post stub, and an `is_post_publicly_viewable()` stub.

## Not changed
- Pull request #121. This branch does not push to #118 or #120.
- No merge and no tag.
- `Tested up to` stays 7.1. Plugin URI and Author URI are unchanged.
- Cache policy (`private, no-store`, `DONOTCACHEPAGE`, LiteSpeed vary) is unchanged. The buffer only holds the template so those headers can still be sent.

## How #118 was incorporated
#118 (`fc6cb85` on `cursor/critical-bug-resolution-34ff`) was two commits behind `4b8a080` and its CI failed. The changes were re-applied on current main instead of pushing that branch. `test_template_buffer_lets_a_classic_theme_set_the_cookie_after_the_header` expected a new output buffer, but in the full suite PHPUnit has already written to stdout, so `headers_sent()` is true, `buffer_template()` returns, and the level stays 1 against an expected 2. The replacement runs `php -d output_buffering=0` outside PHPUnit. Without the buffer, the theme header makes `headers_sent()` true and `setcookie()` does not run. With the buffer opened first, the cookie is sent and the next request keeps the same arm. #118 can be closed as superseded by this pull request.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 316 tests, 22552 assertions, OK, after folding #120. The render-source 404 tests and the HMAC rate-limit tests both passed.
- `php tests/test-rwgc-wporg-build.php` — all WordPress.org build guards passed at 1.9.28 after the fold.
- `python3 tests/test-rwgc-zip-js-order.py` — passed.
- `python3 tests/test-rwgc-zip-reproducible.py` — passed. That test packages `HEAD` (still v1.9.27 until this commit), which is what the script is written to do.
- `php -d output_buffering=0 tests/AB/rwgc-ab-unbuffered-cookie.php leak` and `buffer` — both exited 0. Leak reports `headers=1 cookie_sent=0`. Buffer prints the header and `OK arm=b`.

## Remaining errors
- Plugin Check 2.2.0 (`wp plugin check`) was not run here. This environment has no WordPress, wp-cli, or database.
- The follow-up warning on `LIMIT {$limit}` in `purge_legacy_batch()` is fixed by passing `(int) $limit` as `%d`. `{$wpdb->options}` still has an ignore on the SQL line, because a table name cannot be a placeholder.

## Status
done

RG-85 folded into 1.9.28 (was #120). Not tagged. Version stays 1.9.28.

## Files changed
- `includes/class-rwgc-cache.php` — transient name is HMAC-SHA256 of `geo|{ip}` with `wp_salt( 'auth' )` (same secret and empty-salt fallback as `RWGC_AB_Tracker::rate_transient_key()`), truncated to the 172-character transient limit. Stored payload drops `ip` and any copy of that address. `get()` puts the looked-up address back on the returned array. One-off batched delete of `_transient_rwgc_geo_v…` / `_transient_timeout_rwgc_geo_v…` rows (`rwgc_geo_v{version}_{32 hex}` only) via `admin_init` and `rwgc_purge_legacy_geo_cache`.
- `includes/class-rwgc-plugin.php` — `RWGC_Cache::init()`.
- `uninstall.php` — deletes the purge flag and cursor.
- `tests/Engine/RWGC_CachePrivacyTest.php` — key is not md5(ip), changes with the site secret, stored values for IPv4 and IPv6 do not contain the address, legacy rows are deleted in batches and HMAC rows are kept.
- `CHANGELOG.md`, `readme.txt` — the privacy note is under 1.9.28, not Unreleased.
- `includes/ab/class-rwgc-ab-cache.php` — the render rate-limit key is an HMAC of the address, not `md5(ip)`. The public-source 404 gate is unchanged.

## Not changed
- Plugin version stays 1.9.28. No tag and no merge.
- `rwgc_get_visitor_data()`, `rwgc_geo_data`, `rwgc_cache_ttl`, and `RWGC_Cache::get()` / `set()` / `delete()` / `clear_all()` signatures. Callers that read `ip` from visitor data (REST for administrators, Elementor preview, popup debug) still receive the current request address. It is not read from the transient.
- A/B event rate-limit keys. The render limiter is the key that changed.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist --filter RWGC_CachePrivacyTest` — 10 tests, 85 assertions, OK.
- `vendor/bin/phpunit -c phpunit.xml.dist` — 307 tests, 22465 assertions, OK.
- CI composer scripts (rule evaluator, rules, library lookup, visibility status, GeoIP, Elementor preview, Elementor rule status, Geo Content block, A/B block, zip JS order, zip reproducible, satellite updater) — passed.

## Remaining errors
- None from the RG-85 checks. The combined suite is re-run on this branch.

## Status
done

Geo Core 1.9.27 is prepared as a pull request. Not merged and not tagged. It ships everything merged after v1.9.26: #108 (reproducible publish zip) and free A/B testing #109, #111–#117.

## Files changed
- Plugin header, `RWGC_VERSION`, readme Stable tag, block asset versions (`ab-test`, `ab-variant`, `experience-slot`, `geo-content`), the `RWGC_VERSION` fallbacks in the A/B admin, cache, and Elementor classes, the test bootstraps that define `RWGC_VERSION`, the MaxMind onboarding stable-tag check, and the WordPress.org build guard — 1.9.27.
- `CHANGELOG.md` and `readme.txt` — the Unreleased A/B notes are the 1.9.27 entry. Added the missing notes for the Gutenberg A/B block (#113), the signed `rwgc_ab` cookie (#111), and the Experiences → A/B tests list (#109); `CHANGELOG.md` also notes the reproducible zip (#108). New 1.9.27 upgrade notice. `Tested up to` unchanged (7.1).

## Not changed
- A/B behaviour, `vendor/`, workflows. `package.json` has no version field.

## Commands
- `php -l` on the changed PHP files — no syntax errors.
- `php tests/test-rwgc-wporg-build.php` — all WordPress.org build guards passed at 1.9.27.
- `python3 tests/test-rwgc-zip-js-order.py`, `python3 tests/test-rwgc-zip-reproducible.py` — passed.
- PHPUnit runs in the pull request's Geo Core tests workflow.

## Remaining errors
- None from these checks.

## Status
done

QA fix on free A/B step 7 (PR #117). Not tagged. Version stays 1.9.26. Not merged.

## Root cause
`/ab/event` registered `test` as type `string`. `assets/js/rwgc-ab.js` sends that field as a JSON number. WordPress `rest_parse_request_arg()` rejects the number with `400 rest_invalid_param` before the callback, so no view is stored. A URL goal also stays at zero because it requires `.v` from that view. Core's own 400 did not send `Cache-Control: no-store`, because those headers were set only inside the callback.

## Files changed
- `includes/class-rwgc-rest.php` — `test` is type `integer|string`, with validate and sanitize callbacks that keep a positive int. `type` stays a string. `rest_request_after_callbacks` and `rest_post_dispatch` mark every `/ab/event` result no-store, including a `WP_Error` from core.
- `includes/ab/class-rwgc-ab-tracker.php` — `rest_validate_test_param()` and `rest_sanitize_test_param()`. Shared no-store header list.
- `assets/js/rwgc-ab.js` — the body is always `{ test: Number(testId), type: String(type) }`.
- `tests/AB/RWGC_AB_TrackerTest.php` — `rest_do_request()` runs the same parameter check as `WP_REST_Request::sanitize_params()`. A JSON number and a numeric string both return 200 and increment the view. A core `rest_invalid_param` response is no-store and does not increment.
- `CHANGELOG.md` — Unreleased fix.

## Not changed
- Plugin version (1.9.26). No tag. No merge.
- Daily table schema. Option `rwgc_ab_db_version` stays `1`.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 297 tests, 22380 assertions, OK.

## Remaining errors
None from PHPUnit. CI is the remaining check.

## Status
done

Free A/B step 7: view and goal counting. Not tagged. Version stays 1.9.26. Not merged.

## Files changed
- `includes/ab/class-rwgc-ab-tracker.php` — one view and one conversion per visitor per test. The signed `rwgc_ab` cookie flags `.v` and `.c` are the dedupe. A conversion without `.v` is ignored. Click goals arrive on `POST /reactwoo-geocore/v1/ab/event`. URL goals are counted on `template_redirect` when the path matches the stored goal. `RWGC_Events::emit()` fires `ab_exposure` and `ab_conversion`. The rate-limit transient key is a hash. The address is not stored.
- `includes/ab/class-rwgc-ab-db.php` — `increment()` upserts `{prefix}rwgc_ab_daily`. `maybe_upgrade()` still creates the table with dbDelta when option `rwgc_ab_db_version` is missing. Schema version stays `1`. No new columns.
- `includes/ab/class-rwgc-ab-assignment.php` — `mark_counted()` rewrites `.v` and `.c`. The event route may update the cookie. Other REST requests still do not.
- `includes/ab/class-rwgc-ab-cache.php` — server mode also loads `assets/js/rwgc-ab.js`. The script data includes `eventEndpoint`. Wrappers gain `data-rwgc-ab-goal` for a click goal. Cache directives are unchanged.
- `includes/class-rwgc-rest.php` — public `POST /ab/event`, no nonce, response `no-store`.
- `assets/js/rwgc-ab.js` — viewport view beacon, delegated click beacon, in server mode, fragment mode, and the shortcode wrapper.
- `includes/integrations/elementor/class-rwgc-elementor-ab.php`, `includes/class-rwgc-shortcodes.php`, `includes/integrations/gutenberg/class-rwgc-gutenberg-ab.php` — the click-goal attribute is kept on the arm wrapper.
- `includes/events/class-rwgc-event.php` — `ab_exposure` and `ab_conversion` are known event types.
- `includes/class-rwgc-plugin.php` — load and init the tracker.
- `tests/AB/RWGC_AB_TrackerTest.php` — upsert, dedupe, conversion without a view, one conversion, rate limit, URL goal, and the no-address guarantee.
- `CHANGELOG.md`, `readme.txt` — Unreleased notes.

## Not changed
- Plugin version (1.9.26). No tag. No merge.
- Daily table shape. Uninstall already drops `{prefix}rwgc_ab_daily` and deletes `rwgc_ab_db_version`.
- Server-mode `private, no-store` / `DONOTCACHEPAGE` / LiteSpeed nocache, the fragment route `no-store` policy, and the per-arm LiteSpeed vary.
- Goal fields already stored on the test (`goal.type`, `goal.selector`, `goal.url`) from the block and Elementor controls. No second goal editor.

## Schema
`{prefix}rwgc_ab_daily` is unchanged: `test_id`, `variant`, `day`, `views`, `conversions`, primary key `(test_id, variant, day)`. Option `rwgc_ab_db_version` stays `1`. A missing option or a missing table runs dbDelta again. Rows hold counts only.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 295 tests, 22357 assertions, OK.
- `composer test:all` — passed. PHPUnit, rule and library scripts, GeoIP, Elementor and block scripts, zip order, zip reproducibility, and the satellite updater all passed.

## Remaining errors
None.

## Status
done

Free A/B step 6: `[rwgc_ab]` shortcode. Not tagged. Version stays 1.9.26.

## Files changed
- `includes/class-rwgc-shortcodes.php` — `[rwgc_ab]` / `[rwgc_ab_variant]`. A running test calls `rwgc_ab_render_test()`. An unknown or inactive id prints the first variant. `rwgc_ab_variant_html` reads the arm from the post that contains the shortcode and does not call `rwgc_ab_render_test()`. Nested shortcodes run through `do_shortcode`. Output is escaped with the same Geo Content allowlist as the block.
- `admin/views/ab-tests-list.php` — Copy shortcode row action.
- `includes/ab/class-rwgc-ab-admin.php` — enqueues `assets/js/rwgc-ab-admin.js`.
- `assets/js/rwgc-ab-admin.js` — copies the snippet.
- `tests/AB/RWGC_AB_ShortcodeTest.php` — parsing, assignment, unknown and inactive ids, fragment mode, copy action.
- `CHANGELOG.md`, `readme.txt` — Unreleased notes.

## Not changed
- Plugin version (1.9.26). No tag. Assignment and cache policy stay in `rwgc_ab_render_test()`.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 286 tests, 22160 assertions, OK.
- CI composer scripts (rule evaluator, rules, library lookup, visibility status, GeoIP, Elementor preview, Elementor rule status, Geo Content block, A/B block, zip JS order, zip reproducible, satellite updater) — passed.

## Status
done

Fragment render assigns an arm and sets `rwgc_ab` when `Accept` is `application/json`. Not tagged. Version stays 1.9.26.

## Files changed
- `includes/ab/class-rwgc-ab-assignment.php` — `can_write_cookie()` clears the JSON-request flag for the fragment render route only. Other REST and JSON requests still do not write the cookie.
- `tests/AB/RWGC_AB_CacheTest.php` — JSON Accept assigns and issues `rwgc_ab`; wildcard Accept still does; a non-fragment JSON/REST request does not; the response stays private and no-store.
- `CHANGELOG.md` — unreleased note for the same fix.

## Not changed
- Plugin version (1.9.26). No tag.
- `assets/js/rwgc-ab.js` still sends `Accept: application/json`.
- Render-route `Cache-Control` is still `no-store, no-cache, must-revalidate, max-age=0, private`.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 257 tests, 21948 assertions, OK.
- `composer test:all` — passed.
- Without the JSON-flag clear, `test_fragment_render_assigns_for_application_json_accept` fails (no `rwgc_ab` cookie). Wildcard Accept and the non-fragment request still pass.
- After merging `origin/main` (`f86994c`): `vendor/bin/phpunit -c phpunit.xml.dist` — 283 tests, 22115 assertions, OK. `composer test:all` passed.

## Remaining errors
None.

## Status
done

Elementor element-cache fix for classic A/B pairs. Not tagged. Version stays 1.9.26.

## Root cause
Elementor 3.24+ stores the first classic render in `_elementor_element_cache` when `elementor_element_cache_ttl` is not `disable`. Later requests echo that HTML and never run `before_render` / `after_render`, so the cookie and no-store headers are skipped. Atomic V4 and Gutenberg do not use that cache.

## Files changed
- `includes/integrations/elementor/class-rwgc-elementor-ab.php` — `elementor/element/is_dynamic_content` is true for an A/B element and any parent. A cache of frozen HTML is deleted. Every render sends `private, no-store` and prints `data-rwgc-ab-decision`.
- `tests/AB/RWGC_Elementor_ABTest.php` — dynamic content, stale cache, and a second request with the other arm.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 280 tests, 22069 assertions, OK.

## Status
done

QA fix for the Elementor A/B control. Not tagged. Version stays 1.9.26.

## Files changed
- `includes/integrations/elementor/class-rwgc-elementor-ab.php` — public pages stay on the frontend unless the visitor can edit and Elementor reports the editor, a real preview query, or an admin/REST editor request. Atomic preview prints a badge.
- `includes/class-rwgc-settings.php` — install does not store `ab_cache_mode`. Reading it still defaults to server.
- `tests/AB/RWGC_Elementor_ABTest.php` — logged-out classic render with V4 experiments on, and the install default.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 277 tests, 22051 assertions, OK.

## Status
done

Elementor A/B control (step 5). Not tagged. Version stays 1.9.26.

## Files changed
- `includes/integrations/elementor/class-rwgc-elementor-ab.php` — Advanced-tab section (Off, Variant A, Variant B, test, goal). Sibling pairs sync on `elementor/editor/after_save`. Front end prints one arm. `rwgc_ab_variant_html` returns the Elementor arm and does not call `rwgc_ab_render_test()`.
- `includes/integrations/elementor/class-rwgc-elementor-atomic-geo.php` — Atomic V4 sibling section and props, skipped when that API is missing.
- `includes/integrations/class-rwgc-integrations-loader.php` — load and init. Inactive Elementor does not fatal.
- `tests/AB/RWGC_Elementor_ABTest.php` — pairing, nested pairs, and which element is rendered.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 272 tests, 22023 assertions, OK.

## Not changed
- Plugin version (1.9.26). No tag. No release.

## Status
done

Fragment render route now returns the Gutenberg arm. Not tagged. Version stays 1.9.26.

## Files changed
- `includes/integrations/gutenberg/class-rwgc-gutenberg-ab.php` — `rwgc_ab_variant_html` renders the matching variant's inner blocks and does not call `rwgc_ab_render_test()`. Auto excerpts use variant A only.
- `tests/AB/RWGC_Gutenberg_ABTest.php` — render route arms A and B, unknown test still 404, excerpt excludes B.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 254 tests, 21902 assertions, OK.

## D2
Core `get_the_excerpt` uses arm A. Rank Math still reads raw `post_content`, so both arms can appear in OG/JSON-LD. No Rank Math code.

## Status
done

Gutenberg A/B block (PR 4). Not tagged. Version stays 1.9.26.

## Files changed
- `blocks/ab-test/`, `blocks/ab-variant/` — locked two-variant block. `save()` returns InnerBlocks content only.
- `includes/integrations/gutenberg/class-rwgc-gutenberg-ab.php` — `render_block` calls `rwgc_ab_render_test()`; `save_post` creates one test per instance and is clone-safe.
- `tests/AB/RWGC_Gutenberg_ABTest.php`, `tests/test-rwgc-ab-block.js` — render, sync, clone, and the editor contract.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 252 tests, 21873 assertions, OK.
- `node tests/test-rwgc-ab-block.js` — OK. Plain Node script, same setup as the Geo Content block. No Jest.

## Not changed
- Plugin version (1.9.26). No tag.

## Status
done

QA fixes on free A/B cache-safe rendering (PR 3, #112). Not tagged. Version stays 1.9.26.

## Files changed
- `includes/ab/class-rwgc-ab-assignment.php` — `rwgc_ab` is set only when a test is rendered, not on `send_headers` for every public page.
- `includes/ab/class-rwgc-ab-cache.php` — positive-integer test ids return 400; rate limit uses `wp_cache_incr` when a persistent object cache exists, otherwise a transient. `Cache-Control` is sent only while headers are open.
- `includes/class-rwgc-rest.php` — render route validates `test` before absint.
- `tests/AB/RWGC_AB_AssignmentTest.php`, `tests/AB/RWGC_AB_CacheTest.php` — a page with no rendered test sends no cookie and stays cacheable.
- `CHANGELOG.md`, `readme.txt` — the header timing and the transient race.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 240 tests, 21784 assertions, OK.

## Status
done

Free A/B cache-safe rendering (PR 3). Not tagged. Version stays 1.9.26.

## Files changed
- `includes/ab/class-rwgc-ab-cache.php` — Server and Fragment modes. `rwgc_ab_render_test()` is what a renderer calls. Server mode bypasses shared caches, and LiteSpeed varies on the verified arm. Fragment mode prints A and enqueues `assets/js/rwgc-ab.js`.
- `includes/ab/class-rwgc-ab-assignment.php` — the fragment render route may set `rwgc_ab`. Other REST requests still do not.
- `includes/integrations/class-rwgc-cache-compat.php` — `rwgc_ab_{id}_{arm}` vary groups from the verified arm, via `litespeed_vary_add` and `litespeed_vary`.
- `includes/class-rwgc-rest.php` — `GET /reactwoo-geocore/v1/ab/render?test=`, no-store, 40/minute per IP.
- `includes/class-rwgc-settings.php`, `admin/views/settings-page.php` — Settings → Detection, A/B cache, default Server.
- `includes/class-rwgc-plugin.php` — load and init.
- `tests/AB/RWGC_AB_CacheTest.php`, `tests/Integrations/RWGCCacheCompatTest.php` — policy, placeholder, vary group, rate limit.
- `CHANGELOG.md`, `readme.txt` — Unreleased notes.

## Not changed
- Plugin version. No block, Elementor, or shortcode rendering (PRs 4–6). No view counting (PR 7).
- The raw `rwgc_ab` cookie is not a LiteSpeed vary cookie.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 236 tests, 21701 assertions, OK.
- `composer test:geoip-ip`, `composer test:wporg-build`, `composer test:zip-js-order`, `composer test:zip-reproducible` — passed.
- PHPCS is not configured in this repo.

## Status
done

Free A/B visitor assignment (PR 2). Not tagged. Version stays 1.9.26.

## Files changed
- `includes/ab/class-rwgc-ab-assignment.php` — HMAC-signed `rwgc_ab` cookie, 50/50 via `RWGC_Decision_Experiment_Assigner::bucket()`, bot and preview skips, `rwgc_ab_can_track` consent veto. Written on `send_headers`.
- `includes/class-rwgc-plugin.php` — require and init on the front end.
- `tests/AB/RWGC_AB_AssignmentTest.php` — distribution, tamper reset, bot skip, consent, REST, and AJAX.

## Not changed
- Plugin version, readme, changelog, and release workflows.
- No rendering, cache vary, or counting. That is PR 3 and PR 7.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 213 tests, 21543 assertions, OK.

## Status
done

QA fix on the free A/B store branch. Not tagged. Version stays 1.9.26.

## Files changed
- `includes/ab/class-rwgc-ab-tests.php` — `write_config()` passes `wp_slash( $json )` into `update_post_meta()`. `delete()` also removes that test's `rwgc_ab_daily` rows.
- `includes/ab/class-rwgc-ab-db.php` — `delete_for_test()`.
- `uninstall.php` — A/B cleanup runs once per site on multisite.
- `tests/bootstrap.php` — `update_post_meta` unslashes, then runs `sanitize_stored_json`, matching core. `wp_unslash` / `wp_slash` strip and add slashes.
- `tests/AB/RWGC_AB_StoreTest.php` — round trip for quotes, `café`, and backslashes; daily-row delete.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 200 tests, 1452 assertions, OK.

## Not changed
- Plugin version. No front-end render, cookie, or counting.

## Status
done

Free A/B test store for PR 1. Not tagged. Version stays 1.9.26.

## Files changed
- `includes/ab/class-rwgc-ab-tests.php` — non-public `rwgc_ab_test` CPT and repository. `_rwgc_ab` parses with `RWGC_Contract_Experiment::from_array()`.
- `includes/ab/class-rwgc-ab-db.php` — `{prefix}rwgc_ab_daily` via dbDelta, option `rwgc_ab_db_version`.
- `includes/ab/class-rwgc-ab-admin.php`, `admin/views/ab-tests-list.php` — Experiences list. End and delete use a nonce and `manage_options`.
- `includes/class-rwgc-plugin.php`, `includes/class-rwgc-admin-route-registry.php`, `includes/class-rwgc-admin-experiences-nav.php`, `includes/class-rwgc-admin-section-hubs.php` — load, init, and shell route.
- `uninstall.php` — drops only the Core daily table and deletes `rwgc_ab_test` posts.
- `tests/AB/RWGC_AB_StoreTest.php`, `tests/bootstrap.php` — repository round trip, contract parse, table creation.

## Not changed
- Plugin version, readme, and changelog. The WordPress.org guard still requires 1.9.26.
- No front-end render, cookie, counting, or results.
- No licence, cap, or upsell check in `includes/ab`.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 198 tests, 1433 assertions, OK.
- `php tests/test-rwgc-wporg-build.php` — passed. Stable tag and `RWGC_VERSION` stay 1.9.26.
- `python3 scripts/package_zip.py --target wporg` — `_assert_wporg_zip` passed. A/B classes are in the zip.

## Remaining errors
- None from these checks.

## Status
done

Publish ReactWoo Geo Core Update packages the git tree with `scripts/package_zip.py`. It no longer runs Composer before the zip. Not merged and not tagged.

## Root cause
Tag v1.9.26 already called `python scripts/package_zip.py`. The uploaded zip still differed from a local `package_zip.py` of tree `228734a` because the job ran `composer install --no-dev` first. That rewrites committed `vendor/composer` files, including the checkout SHA stored in `installed.php`, so the bytes are no longer the git tree. CPython 3.12 and 3.15 produce the same zip when the tree is unchanged.

## Files changed
- `.github/workflows/publish-update.yml` — drop Composer, pin Python 3.12, call `package_zip.py`, then require a second run to share the SHA-256. Artifact keys stay `plugins/reactwoo-geocore/{version}/reactwoo-geocore.zip` and `plugins/reactwoo-geocore/latest/reactwoo-geocore.zip`.
- `.github/workflows/deploy-wordpress-org.yml` — same for `package_zip.py --target wporg`.
- `.github/workflows/test.yml`, `composer.json`, `tests/test-rwgc-zip-reproducible.py` — CI checks the workflow contract and two identical zips of `HEAD`.

## Not changed
- `scripts/package_zip.py` fixed timestamps, permissions, and entry order. Plugin version was not bumped.

## Sibling repos
Commerce and Optimise already call `package_zip.py` and do not run Composer. Their `write_ordered_zip` still uses `ZipFile.write`, which stores checkout mtimes. Geo AI and GeoElementor do the same. `reactwoo-geocore-pro` is not in the reactwoo org visible from this checkout. Those repos were not edited.

## Commands
- `python3 tests/test-rwgc-zip-reproducible.py` on tree `228734a` — two runs matched. SHA-256 `7d5896c8e1fc5dc195c6eba873e7374a90bfda6e70f461ad8ceab8f9c9fa1630`.
- Working tree with the new Composer script — two `CI=true` runs matched. SHA-256 `464702af5742691b72d1170fc34f35052a5081c1227018adf4bf24d2ae72ec2e`.
- `composer test:all` — passed. PHPUnit 191 tests, 1326 assertions. Zip reproducibility checks passed.

## Remaining errors
- None from these checks.

## Status
done

Dashboard QA fixes are on the 1.9.26 branch. Not merged and not tagged.

## Root cause
The MaxMind setup notice runs on `admin_notices`, which WordPress fires in `admin-header.php` before `index.php` prints `#dashboard-widgets-wrap`. The check called `db_is_usable()` with no path, and that calls `get_db_path()`, which can copy a legacy database and write settings while the admin header is still open. A failure there stops the Dashboard body for an admin who has not dismissed the notice, whether or not the canonical GeoLite2 file is present. The notice also looked only at `WP_Screen::$base`, and it lacked the `rwgc-notice` class, so the Geo shell rule that hides `#wpbody-content > .notice` would hide it if the shell were active. `index.php` is now excluded from hub detection so the shell does not wrap the WordPress Dashboard.

## Files changed
- `includes/class-rwgc-admin.php` — notice uses `$pagenow` `index.php` / `plugins.php`, one complete HTML fragment, class `rwgc-notice`.
- `includes/class-rwgc-maxmind.php` — `has_usable_database()` does not copy or save during the notice.
- `includes/class-rwgc-admin-platform.php` — WordPress Dashboard is not a Geo hub screen.
- `includes/class-rwgc-settings.php` — do not append `(CODE)` when the name already ends with it.
- `admin/js/rwgc-visibility-rule-preview.js` — the only JavaScript syntax error in the tree. It loads on the visibility-rule editor, not on every admin page. `rwgc-admin-menu.js` and the notice script parse. No Geo Core inline script prints raw JSON on every admin page.
- `scripts/package_zip.py` — fixed ZipInfo time (`SOURCE_DATE_EPOCH` or 1980-01-01), Unix creator, mode 0644.

## Not changed
- Plugin version 1.9.26. Not tagged.

## Commands
- `composer test:all` — passed. PHPUnit 191 tests, 1326 assertions. Zip-order checks passed, including two identical SHA-256s.
- Two `python3 scripts/package_zip.py` runs matched. SHA-256 `7d5896c8e1fc5dc195c6eba873e7374a90bfda6e70f461ad8ceab8f9c9fa1630`. Entry 1 is the plugin file, entry 2 is `readme.txt`, no `.js` on entries 1, 2, 4, or 11–24. WordPress.org upload pre-check: 44 checks, 0 failed.

## Remaining errors
- None from these checks.

## Status
done

Geo Core 1.9.26 is prepared as a pull request. Not merged and not tagged. `package.json` has no version field.

## Files changed
- Plugin header, `RWGC_VERSION`, readme Stable tag, changelog, upgrade notice, block asset versions, the MaxMind onboarding stable-tag check, and the WordPress.org build guard — 1.9.26.
- `CHANGELOG.md` and `readme.txt` — the Unreleased MaxMind setup notes are the 1.9.26 entry. The upgrade notice summarizes the GeoLite2 account steps and the dismissible fallback-country notice.

## Not changed
- MaxMind download behaviour, notice screens, and `vendor/`.

## Commands
- `php -l` on the changed PHP files — no syntax errors.
- `composer test:all` — passed. PHPUnit 189 tests, 1311 assertions. WordPress.org build guard reports 1.9.26. Zip order and satellite updater checks passed.
- `python3 scripts/package_zip.py` — `reactwoo-geocore-1.9.26.zip`. Entry 1 is `reactwoo-geocore.php`, entry 2 is `readme.txt`, and no `.js` file is at entries 1, 2, 4, or 11–24. SHA-256 `f302c06011e98604d70a70f836fe7c816610c9a6792e4783e0253d20fef82652`.
- `python3 scripts/package_zip.py --target wporg` — `reactwoo-geocore-wporg.zip`. Same entry order. Upload pre-check: 44 checks, 0 failed. Stable tag 1.9.26. SHA-256 `045e991e01d303b3f4efcfda4c4524be3e7cb8e4950667fe5c6f8eb3f9f5ff1c`.

## Remaining errors
- None from these checks.

## Status
done

MaxMind setup steps now use the existing numbered step list and wizard badges. The Dashboard and Plugins notice uses standard WordPress buttons. Version stays 1.9.25. Not tagged.

## Files changed
- `includes/class-rwgc-admin-ui.php` — `render_numbered_steps()` reuses platform step rows and wizard number badges.
- `admin/views/integrations-maxmind-page.php` and `admin/views/getting-started.php` — how-to lists use that renderer inside the existing cards.
- `admin/css/rwgc-suite.css` — lets those existing classes sit in a card without extra list indent, and keeps the badge from shrinking.
- `includes/class-rwgc-admin.php` — wizard badge stylesheet also loads on the MaxMind screen. The Dashboard/Plugins notice uses `button` and `button-primary`.
- `readme.txt`, `CHANGELOG.md`, `tests/Engine/RWGC_MaxMindOnboardingTest.php`.

## Not changed
- Plugin version, download behaviour, and the notice screens (still Dashboard and Plugins only, no Geo Core stylesheet there).

## Commands
- `vendor/bin/phpunit --filter RWGC_MaxMind` — 68 tests passed.
- Plugin Check 2.1.0, new and update, low severity — 0 errors, 4 existing PostNotIn warnings.
- Local screenshots at 1440 and 390. `debug.log` gained no new PHP notices.

## Remaining errors
- None from these checks.

## Status
done

MaxMind onboarding copy now matches the real download schedule. Version stays 1.9.25. Not tagged.

## Files changed
- `admin/views/integrations-maxmind-page.php` — numbered free-key steps, Account ID help, license-key link.
- `admin/views/getting-started.php` and `includes/class-rwgc-module-registry.php` — short steps on wizard step 2, fallback country named.
- `includes/class-rwgc-admin.php` and `admin/js/rwgc-maxmind-db-notice.js` — missing-database warning names the fallback country; one dismissible Dashboard/Plugins notice.
- `admin/views/dashboard-page.php` — MaxMind checklist step is complete when a key is saved or a usable database exists.
- `includes/class-rwgc-settings.php`, `includes/class-rwgc-maxmind.php` — fallback label and verified MaxMind URLs.
- `readme.txt`, `CHANGELOG.md`, `README.md` — installation, FAQ, and external-services schedule. Unreleased heading only.
- `tests/Engine/RWGC_MaxMindOnboardingTest.php` — source checks for the new copy.

## Not changed
- Plugin version, stable tag, download behaviour, and Pro code.

## Commands
- `composer test:all` — passed.
- `python3 scripts/package_zip.py --target wporg` — zip has no `.c`/`.h`/`.m4`/`.w32` or `dev-bin`/`release.sh`.
- Plugin Check 2.1.0, mode new and update, low severity included — 0 errors, 4 existing `PostNotIn_exclude` warnings.
- Local WordPress 7.1.4 screenshots of the wizard, MaxMind screen, notices, and both checklist states. `debug.log` had no Geo Core notices.

## Remaining errors
- None from these checks.

## Status
done

Failed-login flags now store an `expires_at` of `time() + 900` and use that same 900-second transient TTL. Offer flags use 3600 seconds. `RWGC_Platform_Client::get_access_token()` does not call `/api/v5/auth/login` unless the update path passes `$allow_remote_login`. Version stays 1.9.25.

## Files changed
- `includes/class-rwgc-platform-client.php` — 900-second failed-login cache; no remote login from AI or other non-update callers.
- `includes/class-rwgc-satellite-updater.php` — failed-login and offer caches record `expires_at` in seconds.
- `tests/test-rwgc-satellite-updater.php` — TTL is 900 and 3600, and a non-update `request()` does not log in.

## Not changed
- Plugin version, readme stable tag, changelog.

## Commands
- `php tests/test-rwgc-satellite-updater.php` — passed.
- `php tests/test-rwgc-wporg-build.php` — passed. Stable tag and `RWGC_VERSION` stay 1.9.25.

## Remaining errors
- None from these tests.

## Status
done

Geo Core 1.9.25 is on PR #104 for QA. The branch already contained main `7564839` (1.9.24). Not merged and not tagged.

## Files changed
- Plugin header, `RWGC_VERSION`, readme Stable tag, changelog, upgrade notice, block asset versions, and the WordPress.org build guard — 1.9.25.

## Not changed
- Update and zip behaviour from the previous commit on this branch.

## Commands
- `php /tmp/composer.phar test:all` — passed. PHPUnit 182 tests, 1269 assertions. WordPress.org build guard reports 1.9.25. Zip order and satellite updater checks passed.

## Remaining errors
- None from these tests.

## Status
done

Release zips no longer put a `.js` file on the ClamAV Foxhole entries, and the plugins screen no longer stores a ten-minute R2 URL or blocks on login plus an update check every time `update_plugins` is saved. Versions were not bumped. Not tagged and not merged.

## Files changed
- `scripts/package_zip.py` — write `reactwoo-geocore.php` and `readme.txt`, then other non-JS files, then `.js`, in a stable order. Both targets refuse a zip that matches `Sanesecurity.Foxhole.JS_Zip_1`, `_2`, `_4`, or `_11`–`_24`.
- `tests/test-rwgc-zip-js-order.py` — applies those rules to synthetic zips and to the reactwoo and wporg trees.
- `includes/class-rwgc-satellite-updater.php` — placeholder package, fresh signed URL in `upgrader_pre_download`, one-hour offer cache, 15-minute failed-login cache, skip when a save only changes `last_checked`. Check timeout 8s, install check 10s, login 10s.
- `includes/class-rwgc-platform-client.php` — `get_access_token()` accepts a timeout. The default remains 30s.
- `tests/test-rwgc-satellite-updater.php` — covers the placeholder, caches, timeouts, and install-time URL.
- `composer.json`, `.github/workflows/test.yml` — run the new checks on pull requests.

## Not changed
- Plugin version, readme stable tag, and changelog.
- WordPress.org distribution constant, `.distignore`, and the updater stub. The wporg zip still drops `includes/class-rwgc-satellite-updater.php`.
- AI and other platform calls still use the 30s login timeout and the 45s API timeout.

## Commands
- `python3 tests/test-rwgc-zip-js-order.py` — passed, including both built zips and the wporg guard.
- `php tests/test-rwgc-satellite-updater.php` — passed.
- `php tests/test-rwgc-wporg-build.php` — all guards passed.
- `python3 tests/test-rwgc-wporg-zip-guard.py` — passed.

## Remaining errors
- None from these tests.

## Status
needs-review

Geo Core 1.9.24 is on PR #103 (`cursor/critical-bug-investigation-001c`), ready for review. Not merged, not tagged, and not published.

An IPv4 peer reported as `::ffff:a.b.c.d` matches an IPv4 trusted proxy, Cloudflare range, or QUIC.cloud edge. `REMOTE_ADDR`, forwarding headers, and CIDR checks use the embedded IPv4 address. An RFC 7239 node `for="[::ffff:a.b.c.d]:port"` is read, and a trusted range written as `::ffff:a.b.c.0/120` matches. A private peer in that form shows the admin notice and names the IPv4 address to add under Trusted proxies. A direct public visitor in that form still ignores client forwarding headers.

## Files changed
- `includes/class-rwgc-geoip.php` — unwrap `::ffff:0:0/96` before public, CIDR, and equality checks; strip a bracketed port before that unwrap; convert a mapped CIDR whose prefix is 96–128 into the IPv4 range.
- `tests/test-rwgc-geoip-ip.php` — mapped peers, port-bearing Forwarded nodes, mapped CIDRs, and the private-peer admin notice.
- Plugin header, `RWGC_VERSION`, readme Stable tag, changelog, upgrade notice, block asset versions, and the WordPress.org build guard — 1.9.24.

## Not changed
- Header order. Untrusted peers still ignore every forwarding header. QUIC.cloud stays opt-in. `rwgc_visitor_ip` still runs last.
- `::ffff:0:a.b.c.d` (IPv4-translated) is not treated as the embedded IPv4 address.
- No tag, no merge, no WordPress.org deploy.

## Commands
- `php tests/test-rwgc-geoip-ip.php` — all assertions passed.
- `php tests/test-rwgc-wporg-build.php` — all guards passed. Stable tag and `RWGC_VERSION` are 1.9.24.
- `python3 tests/test-rwgc-wporg-zip-guard.py` — passed.
- `python3 tests/test-rwgc-wporg-upload-precheck.py` — 9 checks, 0 failed (zip not built).
- `php /tmp/phpunit-9.6.phar -c phpunit.xml.dist --stderr` — OK (182 tests, 1269 assertions).
- CLI and JS regressions from `.github/workflows/test.yml` — exit 0.

## Remaining errors
- None from these tests.

## Status
needs-review

IPv4-mapped peers (`::ffff:a.b.c.d`) now match an IPv4 trusted proxy, Cloudflare range, or QUIC.cloud edge. PHP 8.3 treats that form as public, so the private-peer warning never appeared and forwarding headers were ignored. Country, prices, and payment methods followed the proxy instead of the visitor.

## Files changed
- `includes/class-rwgc-geoip.php` — unwrap `::ffff:0:0/96` before public, CIDR, and equality checks, and return the embedded IPv4 address.
- `tests/test-rwgc-geoip-ip.php` — mapped Cloudflare, trusted-proxy, loopback, and QUIC.cloud cases.

## Not changed
- Header order, opt-in Cloudflare and QUIC.cloud, and the rightmost-public-hop walk. No version bump.

## Commands
- `php tests/test-rwgc-geoip-ip.php` — all assertions passed.

## Remaining errors
- None from this test.

## Status
needs-review

Geo Core 1.9.23 is ready for review on PR #102 (`cursor/critical-bug-investigation-d1b6`). The branch was already one commit ahead of `origin/main` (`9f185d5`), so it was not rebased. Not merged and not tagged.

A present `X-Real-IP`, `True-Client-IP`, or Cloudflare `CF-Connecting-IP` now blocks a client `Forwarded` or `X-Forwarded` header even when that proxy header is not a single public address. Previously a comma list, a private address, or the proxy's own address fell through and the client header was used. RFC 7239 `for=` values that include parameters still resolve when they are the only forwarding header.

## Files changed
- `includes/class-rwgc-geoip.php` — presence guard before `Forwarded` / `X-Forwarded`, and RFC 7239 `for=` parsing.
- `tests/test-rwgc-geoip-ip.php` — spoof attempts for each header, the trusted-proxy path, Cloudflare opt-in and legacy trust, and a direct visitor.
- Plugin header, `RWGC_VERSION`, readme Stable tag, changelog, upgrade notice, block asset versions, and the WordPress.org build guard — 1.9.23.

## Not changed
- `X-Forwarded-For` is still walked from the right before `X-Real-IP`. Untrusted peers, including a plain public visitor and a private address that is not listed as a proxy, still ignore every forwarding header. QUIC.cloud stays an opt-in checkbox. `rwgc_visitor_ip` still runs last.
- No tag, no merge, no WordPress.org deploy.

## Commands
- `php tests/test-rwgc-geoip-ip.php` — all assertions passed.
- `php tests/test-rwgc-wporg-build.php` — all guards passed. Stable tag and `RWGC_VERSION` are 1.9.23.
- `python3 tests/test-rwgc-wporg-zip-guard.py` — passed.
- `python3 tests/test-rwgc-wporg-upload-precheck.py` — 9 checks, 0 failed (zip not built).
- `php /tmp/phpunit-9.6.phar -c phpunit.xml.dist --stderr` — OK (182 tests, 1269 assertions).
- CLI and JS regressions from `.github/workflows/test.yml` — exit 0.

## Remaining errors
- None from these tests.

## Status
needs-review

Geo Core 1.9.22 stops a logged-out visitor from choosing a country with `X-Forwarded-For` (or `X-Real-IP`, `True-Client-IP`, `CF-Connecting-IP`, `CF-IPCountry`) unless `REMOTE_ADDR` is a trusted proxy. Draft PR only. Not merged, not tagged.

## Files changed
- `includes/class-rwgc-geoip.php` — trust decision, right-hand `X-Forwarded-For` walk, bundled Cloudflare ranges (`rwgc_cloudflare_ip_cidrs`), `rwgc_is_trusted_proxy`, CF-IPCountry, legacy Cloudflare mode, admin notices.
- `includes/class-rwgc-settings.php` — `behind_cloudflare` and `trusted_proxies`. A partial save does not invent an explicit Cloudflare off, so upgrades keep legacy trust until Settings is saved.
- `admin/views/settings-page.php` — Behind Cloudflare and Trusted proxies.
- `admin/css/admin.css` — settings form stacks at 782px.
- `tests/test-rwgc-geoip-ip.php` — spoofed headers, trusted proxy, Cloudflare ranges.
- Version 1.9.22 in the plugin header, `RWGC_VERSION`, readme, changelog, block assets, and the WordPress.org build guard.

## Not changed
- No tag, no merge, no WordPress.org deploy. QUIC.cloud stays an opt-in checkbox. `rwgc_visitor_ip` still runs last.

## Commands
- `php tests/test-rwgc-geoip-ip.php` — all assertions passed.
- `php tests/test-rwgc-wporg-build.php` — all guards passed. Stable tag and `RWGC_VERSION` are 1.9.22.
- No wp-admin browser pass: this environment has no WordPress site. Mobile layout is the 782px settings-form rules.

## Remaining errors
- None from the GeoIP IP tests.

## Status
needs-review

Geo Core 1.9.21 is the first WordPress.org directory release. Header Version, `RWGC_VERSION`, readme Stable tag, and block asset versions are 1.9.21. Not merged, not tagged, and the WordPress.org deploy workflow was not run.

## Files changed
- `reactwoo-geocore.php` — Version and `RWGC_VERSION` 1.9.21.
- `readme.txt` — Stable tag, changelog, and upgrade notice. Tested up to stays 7.1 (current WordPress major; latest release is 7.1.3). Requires PHP stays 8.1, matching the header.
- `CHANGELOG.md` — 1.9.21 entry. The only commit on main since `v1.9.20` is the WordPress.org SVN deploy workflow (`3142f45`).
- `blocks/geo-content/index.asset.php` and `blocks/experience-slot/editor.asset.php` — script versions 1.9.21.
- `tests/test-rwgc-wporg-build.php` — version assertions 1.9.21.

## Not changed
- `composer.json` and `package.json` have no version field.
- `.github/workflows/deploy-wordpress-org.yml` and `publish-update.yml`.
- No tag, no GitHub Release, no deploy workflow run.

## Commands
- `python3 scripts/package_zip.py --target wporg` — `reactwoo-geocore-wporg.zip`.
- Zip scan: no `dev-bin/` or `release.sh`, no `.c`/`.h`/`.m4`/`.w32`, no `class-rwgc-routing.php`, `class-rwgc-page-version-routing.php`, or `class-rwgc-variant-manager.php`, no `icon-128`/`icon-256`. Header Version, `RWGC_VERSION`, and Stable tag are 1.9.21. Plugin URI `https://reactwoo.com/geo-core/` differs from Author URI `https://reactwoo.com/`. `RWGC_DISTRIBUTION` inside the zip is `wporg`.
- sha256 `f77b43f3ab6f2ad326b4462cc5f7f5c7f3232b2ed77b4ad432c9b662e34dd3b2`, 707561 bytes, 347 entries.
- `python3 tests/test-rwgc-wporg-zip-guard.py` — passed.
- `python3 tests/test-rwgc-wporg-upload-precheck.py --require-zip` — 44 checks, 0 failed. Known WARN: `textdomain_mismatch`.
- `php tests/test-rwgc-wporg-build.php` — all guards passed.
- Plugin Check 2.1.0 on WordPress 7.1.3, slug `reactwoo-geocore`, low-severity included: 0 errors, 4 warnings, all `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude` (`visibility-rules-edit.php:193`, `class-rwgc-shortcodes.php:89`, `class-rwgc-visibility-rule-editor-presenter.php:91` and `:109`).

## Remaining errors
- None. The 4 PostNotIn warnings match the baseline.

## Status
needs-review

Draft only. Geo Core 1.9.20 makes a rejected MaxMind upload or download redirect with `settings-updated=true`, so the admin error notice renders. A MaxMind 401 hint shows at most the last four characters of the saved license key. Not merged and not tagged.

## Files changed
- `includes/class-rwgc-admin.php` — upload and download failure redirects go through `redirect_maxmind_with_notice()`. Success still uses that same notice redirect.
- `includes/class-rwgc-maxmind.php` — `license_rejection_hint()` replaces the first-six-character 401 hint.
- Tests for the hint and the redirect source.
- Plugin header, `RWGC_VERSION`, readme stable tag, changelog, and the wporg build guard — 1.9.20.

## Not changed
- The saved license key itself, the on-screen mask of the credentials field, and the persistent "Last MaxMind download failed" box.
- No tag and no merge.

## Commands
- Source assertions for the redirect helper and the 401 hint were checked against the edited files. PHP is not installed in this environment, so PHPUnit runs in CI.

## Remaining errors
- None from this change.

## Status
done

Bundled `composer/ca-bundle` is 1.6.0. geoip2 stays v3.4.0. Plugin version is 1.9.19. Not merged and not tagged.

## Files changed
- `composer.lock` and `vendor/composer/ca-bundle/` — 1.5.14 to 1.6.0, plus the Composer metadata that records that package.
- Plugin header, `RWGC_VERSION`, readme stable tag, changelog, and the wporg build guard — 1.9.19.

## Not changed
- Other locked dependencies, including geoip2 v3.4.0.
- Root `composer.json` stays in the wporg zip.
- No tag and no merge.

## Commands
- `composer update composer/ca-bundle` — lock moved only ca-bundle 1.5.14 to 1.6.0.
- `composer install --no-dev --optimize-autoloader` — committed vendor stays production-only.
- `python3 scripts/package_zip.py --target wporg` — zip contains `composer.json`, `composer/ca-bundle` 1.6.0, and `geoip2/geoip2` v3.4.0. No `ext/` C files and no `dev-bin/release.sh`.

## Remaining errors
- None from this change.

## Status
done

Read-only ReactWoo ability tools now default omitted input to an object, matching `core/get-site-info`. A no-argument run was rejected as "input is not of type object" before the callback.

## Files changed
- includes/platform/class-rwgc-wp-abilities-adapter.php — `default` on list and site-context input schemas. Describe still requires `id`.
- tests/test-rwgc-platform-capabilities.php — locks those schema defaults.
- CHANGELOG.md — unreleased note.

## Not changed
- Permission checks, tool ids, capability registration, MaxMind, visitor rendering.

## Commands
- php tests/test-rwgc-platform-capabilities.php — passed (28 assertions)

## Status
done

WordPress 6.9+ Abilities bridge now exposes three read-only admin tools (reactwoo/list-capabilities, reactwoo/describe-capability, reactwoo/site-context) with show_in_rest. Capability ids are not MCP tools. Version 1.9.17, rebased onto origin/main.

## Files changed
- includes/platform/class-rwgc-wp-abilities-adapter.php — three admin tools instead of one ability per capability.
- docs/contracts/capabilities.md, tests/test-rwgc-platform-capabilities.php.

## Not changed
- Satellite capability registration. Decision Cloud. Condition and action execution.

## Commands
- php tests/test-rwgc-platform-capabilities.php — passed before rebase
- php tests/test-rwgc-elementor-ajax.php — passed before rebase

## Status
done

Merged latest main (squash of PR #94, `79a869b`) into the 1.9.16 Plugin Check branch. Both the filesystem fixes and the popup-resolver / attribution test fixes are kept. Not tagged and not uploaded.

## Files changed
- `includes/class-rwgc-settings.php` — `wp_strip_all_tags()` only.
- `includes/class-rwgc-maxmind.php` — WordPress filesystem helpers for directory checks, creation, and cleanup.
- `includes/integrations/elementor/class-rwgc-elementor-ajax.php` — phpcs ignore for the read-only Elementor action check.
- `includes/class-rwgc-rest.php` — phpcs ignore for LiteSpeed's `litespeed_control_set_nocache`.
- `tests/bootstrap.php` — stubs for those WordPress helpers.
- `tests/Engine/RWGC_MaxMindFollowupsTest.php` — missing destination directory, archive extract plus cleanup, and a stubbed download.
- `tests/Admin/RWGCTargetingAssistantUiRegressionTest.php` — popup-resolver slices from PR #94.
- `tests/Engine/RWGC_ContextAttributionTest.php` — separate processes from PR #94.
- `tests/test-rwgc-elementor-preview-bypass.php` — CLI stubs from PR #94.
- `tests/test-rwgc-geoip-ip.php` — stub `wp_strip_all_tags()` for the CLI script, which does not load the PHPUnit bootstrap.
- `.github/workflows/test.yml` — Geo Core tests run on `cursor/*` pull requests.
- Version 1.9.16 in the plugin header, `RWGC_VERSION`, readme, changelog, and the wporg build guard.

## Not changed
- `post__not_in` queries.
- Visitor-facing MaxMind, Elementor, or attribution behaviour.
- No merge of this PR, no tag, and no WordPress.org upload.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist --filter RWGC_MaxMind` — 59 tests, 221 assertions, OK (before this merge).
- `php tests/test-rwgc-wporg-build.php` — all guards passed.

## Remaining errors
- None from this change.

## Status
done

Geo Core tests on current main failed for the same reasons as the 1.9.14 PR run: popup-resolver PHPUnit checks sliced the wrong JavaScript, three helpers were looked up as `function function …`, and attribution tests called `setcookie()` after PHPUnit had already written output. The assistant behaviour and cookie classification are unchanged. No plugin file and no version bump. Squash-merged to main as `79a869b`.

## Files changed
- `tests/Admin/RWGCTargetingAssistantUiRegressionTest.php` — assert the popup hint, cancel footer, and create-error renderer in the functions that own them; stop doubling the `function` prefix.
- `tests/Engine/RWGC_ContextAttributionTest.php` — run each case in its own process so `setcookie()` happens before any output.
- `tests/test-rwgc-elementor-preview-bypass.php` — stub `absint()`, `wp_unslash()`, `sanitize_key()`, and `get_queried_object_id()` so the logged-out preview assertion can run.
- `.github/workflows/test.yml` — run the suite on every pull request, including `cursor/*`, so a green check means the tests ran.

## Not changed
- `admin/js/rwgc-targeting-assistant.js` and attribution cookie writes.
- Plugin version (still 1.9.15). No tag, no WordPress.org upload.
- Visitor-facing plugin code.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — 177 tests, 1227 assertions, OK.
- Workflow CLI scripts (`test:rwgc-rule-evaluator`, `test:rules`, `test:library-rule-lookup`, `test:visibility-rule-status`, `test:geoip-ip`, `test:elementor-preview-bypass`, `test:elementor-rule-status`, `test:geo-content-block`) — OK.

## Remaining errors
- None from this change.

## Status
needs-review

A MaxMind download no longer writes the request's cached settings back over an admin save. `RWGC_Settings::get_settings_fresh()` drops the autoloaded option cache before `record_download_success`, `record_error`, `record_manual_upload`, and `adopt_legacy_db` merge their fields. Not tagged.

## Files changed
- `includes/class-rwgc-settings.php` — re-read `rwgc_settings` after deleting the alloptions cache entry.
- `includes/class-rwgc-maxmind.php` — those four writers use the fresh read.
- `tests/Engine/RWGC_MaxMindCacheFlushTest.php` — a license key saved during the request survives the download write.
- `CHANGELOG.md` — unreleased note.

## Not changed
- The download still authenticates with the credentials loaded when the request started.
- No version bump and no tag.

## Commands
- `php phpunit-9.6.phar -c /tmp/phpunit-maxmind.xml --stderr` — 56 tests, 198 assertions, OK. The new test fails if the cache delete is removed (returns `old_key`).

## Remaining errors
- None from this change.

## Status
needs-review

Geo Core 1.9.13 extraction no longer uses an unreadable system temp directory. A failed unpack is a saved error, temporary files are removed, and the live database stays in place. The 401 text stays next to the failure time until a download succeeds. Not merged and not tagged.

## Files changed
- `includes/class-rwgc-maxmind.php` — try/catch Throwable around unpack and listing, work directory under uploads or get_temp_dir(), finally cleanup.
- `includes/class-rwgc-settings.php` — keep a download error when the body is not valid UTF-8.
- `admin/views/integrations-maxmind-page.php` — show the stored error on later loads, beside the failure time.
- `tests/Engine/RWGC_MaxMindFollowupsTest.php` — unlistable temp dir, cleanup, and persistent error message.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist --stderr` — 138 tests, 987 assertions, 7 failures in `RWGCTargetingAssistantUiRegressionTest`, 0 errors.

## Remaining errors
- None from this change. The 7 Targeting Assistant UI failures match the known baseline.

## Status
needs-review

Geo Core 1.9.13 schedules MaxMind downloads, shows the credentials-saved notice, keeps the newest database from the archive, and stops the MaxMind screen scrolling sideways on a phone. Not merged and not tagged.

## Files changed
- `includes/class-rwgc-maxmind.php` — twice-weekly cron with jitter, newest dated edition file, reader check, atomic replace, masked key, success and failure times.
- `includes/class-rwgc-plugin.php` — schedule on activation, unschedule on deactivation, register the cron hook.
- `includes/class-rwgc-admin.php` — redirect with `settings-updated`, keep a masked or empty license key, sync the schedule on save.
- `includes/class-rwgc-settings.php` — keep the new download timestamps.
- `admin/views/integrations-maxmind-page.php` — masked key, last success, last failure.
- `admin/css/admin.css` — phone layout for the MaxMind screen.
- `tests/Engine/RWGC_MaxMindFollowupsTest.php` — nine tests. Credential URL assertion updated for the edition.
- Version 1.9.13 in the plugin header, `RWGC_VERSION`, readme, changelog, block assets, and the WordPress.org build assertions.

## Not changed
- Manual MaxMind download still uses Basic auth and drops the Authorization header on the redirect.
- The seven known Targeting Assistant UI failures.
- No tag and no merge.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist --stderr` — 135 tests, 968 assertions, 7 failures in `RWGCTargetingAssistantUiRegressionTest`, 0 errors.
- `php tests/test-rwgc-wporg-build.php` — all guards passed.
- `composer install --no-dev --optimize-autoloader` then `python3 scripts/package_zip.py` — `reactwoo-geocore-1.9.13.zip`.

## Remaining errors
- None from this change. The 7 Targeting Assistant UI failures match the known baseline.

## Status
needs-review

Geo Core 1.9.12 cleans and validates MaxMind credentials, keeps them when Settings → General is saved, and explains a 401. Merged with the GeoIP2 3.4.0 update already on main.

## Files changed
- `includes/class-rwgc-maxmind.php` — strip invisible characters, reject a bad Account ID or key before HTTP, and append a plain-language 401 hint.
- `includes/class-rwgc-settings.php` — preserve MaxMind and database keys that the General form does not post, and sanitize credentials.
- `includes/class-rwgc-admin.php` — clear `db_last_error` when the saved pair changes.
- `admin/views/integrations-maxmind-page.php` — turn off autocapitalize, autocorrect, and autofill.
- `tests/Engine/RWGC_MaxMindCredentialsTest.php` — nine tests.

## Not changed
- The MaxMind download URL, Basic auth, and the manual redirect that drops the Authorization header.
- The GeoIP2 3.4.0 update and the WordPress.org zip exclusions already on main.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist --stderr` — 126 tests, 924 assertions, 7 failures in `RWGCTargetingAssistantUiRegressionTest`, 0 errors.

## Remaining errors
- None from this change. The 7 Targeting Assistant UI failures match the known baseline.

## Status
needs-review

Geo Core 1.9.12 updates GeoIP2 to 3.4.0 and keeps MaxMind C extension sources out of the WordPress.org zip. Not merged and not tagged. 1.9.10 and 1.9.11 are already tagged on main, so this is 1.9.12.

## Files changed
- `composer.json`, `composer.lock`, `vendor/` — geoip2/geoip2 v3.4.0, maxmind-db/reader v1.14.0, composer/ca-bundle 1.5.14. Production autoload only. maxmind/web-service-common v0.11.1 stays because GeoIP2 3.4 still requires it.
- `includes/class-rwgc-geoip.php` — country lookup reads GeoIP2 3 readonly `isoCode` and `name`.
- `.distignore`, `scripts/package_zip.py` — WordPress.org zip drops `vendor/maxmind-db/reader/ext/` and vendor `.c`/`.h`/`.m4`/`.w32`/`.phpt`/`.neon`/`.toml`/`mise.lock`.
- Version 1.9.12 in the plugin header, `RWGC_VERSION`, readme stable tag, changelog, upgrade notice, block asset files, and the WordPress.org build assertions.

## Not changed
- MaxMind licence-key download and the pure-PHP database reader.
- ReactWoo channel zip still includes the updater and the C extension sources.
- No tag, no merge, no WordPress.org upload.

## Commands
- `php tests/test-rwgc-wporg-build.php` — passed.
- `python3 tests/test-rwgc-wporg-zip-guard.py` — passed.
- `python3 scripts/package_zip.py --target wporg` — created `reactwoo-geocore-wporg.zip`.
- `python3 tests/test-rwgc-wporg-upload-precheck.py` — 44 checks, 0 failed.
- `python3 scripts/package_zip.py --target reactwoo` — updater and `ext/maxminddb.c` still present.
- GeoIP2 3.4 lookup against MaxMind test databases — country GB / United Kingdom, city London, ASN 1221 Telstra Pty Ltd. Plugin `lookup_ip` returned the same country.
- Plugin Check 2.1.0 on the directory zip — 0 errors, 6 warnings (nonce and VIP `exclude` queries). None are in the GeoIP2 upgrade.

## Remaining errors
- None from this change.

## Status
needs-review

Geo Core 1.9.11 lets a collapsed ReactWoo Geo admin menu item navigate on a phone, and keeps the app-shell module nav below the admin bar. Not merged and not tagged.

## Files changed
- `admin/js/rwgc-admin-menu.js` — capture-phase click and touchstart stopPropagation on the collapsed top-level item.
- `includes/class-rwgc-admin-platform.php` — enqueues that script with the `rwgc-admin-menu` handle on every admin screen while the sidebar is collapsed.
- `admin/css/rwgc-app-shell.css` — 46px offset at 600px, border-box module nav at 960px, no right margin at 782px.
- Version 1.9.11 in the plugin header, `RWGC_VERSION`, readme stable tag, changelog, upgrade notice, block asset files, and the WordPress.org build assertions.
- `tests/Admin/RWGCAdminMenuMobileTest.php` — enqueue and CSS/JS presence.

## Not changed
- Flyout `display:none` rules. No merge and no tag.

## Commands
- `php tests/test-rwgc-wporg-build.php` — passed.
- `vendor/bin/phpunit -c phpunit.xml.dist --stderr` — 117 tests, 901 assertions, 7 failures in `RWGCTargetingAssistantUiRegressionTest`, 0 errors.

## Remaining errors
- None from this change. The 7 Targeting Assistant UI failures match the known baseline.

## Status
needs-review

Version is 1.9.10 on the PR #87 branch. The iframe fix is unchanged.

## Files changed
- Plugin header, `RWGC_VERSION`, readme stable tag, changelog, upgrade notice, block asset versions, and the WordPress.org build version assertions.

## Not changed
- `rwgc_geo_content_enforce_embed_safety()` and its tests.

## Commands
- Pending: `php tests/test-rwgc-wporg-build.php`.

## Remaining errors
- None from the version bump.

## Status
needs-review

A rejected iframe opening tag no longer consumes a later `</iframe>`. Geo Content, shortcodes, slots, and Elementor popups keep a following https embed, and an HTML comment around the rejected tag still closes so the rest of the page stays visible. No version bump and no tag.

## Files changed
- `includes/functions-rwgc.php` — `rwgc_geo_content_enforce_embed_safety()` checks each `<iframe>` opening tag on its own.
- `tests/Integrations/RWGCGeoContentEscapePathsTest.php` — unclosed http iframe, and the same tag inside a comment, before a YouTube embed.

## Not changed
- Allowlist, form actions, href checks, and https embeds that are already well formed.
- Version 1.9.9 and tags.

## Commands
- `php /tmp/phpunit.phar --bootstrap tests/bootstrap.php --stderr tests/Integrations/RWGCGeoContentEscapePathsTest.php` — OK (8 tests, 91 assertions).
- `php /tmp/phpunit.phar --bootstrap tests/bootstrap.php --stderr tests/Integrations/RWGCGeoContentBlockTest.php` — OK (11 tests, 400 assertions).
- WordPress 6.7.1 `wp_kses` plus the helper: commented-out http iframe leaves the offer and the YouTube iframe; Google Maps https iframe stays.

## Remaining errors
- None from this change.

## Status
needs-review

Geo Content 1.9.9 uses one allowlist (`rwgc_geo_content_allowed_html`) for the block, the `[rwgc_if]` shortcode, Gutenberg experience slots, and Elementor slots and popups. https iframes and forms stay. Script, `on*` handlers, `srcdoc`, `javascript:` hrefs, and non-https iframes are removed. Non-https iframes are dropped entirely. Not tagged. #86 stays a draft.

## Files changed
- `includes/functions-rwgc.php` — shared allowlist, builder-attribute merge for Elementor, full removal of non-https iframes, href and srcdoc hardening.
- `includes/class-rwgc-shortcodes.php` — `[rwgc_if]` uses `rwgc_kses_geo_content_html`.
- `includes/class-rwgc-gutenberg.php` — block already used that helper.
- `includes/integrations/gutenberg/class-rwgc-gutenberg-experience-slot.php` — slot output uses the same helper.
- `includes/integrations/elementor/class-rwgc-elementor-experience-slots.php` and `class-rwgc-elementor-popups.php` — `rwgc_kses_rendered_html()` now starts from the Geo Content allowlist.
- `tests/Integrations/RWGCGeoContentEscapePathsTest.php` and `RWGCGeoContentBlockTest.php` — embed/form kept; script, onerror, javascript: hrefs, and non-https iframes removed. Hostile filter cannot add script, on* handlers, or srcdoc.
- `tests/bootstrap.php` — test filters can hook `apply_filters`.
- `tests/test-rwgc-gutenberg-experience-slot.php` — loads the helper the slot renderer calls.
- Version 1.9.9 in the plugin header, `RWGC_VERSION`, readme stable tag, changelog, upgrade notice, and block asset files.

## Not changed
- No tag. #86 stays a draft. #85 is closed as superseded, not merged.

## Commands
- `vendor/bin/phpunit --bootstrap tests/bootstrap.php --stderr` — 111 tests, 865 assertions, 7 failures in `RWGCTargetingAssistantUiRegressionTest`, 0 errors.
- `php tests/test-rwgc-wporg-build.php` — passed.
- `php tests/test-rwgc-gutenberg-experience-slot.php` — passed.
- `php tests/test-rwgc-elementor-experience-slots.php` — passed.

## Remaining errors
- None from this change. The 7 Targeting Assistant UI failures match the known baseline.

## Status
needs-review

Geo Content block output still runs through `wp_kses` with the post allowlist, and now also allows https iframes and simple forms. The allowlist filter is `rwgc_geo_content_allowed_html`. Script tags and `on*` handlers are removed after that filter. Version was not bumped and nothing was tagged. PR #85 was left open.

## Files changed
- `includes/functions-rwgc.php` — Geo Content allowlist, `wp_kses` escape, https iframe src check, and the `rwgc_geo_content_allowed_html` filter.
- `includes/class-rwgc-gutenberg.php` — Geo Content render uses that escape instead of `wp_kses_post`.
- `tests/Integrations/RWGCGeoContentBlockTest.php` — YouTube iframe and a simple form survive; script, onclick, and a `javascript:` src are stripped.

## Not changed
- Shortcodes, experience slots, and Elementor popups still use `rwgc_kses_post_html` / `rwgc_kses_rendered_html`.
- No version bump, changelog entry, or tag.
- PR #85 was not edited.

## Commands
- `vendor/bin/phpunit --bootstrap tests/bootstrap.php --stderr tests/Integrations/RWGCGeoContentBlockTest.php` — OK (11 tests, 399 assertions).
- `vendor/bin/phpunit --bootstrap tests/bootstrap.php --stderr` — 105 tests, 786 assertions, 7 failures in `RWGCTargetingAssistantUiRegressionTest`. The 9 `RWGC_ContextAttributionTest` errors did not reproduce in this run (those 9 tests passed).

## Remaining errors
- None from this change. The 7 Targeting Assistant UI failures match the known baseline.

## Status
needs-review

1.9.8 is the release for the country-only copy pass and the admin-shell view-transition fix (`admin/js/rwgc-app-shell.js` aligns the active tab instantly).

## Status
needs-review

Country-only ownership is on local branch `country-only-free`. It is not merged, tagged, pushed, or submitted. Do not merge `wporg-free-features-1.9.7`.

Geo Core evaluates country and country-group rules. Geo Core Pro 0.1.56 on local branch `advanced-targeting-ownership` registers the other resolvers only when `RWGCP_Bootstrap::is_licensed()` is true (standalone licence or Decision Cloud `cloud.personalisation`).

## Files changed
- Core free condition list and `RWGC_Rule_Evaluator::default_resolvers()` are country and country group. Premium eval methods moved to `RWGCP_Advanced_Conditions`.
- Target registry and admin provider lists default to the geo provider. Pro appends language, time, device, weather, analytics, and commerce providers when entitled.
- Platform capability bootstrap registers `geo.country` and `geo.country_group`. Pro registers the advanced capability IDs when entitled.
- Rule builder `FIELD_DEFS` is country and country group. Pro adds `extra_fields` on `rwgc_portable_targeting_editor_context`.
- Saves still keep stored advanced conditions. They do not match until Pro is entitled.

## Not changed
- Visitor context collection still fills language, device, UTM, and related snapshot fields for satellites and Decision Cloud.
- Page-version storage and Geo Optimise experience slots are unchanged.
- Text domain stays `reactwoo-geocore`. Nothing was published.

## Commands
- `php tests/test-rwgc-rule-evaluator.php` — passed
- `php tests/test-rwgc-wporg-build.php` — ownership assertions passed; four known Windows `.distignore` CRLF failures
- `php -l` on the Pro ownership files — no syntax errors

## Previous 1.9.7 note
The rejected branch `wporg-free-features-1.9.7` was pushed without a tag. Its tip exposed premium conditions as free. This pass corrects that.

## Status
done

Plugin Check warning cleanup is on local branch `wporg-plugin-check-warnings`, based on `main` at `0a63aa6` (PR #84). Version stays **1.9.6** because `v1.9.6` is not on origin. Nothing was committed, tagged, pushed, or submitted to WordPress.org.

WordPress.org zip sha256: `1e344983952c5c6032ba204247cef6fbbc0a78db582e7114606ae4d4e4e18474`

## Files changed
- Admin view variables are prefixed `rwgc_`, with aliases in the including methods.
- `rw_geo_*` helpers are now `rwgc_*`, and the old names call `_deprecated_function`.
- Product-tab hooks are `rwgc_product_tab_*`. The old `geocore_product_tab_*` hooks still fire through `do_action_deprecated`. LiteSpeed's `litespeed_vary_add` is unchanged, with a phpcs ignore.
- `assets/css/rw-components.css` loads on Geo Core admin screens and on the front only when a Geo Core block, shortcode, widget, or component render needs it.
- Removed the four unignored `error_log` / `var_export` debug lines in GeoIP and MaxMind.
- Read-only `$_GET` uses and the 13 `meta_query` lookups have justified phpcs ignores. MaxMind and wizard `$_POST` reads sit after `check_admin_referer()`.
- `scripts/package_zip.py` reads the finished zip before asserting it, so Python 3.13 can open the archive.

## Not changed
- No `post__not_in` query exists in this tree, so none was rewritten.
- PHPUnit was not run. `vendor/phpunit` does not contain `PHPUnit\TextUI\Command`.
- Plugin Check 2.1.0 was not run locally. WordPress 6.2 and current wp-admin were not activated in a browser.

## Commands
- `php tests/test-rwgc-geoip-ip.php` — passed
- `php tests/test-rwgc-components.php` — passed
- `php tests/test-rwgc-page-variant-ownership.php` — passed
- `php tests/test-rwgc-wporg-build.php` — the four known Windows `.distignore` CRLF failures only
- `python tests/test-rwgc-wporg-upload-precheck.py` — 44 checks, 0 failed
- `python scripts/package_zip.py --target wporg` — `reactwoo-geocore-wporg.zip`

## Status
done

Geo Core 1.9.6 addresses the remaining WordPress.org review items on branch `cursor/wporg-review-fixes-b7ed`. Nothing was merged, tagged, pushed to `main`, or submitted to WordPress.org.

## Files changed
- Inline script and style output now uses `wp_enqueue_*` plus `wp_add_inline_script` / `wp_add_inline_style` (visibility rule editor, collapsed admin menu, Elementor popup antiflash).
- Nonces, superglobals, and rendered HTML are sanitized or escaped. MaxMind upload uses `wp_handle_upload`.
- The directory zip includes `composer.json` and excludes `assets/icon-*.png`, `cacert.pem`, and page-version routing. Stored `page_version_url` conditions are preserved and are not offered unless Pro is active.
- Version 1.9.6 in the plugin header, `RWGC_VERSION`, readme stable tag, and changelog. Readme External services still links ReactWoo Terms and Privacy.

## Not changed
- `vendor/composer/ca-bundle` class file stays so Composer autoload remains valid. Only `res/cacert.pem` is omitted from the directory zip.
- Page-version routing classes stay out of this repo. Evaluation still returns false until Geo Core Pro loads `RWGC_Page_Version`.
- PHPUnit baseline is unchanged: 9 errors in `RWGC_ContextAttributionTest` (headers already sent) and 7 failures in `RWGCTargetingAssistantUiRegressionTest`.

## Commands
- `php tests/test-rwgc-rule-evaluator.php`, `php tests/test-rwgc-wporg-build.php`, `php tests/test-rwgc-page-variant-ownership.php`, `php tests/test-rwgc-returning-visitor.php`
- `python3 tests/test-rwgc-wporg-zip-guard.py`
- `php /tmp/phpunit.phar -c phpunit.xml.dist` → Tests: 102, Errors: 9, Failures: 7
- `python3 scripts/package_zip.py --target wporg`
- `python3 tests/test-rwgc-wporg-upload-precheck.py --require-zip` → 44 checks, 0 failed
- Plugin Check 2.1.0 on WordPress 7.1.3, slug `reactwoo-geocore` → 0 errors, 299 warnings
- Activated the built zip on WordPress 6.2 and 7.1.3. Dashboard, visibility rules, MaxMind, setup, settings, add-ons, insights, and tools returned HTTP 200 with no fatal error.

## Remaining errors
- Plugin Check warnings that remain: unprefixed view variables, nonce-recommended on read-only query args, `meta_query` slow-query notes, `error_log` debug lines, and `assets/css/rw-components.css` loaded in all contexts (`EnqueuedStylesScope`). None are errors.
- `cacert.pem` is excluded, not deleted from the git tree.

## Status
done

Geo Core 1.9.5 removes customer-facing GeoElementor cards and the install, MaxMind, and geo_rule compatibility that only existed for that plugin. Geo Core Pro 0.1.55 no longer copies a GeoElementor licence. Elementor country controls still use the stored `egp_*` keys.

## Files changed
- Add-on card, suite card, module row, brand SVG, and the target-types quick action.
- MaxMind autoload no longer looks in a GeoElementor folder. The legacy geo_rule post type is not registered.
- Pro licence migration class and the legacy rules submenu are gone.

## Not changed
- Elementor visibility settings still use `egp_*` control keys. Those are Geo Core's saved Elementor data.
- Licence-server aliases in react-license, reactwoo-api, and Decision Cloud were not changed.
- MaxMind upload still uses `move_uploaded_file`.

## Commands
- `php tests/test-rwgc-page-variant-ownership.php`
- `php -l` on the edited Core and Pro PHP files
- `php tests/test-weather-facets.php` and `php tests/test-page-route-engine.php` (Geo Core Pro)

## Remaining errors
- On this Windows checkout, `.distignore` is CRLF, so three distignore regexes in `test-rwgc-wporg-build.php` fail locally. CI checks out LF.

## Status
done

Geo Core 1.9.3 includes the 1.9.2 telemetry and Geo Content fixes plus page-version ownership. Geo Core Pro 0.1.53 turns page versions on for a standalone licence or Decision Cloud `cloud.personalisation`.

## Files changed
- Version 1.9.3 in the plugin header, `RWGC_VERSION`, readme, changelog, and the Geo Content asset file.
- Dashboard and readme no longer describe a one-page free limit or GeoElementor as the page-version product.
- `docs/architecture/PLAN.md` records that page versions are Geo Core Pro and that a Cloud personalisation grant is the same entitlement, not a second bill.
- Geo Core Pro 0.1.53: `RWGCP_VERSION`, readme Requires PHP 8.1, changelog.

## Not changed
- Routing PHP files still ship in the WordPress.org zip. The org build does not boot them.
- MaxMind upload still uses `move_uploaded_file`.
- Composer vendor dump stash and `scripts/release_commit_tag.py` were not committed.

## Commands
- `php tests/test-rwgc-page-variant-ownership.php`
- `php tests/test-rwgc-wporg-build.php`
- `php tests/test-weather-facets.php` (Geo Core Pro)

## Remaining errors
- On this Windows checkout, `.distignore` is CRLF, so three distignore regexes in `test-rwgc-wporg-build.php` fail locally. The same three failed on the released 1.9.2 tree. CI checks out LF.

## Status
done

Geo Core 1.9.2 release branch merges PR #80 (telemetry opt-out) and PR #79 (Geo Content country list on WordPress 6.2–6.4). The only merge conflict was `ai-handoff/cursor-output.md`; both sections are kept. PR #81 is not included.

## Files changed
- Version 1.9.2 in the plugin header, `RWGC_VERSION`, readme stable tag, changelog, and the Geo Content asset file.
- `tests/test-rwgc-cloud-events.php` — `'no'`, `'off'`, `false`, and `''` stay opted out.

## Not changed
- Telemetry still opts in only for `true`, `1`, or `"1"`. The country-list handle fix is unchanged from #79.
- PR #81 is not in this release.

## Status
done

Anonymous Cloud telemetry stays off when the saved opt-in is `0`. No version bump, no tag.

## Root cause
`RWGC_Cloud_Telemetry::is_opted_in()` cast `get_option()` with `(bool)`. WordPress stores the integer `0` and returns it on the next request as the string `"0"`, which is truthy. Saving the Cloud form with the box unchecked, or unchecking it later, stored `0`, then the next request treated that as consent, checked the box again, and resumed `rwgc_vid` plus event upload.

## Files changed
- `includes/cloud/class-rwgc-cloud-telemetry.php` — opt-in is only `true`, `1`, or `"1"`.
- `includes/cloud/class-rwgc-cloud-admin.php` — the checkbox uses that same reader.
- `tests/test-rwgc-cloud-events.php` — string `0`, int `0`, string `1`, int `1`, and a missing option.
- `tests/test-rwgc-wporg-build.php` — source guard against the boolean cast.
- `CHANGELOG.md` — unreleased note.

## Not changed
- The `rwgc_cloud_telemetry_allowed` filter still overrides the stored choice.
- No version bump, no tag.

## Commands
- `php tests/test-rwgc-cloud-events.php` — all assertions passed.
- `php tests/test-rwgc-wporg-build.php` — all guards passed.

## Remaining errors
- None in these tests.

## Status
done

Geo Content country options follow the editor script handle WordPress actually registered. WordPress 6.5+ still uses `rwgc-geo-content-editor` from the asset file. WordPress 6.2–6.4 registers `reactwoo-geocore-geo-content-editor-script` and previously left the country combobox empty. No version bump, no tag.

## Files changed
- `includes/class-rwgc-gutenberg.php` — read `editor_script_handles` for inline country data and portable context.
- `includes/class-rwgc-targeting-rule-builder-assets.php` — attach the rule builder to that same handle.
- `tests/Integrations/RWGCGeoContentBlockTest.php` — handle normalization and the hardcoded enqueue check.

## Not changed
- Front-end rendering, block save output, MaxMind notices, plugin version.

## Commands
- `php vendor/phpunit/phpunit/phpunit --bootstrap tests/bootstrap.php --stderr tests/Integrations/RWGCGeoContentBlockTest.php` — OK (8 tests, 25 assertions).
- `node tests/test-rwgc-geo-content-block.js` — OK.
- `php tests/test-rwgc-wporg-build.php` — OK.

## Remaining errors
- None in these checks.

## Status
done

Geo Content 1.9.1 on the same draft branch: the rule builder mounts when the inspector is shown, and Choose from library lists published rules only. Version is 1.9.1 so `index.js` is not cached as 1.9.0. No tag, no merge.

## Root cause
The mount effect depended only on `visibilityOn` and returned immediately when `rbWrapRef` was null. Gutenberg renders that inspector node through a SlotFill only while the block is selected, so after a reload the effect never ran. Toggling visibility rules changed `visibilityOn` and was the only way to start it. If the interval did start, it stopped after 40 tries (about 5 seconds).

## Files changed
- `blocks/geo-content/index.js` — mount from the inspector ref and when `isSelected` changes. No poll.
- `includes/targeting/class-rwgc-rule-registry.php` — picker rows require `publish`.
- `reactwoo-geocore.php`, `readme.txt`, `CHANGELOG.md`, `blocks/geo-content/index.asset.php` — 1.9.1.
- Tests for selection-after-load and the published-only picker.

## Not changed
- Front-end rule matching. Drafts stay in `get_rules_for_builder()` for lookup; they are omitted from the picker.
- No tag, no merge.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — Tests 109, Assertions 393, Errors 9 (`RWGC_ContextAttributionTest`), Failures 7 (`RWGCTargetingAssistantUiRegressionTest`).
- Every `composer test:*` script except `test` / `test:all` — exit 0.

## Remaining errors
- Baseline only: 9 ContextAttribution header errors, 7 Targeting Assistant UI failures.

## Status
done

Gutenberg Geo Content block: visibility-rule controls read either `advancedTargeting` or `advanced_targeting`, and the block can hold inner blocks. Existing self-closing blocks stay valid through a deprecated `save` that returns null. Server render shows or hides the inner HTML with the existing targeting gate. No version bump, no tag, no merge.

## Files changed
- `blocks/geo-content/index.js` — both config spellings; `InnerBlocks` in edit; `InnerBlocks.Content` in save; deprecated null save; stale-rule warning, replacement select, and Clear rule kept.
- `includes/targeting/class-rwgc-targeting-rule-set-schema.php` — editor context sends both spellings of the Pro flag.
- `includes/class-rwgc-gutenberg.php` — render docblock states that `$content` (inner HTML) is what gating shows or omits.
- `tests/Integrations/RWGCGeoContentBlockTest.php` — both keys, inner render, show_if hide, hide_if show.
- `tests/test-rwgc-geo-content-block.js` — key reader and editor contract.
- `composer.json`, `.github/workflows/test.yml` — `test:geo-content-block`.

## Not changed
- Version 1.9.0, changelog, front-end rule matching, Elementor bridge.
- No tag, no merge.

## Commands
- `vendor/bin/phpunit -c phpunit.xml.dist` — Tests 107, Assertions 389, Errors 9 (`RWGC_ContextAttributionTest`), Failures 7 (`RWGCTargetingAssistantUiRegressionTest`). New class: 5 tests, 15 assertions, all passing.
- Every `composer test:*` script except `test` / `test:all` — exit 0, including `test:geo-content-block` and `test:wporg-build`.

## Remaining errors
- Baseline only: 9 ContextAttribution header errors, 7 Targeting Assistant UI failures.

## Status
done

WordPress.org rejected the 1.9.0 zip before review because Plugin URI and Author URI were both `https://reactwoo.com/`. Plugin URI is now `https://reactwoo.com/geo-core/` (live page title "Geo Core - ReactWoo"). Author URI stays `https://reactwoo.com/`. Version stays 1.9.0. The plugin name and text domain are unchanged. Not tagged.

The upload handler assigns slug `reactwoo-geo-core` from Plugin Name. Text Domain `reactwoo-geocore` does not match that slug. That is a Plugin Check warning (`textdomain_mismatch`), not an upload rejection: `class-upload-handler.php` only stores `header_textdomain`, and `class-plugin-scan.php` fails the upload only when a result type is `ERROR`.

## Files changed
- `reactwoo-geocore.php` — Plugin URI.
- `.distignore`, `scripts/package_zip.py` — also reject `.tgz`, matching the upload handler's unexpected-file regex.
- `tests/test-rwgc-wporg-upload-precheck.py` — local copy of the applicable upload checks.
- `tests/test-rwgc-wporg-build.php`, `tests/test-rwgc-wporg-zip-guard.py`, `composer.json` — wire the new guard.
- `readme.txt`, `CHANGELOG.md` — 1.9.0 notes.

## Not changed
- Plugin Name, Text Domain, version 1.9.0, `publish-update.yml`.
- No tag, no merge.

## Commands
- `python3 tests/test-rwgc-wporg-upload-precheck.py --require-zip` — 0 failed. One WARN: `textdomain_mismatch`.
- `php tests/test-rwgc-wporg-build.php` and `python3 tests/test-rwgc-wporg-zip-guard.py` — passed.
- `python scripts/package_zip.py --target wporg` — `reactwoo-geocore-wporg.zip`, sha256 `47d885e11205d6ba44914ae827aefe3e673daec2897ef6edd28710e4074d1dd2`, 2,849,875 bytes, 357 files, 0 prohibited files.
- Plugin Check 2.1.0 on WordPress 7.1.3, `--mode=new --include-low-severity-errors --include-low-severity-warnings`: 0 errors, 375 warnings.
- Same install with `--slug=reactwoo-geo-core --categories=plugin_repo --exclude-checks=prefixing`: 0 errors, warnings `textdomain_mismatch` and `missing_composer_json_file`.
- Clean site `/tmp/wporg-clean` (WP_DEBUG): front `geo-smoke` 200 (United States / US, Geo Content “United Kingdom offer”) and Overview h1 “Overview” 200. No PHP notice, warning, deprecated, or fatal. No `debug.log`.

## Artifacts
- `/opt/cursor/artifacts/submission-v3/reactwoo-geocore.zip`
- `/opt/cursor/artifacts/submission-v3/plugin-check-1.9.0.txt`
- `/opt/cursor/artifacts/submission-v3/zip-manifest-1.9.0.txt`
- `/opt/cursor/artifacts/submission-v3/upload-precheck-1.9.0.txt`

## Status
done

WordPress.org rejected the 1.9.0 zip before review because `vendor/maxmind/web-service-common/dev-bin/release.sh` is an unexpected `.sh` file. The directory zip now drops `vendor/**/dev-bin/` (and other vendor docs/VCS paths), plus `.phar`, `.sh`, `.zip`, `.gz`, `.tar`, `.rar`, and `.7z` anywhere. `scripts/package_zip.py --target wporg` refuses to finish if one of those names is still in the archive. Version stays 1.9.0. Not tagged.

## Status
done

Merged `origin/main` (`c21d1de`, Geo Core 1.8.171) into `wporg-build`. Version stays 1.9.0 because main is still below 1.9.0. Not tagged. `publish-update.yml` still runs only on `v*` tags and `workflow_dispatch`.

## Merge
- Kept 1.9.0 header, `RWGC_VERSION`, Stable tag, directory description, Requires PHP 8.1, and `RWGC_DISTRIBUTION`.
- Kept main's 1.8.171 changelog (Elementor stale-rule warning) in `CHANGELOG.md` and `readme.txt`, under 1.9.0.
- Kept main's Elementor picker filter, unpublished/deleted labels, rule-status test, and `test:elementor-rule-status`.
- Kept the directory MaxMind notice and Geo Content editor-script fixes.
- `composer.json` has PHP `>=8.1` and both `test:wporg-build` and `test:elementor-rule-status`.

## Checks after the merge
- `php -l` on PHP files that differ from either parent: no syntax errors.
- `php tests/test-rwgc-wporg-build.php`: passed.
- `node tests/test-rwgc-elementor-rule-status.js`: passed.
- `node tests/test-rwgc-country-hydrate.js`: passed.
- PHPUnit: 102 tests, 374 assertions, 9 errors, 7 failures. Same 9 errors and 7 failures as main.
- Plugin Check 2.1.0 on the rebuilt WordPress.org zip, WordPress 7.1.3: 0 errors, 375 warnings.

Previous directory notes follow.

## Status
done

Directory bugfixes on PR #74, still untagged. `publish-update.yml` untouched.

## This pass

- MaxMind admin warning now uses `RWGC_MaxMind::admin_notice_code()`. A usable `.mmdb` with no license key does not raise the license-key warning. The global warning is only `no_database` (nothing usable and no key) or `missing_file` (key saved, file missing). A stale database that also has a key still shows the existing info notice. The automatic-update hint stays on the MaxMind screen and on the Overview setup step.
- Geo Content `editorScript` is `file:./index.js`. `blocks/geo-content/index.asset.php` keeps the handle `rwgc-geo-content-editor`. Country options are injected after WordPress enqueues that script.
- Verified on WordPress 7.1.3 with the directory zip: Overview has no admin notice, “Geo database ready” is checked, and the block editor inserts Geo Content with United Kingdom selected. Not the unsupported-block recovery UI.
- Screenshots 1–6 replaced. Screenshot 1 is Overview. Screenshot 2 is the Geo Content block in the editor.

## Checks
- `php -l` on changed PHP: no syntax errors.
- `php tests/test-rwgc-wporg-build.php`: passed.
- `RWGC_MaxMindDatabaseTest`: 5 tests, 8 assertions, OK.
- PHPUnit: 102 tests, 374 assertions, 9 errors, 7 failures. Same 9 errors and 7 failures as main (97 tests, 366 assertions). The extra tests are the new MaxMind cases.
- Plugin Check 2.1.0 on the installed WordPress.org build, WordPress 7.1.3: 0 errors, 375 warnings. Same warning groups as the previous pass.
- `python scripts/package_zip.py --target wporg` includes `file:./index.js` and the asset handle, and the admin class no longer contains “license key is not configured”.

## Files changed
- `includes/class-rwgc-maxmind.php`, `includes/class-rwgc-admin.php`, `includes/class-rwgc-onboarding.php`, `includes/class-rwgc-module-registry.php`, `admin/views/integrations-maxmind-page.php`
- `blocks/geo-content/block.json`, `blocks/geo-content/index.asset.php`, `includes/class-rwgc-gutenberg.php`
- `tests/Engine/RWGC_MaxMindDatabaseTest.php`, `tests/test-rwgc-wporg-build.php`
- `readme.txt`, `CHANGELOG.md`, `.wordpress-org/screenshot-1.png` through `screenshot-6.png`

## What was not changed
- Version stays 1.9.0. No tag, no release, no edit to `.github/workflows/publish-update.yml`.
- Icon and banner files were not redesigned.
- The ReactWoo updater class was not edited.

Previous branding notes follow. The license-key warning and unsupported Geo Content block described there are fixed by this pass.

## Merged from main (1.8.171)

## Task
Make the Elementor stale-rule warning attach on Elementor 3 and 4 after the panel exists, keep a deleted or unpublished rule selected, and list only published rules in the normal select. Includes the PR #73 signature guard.

## Files changed
- `assets/js/rwgc-elementor-library-bridge.js` — panel hooks and observer attach from `elementor:init` / `preview:loaded`, not at script load. Stale ids stay selected. Normal options are published rules only. The unchanged-signature guard from PR #73 stays.
- `includes/targeting/class-rwgc-rule-registry.php` — picker rows carry post status.
- `includes/integrations/elementor/class-rwgc-elementor-options.php` — Elementor select options omit non-published rules.
- `includes/integrations/elementor/class-rwgc-elementor-elements.php` — same filter on the fallback picker, plus unpublished/deleted option labels.
- `tests/test-rwgc-elementor-rule-status.js` — panel is created after the script loads.
- `composer.json`, `.github/workflows/test.yml` — `test:elementor-rule-status`.

## What was not changed
- Front-end evaluation, stored references (still not auto-cleared), plugin version, CHANGELOG, and tags.
- PR #73's branch was not updated. This branch starts from its head `f3f16fa`.

## Commands run
- `node tests/test-rwgc-elementor-rule-status.js` — passed.
- `node tests/test-rwgc-country-hydrate.js` — passed.
- `vendor/bin/phpunit -c phpunit.xml.dist` via `composer test` — Tests: 97, Assertions: 366, Errors: 9, Failures: 7.
- Every other `composer test:*` script — exit 0.

## Status
done

Branding follow-up on PR #74: owner-approved icon and banners, tagline, recaptured screenshots. Not tagged. publish-update.yml untouched.

## Branding pass

- Replaced `.wordpress-org/icon.svg`, `icon-128x128.png`, `icon-256x256.png`, `banner-772x250.png`, and `banner-1544x500.png` with the owner files unchanged.
- Readme short description (120 characters) and plugin header Description now lead with “Country-targeted content for your website.”
- Screenshots 1–6 recaptured from WordPress 7.1.3 with the directory build active. Site title is Demo Site. MaxMind’s public `GeoLite2-Country-Test.mmdb` was uploaded through the plugin upload form. Database on disk is Yes.
- The “MaxMind license key is not configured” notice still shows on every Geo Core admin screen. It checks an empty license key before the database file, so the test database does not clear it. Screenshot 1 is the page editor (shortcode and Geo Variant Routing), which does not show that notice.
- The country line on the MaxMind screen is the US fallback. This install’s address is 127.0.0.1, which is not in the test database. A direct lookup of 81.2.69.160 in that file returns GB.
- The Geo Content block is registered in PHP, but `blocks/geo-content/block.json` points `editorScript` at the handle `rwgc-geo-content-editor`, which is never registered with `index.js`. The editor shows the unsupported-block notice. That code was not changed. Screenshot 1 uses the shortcode and routing meta box instead.

## Checks
- Plugin Check 2.1.0 on the rebuilt WordPress.org zip: 0 errors, 375 warnings.
- `php tests/test-rwgc-wporg-build.php`: passed. Short description 120 characters.
- PHPUnit: 97 tests, 366 assertions, 9 errors, 7 failures. Same baseline as main.
- Neither zip contains `.wordpress-org/`.

## Files changed
- `.wordpress-org/*` icons, banners, screenshots
- `readme.txt` short description, Description opening, screenshot captions
- `reactwoo-geocore.php` header Description

## What was not changed
- Version, tag, release, and `.github/workflows/publish-update.yml`
- No UI or code change to hide the license-key notice
- Block registration left as it is

Previous pass notes follow.

Pull request: https://github.com/reactwoo/reactwoo-geocore/pull/74 (`wporg-build` → `main`). Not merged, not tagged, publish-update.yml untouched.

## Task
Make ReactWoo Geo Core submittable to the WordPress.org Plugin Directory as a packaging variant. Do not merge, tag, release, or change the R2 / api.reactwoo.com publish workflow.

## Choice
A build target, not a fork of the plugin. `RWGC_DISTRIBUTION` stays `reactwoo` in git. `python scripts/package_zip.py --target wporg` rewrites that constant inside the zip only, applies `.distignore`, and drops `includes/class-rwgc-satellite-updater.php`. The default `python scripts/package_zip.py` path is what `.github/workflows/publish-update.yml` already runs, and that path still includes the updater, `docs/`, and `composer.json`.

## Files changed
- `reactwoo-geocore.php` — `Requires at least: 6.2`, `Requires PHP: 8.1`, Plugin URI, Author URI, `RWGC_DISTRIBUTION` default `reactwoo`.
- `includes/functions-rwgc.php` — `rwgc_is_wordpress_org_distribution()`.
- `includes/class-rwgc-plugin.php` — do not load or register the satellite updater on the WordPress.org build.
- `includes/cloud/class-rwgc-cloud-telemetry.php` — telemetry and `rwgc_vid` stay off unless option `rwgc_cloud_telemetry_opt_in` is set. Suggested privacy-policy text.
- `includes/cloud/class-rwgc-cloud-admin.php` — Cloud screen opt-in, off by default, with disclosure.
- `admin/views/settings-page.php` — hide the api.reactwoo.com update check on the WordPress.org build.
- `includes/targeting/class-rwgc-targeting-rule-set-schema.php` and `includes/targeting/class-rwgc-rule-evaluator.php` — request UTM / click-id conditions are free. Audience, weather, and profile conditions still require the separate Pro add-on.
- `includes/class-rwgc-capability-registry.php` — admin copy no longer describes request UTM as a locked Pro feature.
- `blocks/geo-content/block.json`, `blocks/experience-slot/block.json` — `apiVersion` 3 (Plugin Check error on WordPress 7.1).
- `admin/views/visibility-rule-tester-modal.php` — direct-access guard.
- `readme.txt` — external services, Tested up to 7.1, PHP 8.1, short description, trimmed changelog, screenshot placeholders.
- `.distignore`, `scripts/package_zip.py`, `package.json` — WordPress.org zip target.
- `composer.json`, `composer.lock` — declared PHP `>=8.1` to match `vendor/composer/platform_check.php`.
- `CHANGELOG.md` — point older readme history at Git, because `readme.txt` no longer carries every entry.
- `tests/test-rwgc-wporg-build.php`, `tests/test-rwgc-cloud-events.php`.

## What was not changed
- `.github/workflows/publish-update.yml` and any R2 / api.reactwoo.com publish step.
- No version bump, tag, or release.
- `includes/class-rwgc-satellite-updater.php` remains in the tree for the ReactWoo channel.
- Entitlement keys such as `cloud.personalisation` still report allowed only when GeoCore Pro (or a filter) says so. Core does not call `RWGC_Entitlements::allows()` to disable its own geo, shortcode, REST, or block features.
- No secrets committed.

## Commands run and results
- `php -l` on changed PHP files — no syntax errors.
- `php tests/test-rwgc-wporg-build.php` — passed.
- `php tests/test-rwgc-cloud-events.php` — passed, including telemetry off until opt-in.
- `php vendor/bin/phpunit -c phpunit.xml.dist` — Tests: 97, Assertions: 366, Errors: 9, Failures: 7. Same baseline as the previous handoff (attribution “headers already sent”, targeting assistant UI). No new failures.
- PHPCS 3.13.6 + WordPress Coding Standards 3.4.1 on changed PHP files — pre-existing file-comment, alignment, nonce, and test-bootstrap findings. New Cloud admin privacy link uses `esc_url`. Not clean.
- `python scripts/package_zip.py --target wporg` — `reactwoo-geocore-wporg.zip` (356 files). No updater, docs, tests, composer.json, or `pre_set_site_transient_update_plugins`. Distribution constant inside the zip is `wporg`.
- `python scripts/package_zip.py --target reactwoo` — versioned zip still contains the updater, `docs/`, and `composer.json`.
- Plugin Check 2.1.0 via WP-CLI 2.12.0 on WordPress 7.1.3 (MariaDB), against the WordPress.org zip: exit 0, 58 errors, 383 warnings after the block `apiVersion` and modal guard fixes. No updater error. `missing_composer_json_file` is a warning and is intentional.

## Plugin Check errors (follow-up on the same PR)
Status: done. Errors on the WordPress.org zip are 0. Version was not bumped. `publish-update.yml` was not edited. The ReactWoo zip still contains the updater and `RWGC_DISTRIBUTION` `reactwoo`.

Before (Plugin Check 2.1.0, WordPress 7.1.3, same zip as the first pass): 58 errors, 382 warnings. The first PR note said 383 warnings; a fresh count of that zip was 382.

After: 0 errors, 375 warnings.

Fixes: translators comments on placeholder strings, `esc_html()` around contract exception messages, `esc_html__()` / `absint()` for `wp_dropdown_pages()`, `wp_parse_url()`, `wp_delete_file()`, `gmdate()`. `move_uploaded_file()` and `suppress_filters => true` keep a one-line `phpcs:ignore` with a reason (PHP upload move into a fixed MaxMind path; editor status must not be rewritten by other plugins' post filters). `wp_unslash()` on visitor IP headers and the telemetry cookie, an `isset` on the returning-visitor cookie, and a justified ignore on `load_plugin_textdomain()` (still required for the ReactWoo channel) cleared 7 warnings.

Standalone tests that run without WordPress now stub `wp_parse_url()`, `esc_html()`, and `wp_unslash()` where those calls are new.

`php vendor/bin/phpunit -c phpunit.xml.dist` — Tests: 97, Assertions: 366, Errors: 9, Failures: 7. Same baseline as main.

## Remaining warnings
375, grouped by code:
- 264 `WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound` (view locals shared with the including admin class)
- 37 `WordPress.Security.NonceVerification.Recommended`
- 28 `WordPress.Security.ValidatedSanitizedInput.InputNotSanitized`
- 19 `WordPress.DB.SlowDBQuery.slow_db_query_meta_query`
- 7 `WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound` (public `geocore_product_tab_*` hooks and LiteSpeed's `litespeed_vary_add`)
- 6 `WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound` (`rw_geo_*` public API)
- 6 `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude`
- 3 `WordPress.PHP.DevelopmentFunctions.error_log_error_log`
- 2 `WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound`
- 1 `missing_composer_json_file` (intentional; runtime needs `vendor/`)
- 1 `WordPress.PHP.DevelopmentFunctions.error_log_var_export`
- 1 `WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in`

Screenshot files for the readme captions are not in the repo.
