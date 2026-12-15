# Geo Core review invitation — independent webmaster QA
Status: candidate instructions only; verify the final PR head and required CI before beginning. PR #140, tracker #139. This covers GC-02 review invitations, not the remaining growth plan. Never use production or submit a real review during testing.

## Build and environment
- Check out the exact reviewed PR head on an isolated staging checkout. Record SHA, WordPress/PHP versions, Elementor version (including V4/Atomic if available), theme, cache, multisite and object-cache configuration.
- Run `composer install --prefer-dist --no-progress`, `composer test`, and `composer test:wporg-build` with development dependencies. Then run `composer install --no-dev --optimize-autoloader` and `python3 scripts/package_zip.py --target wporg` (on Windows use `py -3` if needed). The distribution packager rejects dev autoload references. Run `composer test:wporg-build` again with the ZIP present; reinstall development dependencies before rerunning PHPUnit. Install the resulting WordPress.org-target ZIP in a disposable site. Run WordPress.org Plugin Check on that installed artifact; report findings and whether new or existing. Do not publish, merge, tag or deploy.
- Test clean install and upgrade from the current released build. Keep a DB snapshot; use a separate test user and test sites. Never change a real customer's clock or database.
- For accelerated timing tests only, first create qualifying published content and visit Geo Core overview as administrator. Use WP-CLI on staging to inspect the non-autoloaded option rwgc_review_state_v1. It is a JSON string; use a small local PHP script via wp eval-file to decode, adjust first_seen_at to time()-15*86400 and first_use_at to time()-14*86400, keeping other timestamps valid, and update_option with wp_json_encode. Never fabricate evidence on production or add a clock bypass to shipped code. Reset staging between scenarios. Delete the rwgc_review_usage_scan_v1 transient only on staging to retest discovery. Use an independent site/user for each dismissal case; do not post a review.

## Acceptance scenarios
| Test | Expected |
|---|---|
| Fresh install, no published qualifying use; 14 days elapsed | No invitation |
| Published country-targeted page with working MaxMind DB; less than 14 days since first seen | No invitation |
| Same page after 14 days since first seen | One neutral invitation on Geo Core dashboard only |
| Draft/private/password-protected page, disabled/empty country criteria, archived library rule, pro-only condition or broken MaxMind | Does not qualify via country path |
| Published country group rule with nonempty resolved country list | Qualifies |
| Gutenberg A/B published with two arms and matching source page | Qualifies even without MaxMind |
| Elementor A/B sibling pair, correct saved IDs, running test and matching source | Qualifies even without MaxMind |
| Unpaired or stale Elementor test, wrong document, ended/draft test | Does not qualify via A/B path |
| Dedicated shortcode and classic content with valid conditional or paired A/B shortcodes; escaped/code examples | Valid qualifies; examples do not |
| Older page after first 20 items | Bounded rotating scan eventually finds it (within 2,020 item cap; clear transient on staging to accelerate) |
| Review action | Fixed WordPress.org destination; no data in query, no actual review submission required; future invitations suppressed |
| Remind me | No new invitation before 30 days, at most one additional invitation |
| Don't ask again | Suppressed for that admin after reload/update/reactivation |
| Two administrators simultaneously open eligible overview | At most one new invitation in site cooldown |
| Cross-site nonce, invalid/missing nonce, GET request, malformed action, editor or unauthenticated user | Rejected; no state changes |
| Storage error or replayed response | No success claim; safe failure message |
| Front end, REST, AJAX, editor, network admin and unrelated admin screens | No review component; no review writes |
| Uninstall, including multisite | Review option, scan cursor and transient removed for each site; reinstall starts fresh |
| Existing Geo Core rules and A/B behavior | No regressions; review code does not render visitor content or change targeting |
| Keyboard/mobile/zoom/contrast | Clear heading, visible focus, logical tab order, readable wrapping and labels, no overlap; test 320px and 200% zoom in both hub modes |

## Evidence and feedback
Record actual/expected results with pass/fail/not-run, screenshots at desktop and mobile widths, console/PHP errors, and exact reproduction. Distinguish defects from design preference. Confirm review copy neutral and support remains available regardless of decision. Do not report browser, live DB concurrency, Plugin Check or accessibility results as passed based only on PHPUnit. Report defects in PR #140; no changes by webmaster QA during revision freeze without coordination.

## Known limitations to verify
Discovery is intentionally conservative and bounded; custom post types, synced/reusable blocks and nonstandard extensions are not counted; only up to 2,020 recent public posts/pages are inspected over multiple dashboard scans. Historical first use is observed locally, not inferred from visitor analytics. Manual staging and independent QA remain outstanding until results are recorded.
