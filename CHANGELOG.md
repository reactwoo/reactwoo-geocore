# Changelog

All notable changes to **reactwoo-geocore** are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.10.0] - 2026-12-29

### Added
- **Agent write foundation (RG-102), off by default.** Satellites register agent write capabilities with Core, and Core publishes them as WordPress Abilities through one policy:
  - global and per-group switches (default off) and dedicated capabilities (granted to no role);
  - application-password agent identity;
  - no writes on Cloud-managed sites;
  - shared `mcp.write.*` entitlements, confirmed within the last 15 minutes;
  - drafts only, with `confirm` for destructive changes;
  - object-level authorisation and optimistic concurrency;
  - 10 writes a minute per site and 100 a day per agent;
  - a durable, shared audit table that blocks writes when it can't record them, kept 12 months.

  Capabilities are declarative: plugins declare which inputs become a draft's title, content, excerpt and meta, with types and limits, and Geo Core's own handler validates the input and writes the draft. No plugin code runs during the write, and it all runs on the site, with nothing sent to ReactWoo. By default an agent can only update drafts Geo Core created for it. Publication is prevented before any state change, on every path. While Core writes the draft, the posts and post meta tables accept only the statements WordPress itself builds, and only for that draft and its revisions. Executable SQL comments are refused, and mail and outbound HTTP are blocked. Hooks added or removed by a capability are undone. Live posts are fingerprinted before and after each write: any change is reverted and switches the group off. After a write, the guard stays on for the rest of the request, so work queued to run later (shutdown callbacks, destructors, response filters, new cron events) can't publish or change posts. A final check at the end of the request reverts anything that slipped through and marks the write failed. Updates on sites that limit revisions now work. The next request on the site re-checks what an agent write left behind, so a change made after the request ended (for example from a destructor with its own database connection) is caught: the write is marked failed and agent changes of that kind are switched off. While an agent write runs, the database refuses any statement that would make a post live: `wp_publish_post()`, direct SQL, new posts whose status would default to published, and SQL that can't be checked. A change to a live status also stops before any publication listener runs. Capability code must sit inside the registering plugin's own folder. Capabilities only describe a draft. Core alone writes it, with the draft status set explicitly, and never edits a live object. It requires WordPress's own capability for the object rather than broad admin rights. Every write needs an idempotency key, so a retry never changes anything twice. Only ReactWoo Geo plugins may register agent writes. Rollback and switching the group off remain as safety nets.

  Write abilities a user may not use are removed once their REST request is authenticated, so application-password users only see their own. Only an exact `local` management mode allows writes.

  Cloud audit forwarding waits for the Decision Cloud contract. See `docs/architecture/RG-102-AGENT-WRITE-FOUNDATION.md`.

  The next-request check no longer takes an editor's own save for a late agent change: a person's save leaves a protected fingerprint mark, and a post is excused only while that mark still matches it (R8-1). The check's record is written and cleared under the write lock (R8-3).

  Uninstall removes Core's agent post meta, agent options and scheduled purge on every site, and keeps the agent audit table as evidence (N9-2). The architecture doc tells operators that changes saved through an application password near agent writes are treated as the agent's (N9-1).

## [1.9.38] - 2026-12-26

### Fixed
- **Admin screens no longer scroll sideways on wide screens.** The ReactWoo admin shell had a -20px right margin with nothing to absorb it, so every shell page was 20px wider than the window from 783px up (Grok, P22-5; PR #147.)

## [1.9.37] - 2026-12-24

### Security
- Updates from ReactWoo are checked against the SHA-256 checksum published with the release before they are installed. A tampered download, a malformed checksum or a missing checksum stops the update, and the downloaded file is deleted. WordPress.org updates are not affected. (Decisions 417b, 420a; PR #145.)
- On sites running the ReactWoo-channel Geo Core, WordPress.org can no longer offer to replace it with the WordPress.org build, including when the ReactWoo update check fails or times out. Stale WordPress.org update rows are removed. The WordPress.org build is unchanged. (C2, PR #145.)

### Changed
- The updater now treats free and paid plugins differently (PR #142, Decision 416a). Free plugins from WordPress.org (Geo Core itself, or any slug added through `update_channel` or the `rwgc_satellite_updater_wporg_slugs` / `rwgc_satellite_updater_is_wporg_slug` filters) keep the icons, banners and compatibility details that WordPress.org sends, and their "View details" window is left to WordPress.org. The ReactWoo update check still decides the version and package. Paid ReactWoo plugins now show the icons, banners, changelog and compatible WordPress versions published with their release, sanitised, without empty values wiping existing ones.

### Fixed
- Paid ReactWoo plugin updates now carry their minimum PHP version (`min_php`, or `requires_php`) on the update row as well as in "View details", so WordPress disables "Update now" and auto-updates on sites whose PHP is too old. Before, the minimum was shown in "View details" only, and was not checked to be a version number. Free WordPress.org plugins keep the minimum PHP version WordPress.org sends.

## [1.9.36] - 2026-12-22

### Fixed
- Builder-request detection no longer fatals when another plugin asks during `plugins_loaded`, before WordPress creates the main query. `RWGC_Builder_Request::resolve_post_id()` called `get_queried_object_id()` while `global $wp_query` was still `null`, which raised `Call to a member function get_queried_object_id() on null`. It now reads the queried object only when `$wp_query` is available, and otherwise treats the document ID as unknown (0). Request parameters such as `elementor-preview` and `post` are still used first.

### Added
- Local review invitations on the Geo Core dashboard, stored on the site. (From PR #140, already on main after 1.9.35.)

### Fixed
- First-touch and session-touch cookies (`rwgc_ft`, `rwgc_st`) survive the next page view. The JSON was percent-encoded before `setcookie()`, which encodes it again, so the next request still saw `%7B%22…`. WordPress `sanitize_text_field()` removes those percent-encoded bytes before the JSON is decoded, and the campaign, click id, and the rest of the snapshot were dropped. The cookie value is now the JSON itself. A cookie already stored by 1.9.35 is still read.

## [1.9.35] - 2026-12-10

### Fixed
- The attribution cookies (`rwgc_rv`, `rwgc_returning`, `rwgc_ft`, `rwgc_st`) are now written on `template_redirect` (priority 0), before the theme prints, on normal front-end page views (GET or HEAD; not admin, AJAX, REST, cron, WP-CLI, feeds, robots.txt, or embeds). A first visit still gets `rwgc_rv=n` and `rwgc_returning`, and a returning visit keeps its first-seen `rwgc_returning` value, even when a widget asks for the attribution context late while the page body renders. A later call in the same request reuses that result and sends nothing. The new filter `rwgc_context_attribution_persist_early` (default true) turns the early write off; `rwgc_context_attribution_should_persist` still stops every write. The 1.9.34 `headers_sent()` guard is unchanged.
- The opt-in AI referral session cookie (`rwgc_air`) is set on `template_redirect`, before a classic theme, Elementor, Divi, or Bricks prints the header. Writing it while a visibility rule rendered in the body ran after headers were sent, so the browser never stored the assistant and the next page in the visit did not match. The response that sends the cookie is `private, no-store`. Fragment mode is unchanged. (From PR #129.)

## [1.9.34] - 2026-12-10

### Fixed
- Returning-visitor cookies (`rwgc_rv`, `rwgc_returning`) and attribution cookies are not sent with `setcookie()` after response headers have already been sent. Resolving attribution during a widget render, such as the Geo Commerce Weather Strip, no longer prints a “headers already sent” warning. The current request still records the visit class in `$_COOKIE`.

## [1.9.33] - 2026-12-09

### Fixed
- Elementor: the A/B Test picker in the Advanced tab could be missing on sections, columns, containers, and widgets, and Elementor showed a “Cannot redeclare control” notice on each page load. The A/B panel now uses its own section name, so the Test picker is shown again. Saved A/B test settings are unchanged.

### Changed
- The plugin header Description now mentions AI assistant referral targeting.
- The `rwgc_air` cookie disclosure (readme FAQ, External services cookie list, and suggested privacy-policy text) now states that in Server cache mode the server sets the cookie HttpOnly, while in Fragment cache mode a browser script sets it so it is not HttpOnly. The FAQ and External services also clarify that `rwgc_ai_referral_write_cookie` stops only the PHP write; `rwgc_ai_referral_persist` and `rwgc_context_attribution_should_persist` apply in both cache modes.
- Packaging: the ReactWoo zip no longer includes `vendor/composer/autoload_files.php`, a Composer file generated only when development packages are installed.

## [1.9.32] - 2026-12-07

### Changed
- Documentation only: the readme cookie list and the suggested privacy-policy text (`wp_add_privacy_policy_content()`) now name the optional first-party session cookie `rwgc_air`. It is set only when Settings → General → AI referral is turned on (off by default), holds only the assistant name (for example “claude”), is not set when the visitor sends Global Privacy Control, can be kept off by a consent plugin, and is never uploaded. Referral behaviour is unchanged.
- The FAQ and External services sections mention Global Privacy Control and the consent filters `rwgc_ai_referral_persist`, `rwgc_context_attribution_should_persist`, and `rwgc_ai_referral_write_cookie`.
- The short description and feature list mention AI assistant referral.

## [1.9.31] - 2026-12-04

### Added
- AI assistant referral targeting, free in Core. A new visibility-rule condition, **AI assistant referral**, matches visits that arrive from an AI assistant such as ChatGPT, Claude, Perplexity, Gemini, Copilot, Grok or DeepSeek, with an **Any AI assistant** preset. A visit counts only when this request's `utm_source` is a known AI tag or its `Referer` is a known AI assistant host or app; search engines and look-alike hosts do not match. The attribution cookies `rwgc_st` and `rwgc_ft` are never read. New `RWGC_Target_Provider_AI_Referral` adds `ai_referral` and `ai_referral_via` to the context snapshot and the AI snapshot, and the capability `traffic.ai_referral` is registered.
- Opt-in persistence: **Settings → General → AI referral** keeps the assistant key in a session cookie, `rwgc_air`, so later pages in the same visit match. Off by default, not set when the visitor sends Global Privacy Control or `rwgc_context_attribution_should_persist` returns false.
- Cache behaviour follows the A/B cache setting. Server mode marks a response that evaluated an AI referral rule `private, no-store` (with `DONOTCACHEPAGE` and LiteSpeed's no-cache action); Fragment mode keeps the page cacheable and a same-site script classifies the landing in the browser. No full-page cache is varied by referrer. See `docs/AI-REFERRAL-TARGETING.md`.
- AI referral rules now work when a cache layer strips `utm_*` before PHP runs (LiteSpeed "Drop Query String", some CDNs). In Server cache mode, on pages that already evaluate an AI referral rule, `assets/js/rwgc-ai-referral.js` reads `utm_source` in the browser and, only when the server did not see the same value, reloads the page once with `rwgc_air_utm=<value>`, which the server reads like `utm_source` for that request only. It never reloads twice, never writes a cookie (the server does, so Global Privacy Control and consent filters still apply), uses no network request and removes the parameter from the address bar afterwards. The limitation is documented in `readme.txt`, `docs/AI-REFERRAL-TARGETING.md` and the Settings help text.
- The shared AI detection library is vendored under `ReactWoo\GeoCore\Vendor\AiDetect` (`includes/vendor/ai-detect/`) with `scripts/vendor-ai-detect.php --verify` as a drift guard, run by PHPUnit.
- Grok (xAI) and DeepSeek are first-class AI referral assistants in the rule builder, the server-side classifier and the fragment JS. Grok matches `grok.com` and the Grok surface on X (`x.com/i/grok`); plain `x.com` does not. DeepSeek matches `chat.deepseek.com`. Accepted `utm_source` values include `grok`, `grok.com`, `deepseek` and `chat.deepseek.com`. xAI and DeepSeek publish no official crawler user-agent; reported Grok names stay unverified and DeepSeekBot is not listed.

### Fixed
- When a Gutenberg Geo Content block evaluates an AI referral rule and renders empty (the usual first view after a cache layer has stripped `utm_source`), WordPress 6.9+ drops scripts enqueued during that render. `RWGC_AI_Referral_Cache` now sets a flag in `note_dependency()` and enqueues `rwgc-ai-referral.js` on `wp_footer` at priority 1, so the one-time `rwgc_air_utm` reload still runs. The same deferral covers the `[rwgc_if]` shortcode and Elementor visibility paths.

### Changed
- `scripts/package_zip.py` never includes Composer dev packages (PHPUnit and its vendor tree: sebastian, nikic, phar-io, doctrine, myclabs, theseer, and `vendor/bin`) in the ReactWoo or WordPress.org zips, even when a development checkout has them on disk. Build from `composer install --no-dev --optimize-autoloader`.

## [1.9.30] - 2026-12-03

### Changed
- The three read-only WordPress Abilities (`reactwoo/list-capabilities`, `reactwoo/describe-capability`, and `reactwoo/site-context`) set `meta.mcp.public`, so the WordPress MCP Adapter's default server lists them for its MCP clients; only administrators (`manage_options`) can run them. Capability IDs such as `commerce.price.adjust` are still not registered as tools. The 1.9.17 readme line that said the tools were already visible to MCP clients has been corrected.

### Fixed
- Saving a page that contains a Gutenberg A/B block, or a Gutenberg experience slot, no longer strips backslashes from the rest of the page. The sync writes the serialized blocks back with `wp_slash()`, because `wp_update_post()` unslashes array input. Block serialization uses those backslashes for `&`, `<`, `>`, and `--` in attributes, and for characters such as `\` in the block HTML.

## [1.9.29] - 2026-11-18

### Security
- A missing REST cookie nonce is ignored only when WordPress is serving `POST /reactwoo-geocore/v1/ab/event`. Any other REST route keeps that check, including when the event path appears only in the query string. A logged-in browser can still record a view or conversion from a cached page.

## [1.9.28] - 2026-11-16

### Security
- `GET /reactwoo-geocore/v1/ab/render` does not return variant HTML when the source page is not publicly viewable. The source must pass `is_post_publicly_viewable()` and have an empty `post_password`. Draft, private, pending, future, trashed, and password-protected sources, and a non-public post type, get the same 404 as a test that is not running. The response is `no-store` and sends `X-LiteSpeed-Cache-Control: no-cache`. The block, shortcode, and Elementor providers use the same check.
- Country lookup cache names are an HMAC-SHA256 of the visitor IP using the site auth salt (`wp_salt( 'auth' )`), the same secret as the A/B event rate limit, shortened to fit a WordPress transient name. The cached country payload no longer includes the IP. `RWGC_Cache::get()` still returns the address that was looked up, and `rwgc_get_visitor_data()` / `rwgc_geo_data` are unchanged. Older unsalted `md5` rows are deleted in small batches from the options table after update, including when a persistent object cache is active. A copy held only in that object cache expires with its existing TTL. The public A/B render limit uses an HMAC of the address as well, and does not store `md5(ip)`.

### Fixed
- Server mode keeps the same A/B arm across page views on classic themes. The `rwgc_ab` cookie is set while the test renders, which is after `header.php` on Elementor, Divi, Bricks, and the classic editor. With PHP output buffering off, that header sends the response headers and `setcookie()` does nothing, so each reload could show the other arm. The template is buffered on a singular front-end request that has a running test. REST, AJAX, cron, feeds, admin, and file or download responses are not buffered. `rwgc_ab_buffer_template` turns the buffer off. The buffer is flushed on shutdown and does not drop the HTML, including LiteSpeed ESI markers. `DONOTCACHEPAGE` and the no-store headers are unchanged. Supersedes #118.

### Changed
- The readme External services list and `wp_add_privacy_policy_content()` name the `rwgc_ab` cookie: first-party, about 90 days, set only when a response renders an A/B test, holding a random visitor id, the assigned arm, and view and conversion flags, and not uploaded. Search bots and editor previews do not receive it.
- The readme Description, Usage, and FAQ describe free A/B testing. One view and one conversion are counted per visitor, stored on the site as a daily total per arm. IP addresses are not stored. Tests are free and uncapped.
- Bundled `composer/ca-bundle` is 1.6.1.

## [1.9.27] - 2026-11-16

### Added
- A free A/B test counts the first time a visitor sees an arm, and one conversion after that. The page script sends a view when the arm enters the screen, and a conversion when the visitor clicks the goal inside the arm. A goal URL is counted on that page for a visitor who already saw the test. Reloads do not count again. Totals are stored per arm per day. The request address and the account are not stored. `POST /reactwoo-geocore/v1/ab/event` is public, has no nonce, is not stored, and is limited per address.
- Divi, Bricks, and the classic editor can run a free A/B test with `[rwgc_ab id="123"]` and two `[rwgc_ab_variant]` blocks. The A/B tests list has a Copy shortcode action. The shortcode uses the same server and fragment rendering as the block. An unknown or inactive id shows the first variant.
- Elementor elements (containers, sections, columns, and widgets, including Atomic V4) can be an A/B pair. Set one sibling to Variant A and another to Variant B, and choose the same test or a new one. The editor and preview show both, labelled. Visitors see the assigned element. An element without its pair renders normally and shows a warning in the editor. Fragment mode still loads the arm from the render route.
- Free A/B tests can render without one visitor's arm being stored for another. Server mode (Settings → Detection, the default) sends `Cache-Control: private, no-store` and defines `DONOTCACHEPAGE` when a page renders an active test and the response is not safe to share. LiteSpeed gets a server-derived `rwgc_ab` vary group for a visitor who already has an assignment, so A and B are separate cache entries. A response that sets the `rwgc_ab` cookie stays private. Fragment mode leaves variant A in the page and loads the assigned arm from `GET /reactwoo-geocore/v1/ab/render`, which is not stored and is limited to 40 requests a minute per IP. Without JavaScript the page stays on A. Renderers call `rwgc_ab_render_test()`.
- The Gutenberg **A/B Test** block holds two locked variants, A and B, with a click or page goal in the sidebar. Saving a page creates one test per block. Duplicating the page or the block creates a new test. Auto excerpts are built from variant A, so the description does not depend on the visitor's arm.
- Free A/B visitors are split 50/50 and keep their arm through a signed first-party `rwgc_ab` cookie (90 days, `HttpOnly`, `SameSite=Lax`). A cookie that fails its signature is replaced. Bots, logged-in editor previews, and visitors vetoed by the `rwgc_ab_can_track` filter see A and get no cookie.
- **Experiences → A/B tests** lists free A/B tests with name, status, source link, End, and Delete. Tests are stored as a non-public `rwgc_ab_test` post type, and daily per-arm totals go in `{prefix}rwgc_ab_daily`. Uninstall drops only that table, its option, and those posts.

### Fixed
- `POST /reactwoo-geocore/v1/ab/event` accepts the test id as a JSON number, which is what the page script sends, and as a numeric string. A parameter WordPress rejects is `no-store` as well, so that error cannot be stored in place of a later count.
- Fragment mode assigns an arm and sets the `rwgc_ab` cookie on `GET /reactwoo-geocore/v1/ab/render` when the request sends `Accept: application/json`. A visitor with no cookie was left on arm A and no cookie was stored, so a cache that does not vary kept serving A. Other JSON and REST requests still do not set the cookie. The render response stays private and is not stored.
- Classic Elementor A/B pairs are not stored in Elementor's element cache. A later visit reads the cookie again, sends `Cache-Control: private, no-store`, and the HTML includes `data-rwgc-ab-decision` for the arm chosen on that request.
- A public Elementor page no longer treats classic sections and widgets as the editor. Logged-out visitors see one arm. Variant labels stay in the editor and preview. Installing Geo Core does not write the A/B cache mode into settings; Server is the value used when the setting has not been saved.
- The `rwgc_ab` cookie is set only when a response renders a test (`rwgc_ab_render_test()` or the fragment render route). A public page with no test does not send `Set-Cookie` and is not marked uncacheable.
- `GET /ab/render?test=` returns 400 `rwgc_ab_invalid_test` unless `test` is a positive integer. A positive id that is not a running test is still 404.
- The render rate limit uses `wp_cache_incr` when a persistent object cache is active, and a transient otherwise. The transient update is not atomic, so a short burst can exceed 40 requests a minute. `Cache-Control` is sent only while headers are still open. `DONOTCACHEPAGE` and LiteSpeed's nocache action still apply after output has started.

### Changed
- The ReactWoo and WordPress.org zips are built from the committed tree with `scripts/package_zip.py`, and the publish job checks that a second build has the same SHA-256.

## [1.9.26] - 2026-11-04

### Fixed
- The WordPress Dashboard (`index.php`) shows the MaxMind setup notice again, and the Dashboard widgets render. The notice no longer copies a database or writes settings while the admin header is still printing, and it is not treated as a Geo hub screen.
- Country names that already end with the ISO code, such as WooCommerce's "United States (US)", are not given a second "(US)".

### Changed
- The MaxMind how-to and Getting Started step 2 use the same numbered step list as the rest of the admin. The Dashboard and Plugins setup notice uses standard WordPress notice buttons.

### Added
- The MaxMind screen explains how to create a free GeoLite2 account, where the numeric Account ID is shown, and that MaxMind displays a new license key only once. Saving credentials does not download the database. With automatic updates left on, the first download is scheduled for about one to seven hours later, then about twice a week. Download / refresh database fetches it immediately.
- Getting Started step 2 includes the same short steps and a link to the MaxMind screen.
- While no usable country database exists, the Dashboard and Plugins screens show one dismissible notice. Dismissal is checked with a nonce and the Geo Core capability, and it stays dismissed for that user. The notice names the configured fallback country (US by default) and does not promote another product.
- Geo admin warnings for a missing database state that every visitor is treated as that fallback country until a database is added.
- The non-platform dashboard checklist treats the MaxMind step as complete when a license key is saved or a usable database is already on the site, so a manual upload is not left as unfinished setup.

## [1.9.25] - 2026-11-03

### Fixed
- Plugin updates from ReactWoo no longer keep a ten-minute download link in the WordPress update list, which can stay cached for hours. Update now requests a new link when the download starts. A failed license login is remembered for 15 minutes, and saving the update list only to record the last check time does not call ReactWoo again.
- Release zips put the plugin file and readme first, then other files, and JavaScript last, so a ClamAV Foxhole rule does not treat a normal admin script as the first file in the archive.

## [1.9.24] - 2026-11-03

### Fixed
- An IPv4 peer that PHP reports as `::ffff:a.b.c.d` (Apache and some php-fpm listeners on a dual-stack socket) now matches an IPv4 trusted proxy, Cloudflare range, or QUIC.cloud edge. Forwarding headers from that peer are read, including an RFC 7239 `for="[::ffff:a.b.c.d]:port"` node and a trusted range written as an IPv4-mapped CIDR. The visitor address passed to MaxMind is the embedded IPv4 address. A private peer in that form shows the admin notice, naming the IPv4 address to add under Trusted proxies, instead of being treated as a public visitor.

## [1.9.23] - 2026-10-30

### Security
- A client `Forwarded` or `X-Forwarded` header no longer replaces a proxy-set `X-Real-IP` or `True-Client-IP`. Those headers are read only when `X-Forwarded-For` has no public hop and neither single-value header was sent. A present header that is not one public address (a comma list, a private address, or the proxy's own address) falls back to `REMOTE_ADDR` instead of the client header. The same block applies to a present `CF-Connecting-IP` while Behind Cloudflare is on. An RFC 7239 `Forwarded` value with parameters is still accepted when it is the only forwarding header.

## [1.9.22] - 2026-10-28

### Security
- Visitor IP and country now come from `REMOTE_ADDR` unless that address is a trusted proxy. A logged-out request can no longer choose a country (and, through Geo Commerce, prices or payment methods) by sending `X-Forwarded-For: 102.132.0.1` or the same value in `X-Real-IP`, `True-Client-IP`, `CF-Connecting-IP`, `CF-IPCountry`, `Client-IP`, or `Forwarded`. A private or loopback peer is not treated as a proxy.
- Settings → Detection adds **Trusted proxies** (IP addresses and CIDR ranges) and **Behind Cloudflare**. Forwarding headers are read only when `REMOTE_ADDR` is in that list, is a QUIC.cloud edge while “My site uses QUIC.cloud CDN” is on, or is inside the bundled Cloudflare ranges while Behind Cloudflare is on. `X-Forwarded-For` is walked from the right and trusted hops are skipped. `CF-Connecting-IP` and `CF-IPCountry` are used only in that Cloudflare case. The bundled ranges match `https://www.cloudflare.com/ips-v4` and `ips-v6` and can be replaced with `rwgc_cloudflare_ip_cidrs`. `rwgc_is_trusted_proxy` can force the trust decision for a peer. `rwgc_visitor_ip` still runs last.
- Sites updated from a version that trusted Cloudflare automatically keep that behaviour until an administrator saves Geo Core settings. The checkbox is shown on, and an admin notice explains it. Saving MaxMind or any other screen does not clear it. A site that is reached from a Cloudflare address while the option is off, or a private address that is still sending a forwarding header, gets an admin notice instead of a silent country change.

## [1.9.21] - 2026-10-27

### Added
- First WordPress.org directory release; adds automated WordPress.org deploy workflow. The packaged build publishes to the `reactwoo-geocore` directory only on a GitHub Release or v* tag. Readme and directory artwork can update from main without shipping plugin code.

## [1.9.20] - 2026-10-22

### Fixed
- A rejected MaxMind database upload or download now redirects with the admin error notice. Success still shows its notice.
- A MaxMind 401 no longer shows the start of the saved license key. The hint is at most the last four characters.

## [1.9.19] - 2026-10-21

### Changed
- Updated bundled composer/ca-bundle to 1.6.0

## [1.9.18] - 2026-10-20

### Fixed
- Fix: list-capabilities and site-context abilities accept calls with no input

## [1.9.17] - 2026-10-20

### Added
- WordPress 6.9+ Abilities API registers three read-only admin tools: list capabilities, describe one capability, and read site context (Geo ready, licensed satellites, active experiences). Conditions and actions stay on the Decision Runtime.

## [1.9.16] - 2026-10-19

### Fixed
- Status messages use `wp_strip_all_tags()`. MaxMind directory checks, creation, and archive cleanup use `wp_is_writable()`, `wp_mkdir_p()`, `wp_delete_file()`, and `WP_Filesystem_Direct`.

## [1.9.15] - 2026-10-19

### Fixed
- Fix: MaxMind download/upload/copy no longer overwrites settings an admin saved while it ran

## [1.9.14] - 2026-10-17

### Fixed
- Country lookup no longer returns `fallback_db_missing` when the database is still in the dated folder an older version extracted (`uploads/reactwoo-geocore/GeoLite2-Country_YYYYMMDD/GeoLite2-Country.mmdb`) and the saved `db_file_path` is empty or points at a file that no longer exists. `RWGC_MaxMind::get_db_path()` now uses the saved file, then `uploads/reactwoo-geocore/GeoLite2-Country.mmdb`, then the newest valid dated `GeoLite2-Country.mmdb`. A dated database it finds is copied once to the single-file path (the dated folder stays), and the path is saved.
- A `fallback_db_missing` or `fallback_no_reader` result is no longer kept in the per-IP cache for the cache TTL, so visitors get their real country as soon as the database is back.
- The automatic MaxMind download is scheduled after a plugin auto-update too. WordPress does not run the activation hook on an update, so 1.9.13 only scheduled `rwgc_maxmind_auto_update` on activation or a credentials save. Geo Core now syncs the schedule on `init` when the plugin version changes (`rwgc_maxmind_schedule_version`), when the event is missing while automatic updates are on, or when it is still queued while they are off. Duplicate events from two racing requests collapse to one.
- A successful download, a manual upload, or the one-time move of a dated database bumps `rwgc_cache_version`. Cached per-IP lookups made with the old or missing file are dropped straight away instead of lasting for the cache TTL.
- The MaxMind screen no longer shows an old 401 next to a success notice. Saving credentials makes no request to MaxMind; the red box was the stored error from an earlier download, and 1.9.13 cleared it only when the credentials changed. A credentials save now always clears that message. "Download / refresh database" and "Clear geo cache" now run on `admin_init` and redirect, instead of running inside the page after the shell had already printed the stored error. A successful download or upload clears both the last error and the last failure time. The error box now says it is the last download failure, with its time. The upload notice now shows after the redirect.
- Geo Core admin screens are readable again when the computer is set to dark mode. 1.9.13's `prefers-color-scheme: dark` styles made headings, strong text and descriptions light while `rwgc-suite.css` kept the cards white, and they left WordPress's dark labels on dark form tables. That gave white-on-white headings (Account credentials, Resolution Hub, Geo Assistant, Product license), dark-on-dark labels (QUIC.cloud, Cache results, MaxMind, Account ID, License key) and an unreadable success notice. The partial dark theme is removed, cards and notices set their own text colour from `--rwgc-canvas-*` / `--rwgc-surface-*` tokens, and muted text (#6b7280 → #4b5563), the assistant avatar (#2563eb → #1d4ed8) and the success tick (#059669 → #047857) now meet WCAG AA 4.5:1. Geo Commerce screens use these stylesheets too, so they are fixed with no change to Commerce.

### Security
- `GET /wp-json/reactwoo-geocore/v1/location` no longer returns the visitor's `ip` to the public. It stays in the response only for a user who can `manage_options`, for debugging, which needs a REST nonce when you use cookie auth. The response is per visitor, so it now sends `Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private`, `Pragma: no-cache`, `Expires`, `Vary: Cookie` and `X-LiteSpeed-Cache-Control: no-cache`, and it fires `litespeed_control_set_nocache`. A page cache or CDN can no longer serve one visitor's country (or IP) to another. Nothing in Geo Core, Geo Core Pro or Geo Commerce reads `ip` from this response.

## [1.9.13] - 2026-10-17

### Fixed
- Automatic MaxMind updates run on a twice-weekly schedule, with jitter, when the setting is on and credentials are saved. The schedule is removed on deactivation or when the setting is off, and a run with no credentials does nothing.
- The MaxMind screen records and shows the last successful download and the last failed download.
- Saving MaxMind credentials returns to the screen with the “MaxMind credentials saved.” notice.
- The license key field shows only the last four characters. Leaving it blank or unchanged keeps the stored key.
- The download keeps GeoLite2-Country.mmdb from the newest dated directory in the archive, opens it with the MaxMind reader, and replaces the live file by rename.
- The MaxMind screen no longer scrolls sideways on a 390px-wide phone.
- Extracting a MaxMind archive no longer uses an unreadable system temp directory. A failed extract is saved as the last error, temporary files are removed, and the live database is left in place.
- A failed download keeps its error message, including a MaxMind 401, next to the failure time until a later download succeeds.

## [1.9.12] - 2026-10-17

### Fixed
- MaxMind credentials: strip non-breaking/zero-width spaces from a pasted Account ID or license key, reject a non-numeric Account ID before calling MaxMind, and explain a 401 in plain words.
- Saving Settings → General no longer wipes the MaxMind Account ID, license key, auto-update flag and database path.
- Saving new MaxMind credentials clears the previous download error instead of showing it on every Geo screen.
- MaxMind credential inputs turn off mobile autocapitalize, autocorrect and autofill.

### Changed
- Country lookup uses GeoIP2 3.4.0 against the local GeoLite2 database. The MaxMind licence-key download is unchanged.
- The WordPress.org package no longer includes MaxMind's C extension sources (`vendor/maxmind-db/reader/ext/`).

## [1.9.11] - 2026-10-17

### Fixed
- Tapping ReactWoo Geo in the WordPress admin menu on a phone opens the hub.
- The in-page admin menu sits below the admin bar and stays within the screen width.

## [1.9.10] - 2026-10-16

### Fixed
- A rejected non-https iframe is removed on its own. Later content and https embeds stay on the page.

## [1.9.9] - 2026-10-15

### Fixed
- Geo Content keeps https embeds and forms across the block, shortcode and Elementor while still escaping unsafe markup.

## [1.9.8] - 2026-10-15

### Changed
- Readme, rule-builder cards, and the visibility-rules capability now say Geo Core includes country and country-group rules. UTM, click-ID, device, language, and time rules are described as Geo Core Pro.
- Geo Core Pro can add rule-builder cards through `rwgc_target_type_cards`.
- The admin shell aligns the active tab without a smooth scroll, so Chrome no longer aborts the page view transition when a Geo admin screen opens.

## [1.9.7] - 2026-10-14

### Changed
- Geo Core evaluates country and country-group visibility rules. Device, language, schedule, campaign, visitor, and page conditions are owned by Geo Core Pro.
- The rule builder offers country targeting on its own. Geo Core Pro adds its conditions to the same builder when it is entitled.
- Screens for audiences, campaigns, experiments, AI review, and add-ons are registered only when the plugin that provides them is active.
- Saving a rule keeps conditions owned by another plugin. They do not match until that plugin registers a resolver.

### Fixed
- The Experience Slot block ships `editor.asset.php` so WordPress 6.2 does not log `register_block_script_handle`.

## [1.9.6] - 2026-10-14

### Fixed
- Inline admin and front-end CSS and JavaScript are registered with `wp_enqueue_script`, `wp_enqueue_style`, `wp_add_inline_script`, and `wp_add_inline_style`.
- Nonces are passed through `sanitize_text_field( wp_unslash() )` before `wp_verify_nonce`.
- `$_GET`, `$_POST`, `$_REQUEST`, `$_COOKIE`, and `$_SERVER` reads are unslashed and sanitized.
- Block, shortcode, and Elementor markup is escaped before it is returned or printed.
- MaxMind database uploads use `wp_handle_upload`, then a type, size, and MaxMind marker check.

### Changed
- The WordPress.org package includes `composer.json`. Directory icons under `assets/` and `vendor/composer/ca-bundle/res/cacert.pem` are left out. The certificate file is only a fallback for the MaxMind web-service client, which Geo Core does not construct. Country lookup uses the local database, and downloads use the WordPress HTTP API.
- Page-version routing stays out of this plugin. A stored `page_version_url` condition is preserved on save and is not shown in the rule builder unless Geo Core Pro is active. It does not match until that class is loaded.
- Anonymous Cloud telemetry treats only `true`, `1`, and `"1"` as consent. A checkbox that is not exactly `1` stores `0` and clears `rwgc_vid`.

## [1.9.5] - 2026-10-13

### Removed
- Customer-facing GeoElementor add-on cards, module label, and brand image.
- Loading MaxMind from a GeoElementor install, copying its MaxMind key, and registering the old geo_rule post type.

## [1.9.4] - 2026-10-13

### Changed
- The page-version redirect, `/_gc/` rewrite, and page-version editor moved to Geo Core Pro. Geo Core keeps stored pages and `_rwgc_route_*` settings and does not run that redirect.

## [1.9.3] - 2026-10-13

### Changed
- Full-page country versions are no longer capped at one page inside Geo Core, and the editor for them appears only when Geo Core Pro is entitled. A Decision Cloud personalisation grant counts as that entitlement.
- The WordPress.org build does not boot page-version redirects. Stored routing settings and pages are not deleted. The ReactWoo update channel still runs routes that are already saved.
- Includes the Geo Core 1.9.2 fixes for Cloud telemetry opt-out and the Geo Content country list on WordPress 6.2–6.4.

## [1.9.2] - 2026-10-13

### Fixed
- Anonymous Cloud telemetry stays off for any stored value other than an explicit opt-in (`true`, `1`, or `"1"`). That covers `'0'`, `'no'`, `'off'`, `false`, and `''`. WordPress returns a saved `0` as the string `"0"`, which a boolean cast treated as consent.
- The Geo Content country list loads on WordPress 6.2–6.4. Those versions register a different editor-script handle, so the country options are now attached to the handle WordPress actually enqueued.

## [1.9.1] - 2026-10-09

### Fixed
- Geo Content visibility-rule controls render when advanced targeting is on. The block reads `advancedTargeting` or `advanced_targeting`, and the editor payload sends both.
- Geo Content can contain inner blocks. The server shows or hides that inner HTML with the block’s targeting. Blocks saved as self-closing comments stay valid.
- The Geo Content rule builder mounts when a block with visibility rules is selected, including after the editor reloads and when the block is selected again. The JSON textarea remains only if the builder script does not load.
- Choose from library lists published visibility rules only, the same as the saved-rule select.

## [1.9.0] - 2026-10-09

### Fixed
- An uploaded country database no longer shows the MaxMind license-key warning. The warning appears only when there is no usable database and no license key to download one.
- The Geo Content block registers its editor script, so the block editor can insert it.
- The WordPress.org zip omits vendor maintainer files such as `dev-bin/release.sh`, and the packager refuses to build if a VCS directory or a `.phar`, `.sh`, `.zip`, `.gz`, `.tgz`, `.tar`, `.rar`, or `.7z` file is still inside.
- Plugin URI is `https://reactwoo.com/geo-core/`, so it is not the same address as the author URI.

### Changed
- Requires PHP 8.1, matching the MaxMind libraries shipped in `vendor/`.
- Anonymous Cloud telemetry, including the `rwgc_vid` cookie, stays off until an administrator opts in on the ReactWoo Cloud screen.
- Request UTM and click-id conditions (`utm_source`, `utm_medium`, `utm_campaign`, `source`, `medium`, `campaign`, `content`, `term`, `gclid`) are part of Geo Core. Audience, weather, and profile conditions still need the separate GeoCore Pro plugin.
- The WordPress.org build does not include the ReactWoo update client. If a Pro add-on calls `RWGC_Satellite_Updater`, that call does nothing instead of stopping the site. Pro add-ons update themselves.

## [1.8.171] - 2026-10-09

### Fixed
- Elementor: the stale-rule editor warning now shows. It attaches after the panel renders, so selecting a widget and opening Geo Visibility shows the notice.
- A deleted or unpublished rule stays selected in the saved-rule picker (`Title (unpublished)` or `Rule #<id> (deleted)`), so Update does not drop the reference.
- The saved-rule picker lists only published rules. A draft or trashed rule appears only as that selected stale option.
- The warning is not rebuilt when its text is unchanged, including while the Geo section is collapsed.

## [1.8.170] - 2026-10-08

### Added
- Editors warn when a widget, section, container, popup, page setting, or Geo Content block still points at a deleted, missing, draft, or trashed visibility rule. The stored reference stays until someone picks another rule or clears it. Visitor-facing behaviour is unchanged.

### Fixed
- The editor status lookup queries the visibility-rule post type directly. `post_type => any` omitted that type, so every saved rule looked deleted. Draft, private, and trashed titles are returned only to users who can edit that rule.

## [1.8.169] - 2026-10-07

### Fixed
- With “My site uses QUIC.cloud CDN” on, a site whose PHP sees a loopback or private address (nginx/php-fpm, Docker, local LiteSpeed proxy) no longer geolocates visitors as the QUIC.cloud edge server.

## [1.8.168] - 2026-10-06

### Added
- Settings → Detection: **My site uses QUIC.cloud CDN** (off by default). When on, a connection from a published QUIC.cloud edge uses the visitor IP in `X-Forwarded-For`. Any other public connection still ignores forwarding headers. The edge list is the copy shipped with the plugin, replaced by a daily background refresh from `https://www.quic.cloud/ips-all?json` when that fetch succeeds. Filter `rwgc_trusted_proxy_cidrs` adds other CDN ranges. `rwgc_visitor_ip` still applies last.

### Fixed
- Elementor: filling the shared country catalogue no longer wipes countries already saved on a control when the editor updates (saved model value is restored; the catalogue fill does not write an empty SELECT2 change).
- GeoIP: client forwarding headers (`X-Forwarded-For`, `CF-Connecting-IP`, `Client-IP`, and similar) are no longer trusted on their own. `CF-Connecting-IP` is used only when the TCP peer is a published Cloudflare range. A private or reserved peer may contribute only the rightmost public forwarding hop. Filter: `rwgc_visitor_ip`.
- LiteSpeed: cache vary groups come from the server-resolved country and page version. Forged `rwgc_cc` / `rwgc_pv` cookies are overwritten and are not registered as vary cookies.
- Visibility rules: looking up a missing, draft, trashed, or deleted library rule no longer recurses until the visitor page fatals. Those rules never match, so “show only if” content stays hidden, “hide if” content stays visible, and an inactive page-variant rule reports `variant_rule_inactive` so the page can fall back to the default.
- Elementor: an unauthenticated `?elementor-preview` request no longer bypasses document geo rules. The preview bypass requires a logged-in user who can edit the document.

## [1.8.167] - 2026-09-29

### Fixed
- Elementor: ship the country catalogue once and fill classic and Atomic country controls from that shared list.
- Elementor V4: keep Geo Visibility selects responsive when Atomic widgets are active.

## [1.8.166] - 2026-09-22

### Fixed
- Elementor builder: removed leftover `$heavy` from document Geo Visibility (undefined-variable warnings could break `elementor_ajax` JSON and leave widgets spinning). Widget Geo Visibility visitor preview is memoized once per request.

## [1.8.165] - 2026-09-21

### Fixed
- First-visit `returning_visitor` / `new_visitor` targeting no longer flips to returning on the next page view or AJAX/Store API request in the same session.
- Geo Core tests on `cursor/*` PRs now complete successfully instead of skipping the required check.

## [1.8.164] - 2026-09-21

### Added
- **Returning / new visitor conditions:** persist a first-seen `rwgc_returning` cookie, evaluate `returning_visitor` / `new_visitor` in the portable rule evaluator, register `visitor.returning` as a Core capability, and resolve it in Decision Runtime context.

### Fixed
- First-visit UTM no longer classified the visitor as returning on the same request. Portable rules using returning/new visitor no longer fail closed for lack of a resolver.

## [1.8.163] - 2026-08-21

### Changed
- PLAN.md production Cloud commerce is on: catalogue SQL, license package `reactwoo-decision-cloud`, and `REACTWOO_CLOUD_BRIDGE_ENABLED` verified. Remaining operator work is settings product IDs if empty, identity Sign in, paid checkout E2E, and Gate E.

## [1.8.162] - 2026-08-20

### Changed
- PLAN.md Local stop-ships closed (Woo E2E, Figma §16 visual screens, §20 shipped defaults). Production Cloud commerce stays off.

## [1.8.161] - 2026-08-20

### Changed
- Gate D live Local loop passed (`docs/architecture/gate-d.md`). Production Cloud commerce stays off.

## [1.8.160] - 2026-08-20

### Added
- **Gate D:** `RWGC_Request_Decision` supplies `reactwoo_current_decision_result` from the cached Cloud manifest (local evaluate, no Cloud HTTP). Experience Slot runtime overlay hydrates variants/slots for the request.

### Changed
- Condition contract accepts portal aliases `op` and `type` (`op` → `operator`, `type` → `capability`).

## [1.8.159] - 2026-08-20

### Changed
- PLAN.md remaining store phases: handover wired into My Account downloads, licence provision reuse, operator catalogue SQL. Production Cloud commerce stays off.

## [1.8.158] - 2026-08-20

### Changed
- Cloud entitlement is grant-OR: a commercially valid Decision Cloud snapshot or a standalone licence can entitle covered capabilities. Connecting Cloud no longer replaces standalone access by itself.
- Canonical commercial model documented in `docs/architecture/PLAN.md`.

## [1.8.157] - 2026-08-17

### Changed
- Cloud Connector default API base is `https://decision.reactwoo.com/api/v1`. Sites that stored the old Google-vault URL (`cloud.reactwoo.com/api/v1`) are migrated automatically. `cloud.reactwoo.com` remains the Google / Reviews vault.

### Added
- ReactWoo Cloud pairing screen is listed under Integrations → System services.

## [1.8.156] - 2026-08-14

### Added
- **Cloud WP20:** Advisory recommendation contract and Cloud cache. Approve/dismiss never write the live manifest.

## [1.8.155] - 2026-08-14

### Changed
- **Cloud WP19:** Candidate-only audience evaluation, lazy context providers, manifest parse memo, condition short-circuit, Cloud HTTP forbidden after `template_redirect`. See `docs/performance/decision-runtime.md`.

## [1.8.38] - 2026-06-09

### Added
- **Geo AI site intelligence:** `RWGC_AI_Snapshot_Builder`, `rwgc_build_ai_snapshot()`, schema v1, sync status, and admin preview (Settings → AI Data Snapshot). Filter `rwgc_ai_snapshot_payload` for satellite snapshot rows.

## [1.8.37] - 2026-06-06

### Fixed
- **Elementor popups:** Re-wrap `showPopup` after Geo Elementor session reopen guards; clear `egp_closed_*` and Elementor disable storage for geo-allowed popups; add `forceOpenViaModal()` fallback when `showModal()`/`showPopup()` no-op.

## [1.8.36] - 2026-06-06

### Fixed
- **Elementor popups:** Inject page-load triggers into allowed popup wrapper settings when theme conditions strip them; print forced popups under popup location context with CSS enqueued; JS attaches late popup documents to `documentsManager`, clears Geo Elementor session reopen blocks, and prefers `showModal()` before `showPopup()`.

## [1.8.35] - 2026-06-06

### Fixed
- **Elementor popups:** Stop skipping force-print when Elementor marks a popup printed without emitting HTML; merge geo-allowed popups into theme-builder location cache so page-load triggers survive on variant URLs; expanded force-print trace and JS markup/doc detection.

## [1.8.34] - 2026-06-06

### Fixed
- **Elementor popups:** Force-print geo-allowed popup documents when theme-builder conditions omit them on variant URLs; hook `before_do_popup`/`after_do_popup`; dedupe fallback retries; log modal presence when targeting debug is on.

## [1.8.33] - 2026-06-06

### Fixed
- **Elementor popups:** Inject geo-allowed popups into Elementor's popup location before footer render; retry variant page-load fallback until popup opens or attempts exhaust; console debug when targeting debug is on.

## [1.8.32] - 2026-06-06

### Fixed
- **Elementor popups:** Fix page-load trigger detection for Elementor Pro switcher storage (`page_load: yes`); variant route fallback now activates when On Page Load is enabled.

## [1.8.31] - 2026-06-06

### Fixed
- **Elementor popups:** Fail-open when `rwgc_show` is true; block only explicit denied popup IDs; robust popup ID resolution; variant route page-load fallback when Elementor does not auto-open; expanded popup debug fields.
- **Variant rules:** `RWGC_Variant_Rule_Applications` — provenance metadata, popup reference discovery, sync-to-popup action, orphan health list, fail-closed evaluation for archived/missing variant rules, admin variant application panel on visibility rule edit.

## [1.8.30] - 2026-06-06

### Fixed
- **i18n (WP 6.7):** Defer target-type registry init and admin route/section/module registration from `rwgc_loaded` to `init`.
- **Elementor popups:** Add `RWGC Popup Config Trace` debug log when targeting debug is on.

## [1.8.29] - 2026-06-06

### Fixed
- **Elementor popups:** Remove theme-location template_id filter that prevented blocked popups from loading; keep JS/CSS guards for blocked IDs only.
- **i18n:** Load all suite textdomains on `init` priority -1; satellites queue via `plugins_loaded` priority 6.

## [1.8.28] - 2026-06-06

### Fixed
- **Elementor popups:** Stop flash-then-hide; patch runtime in `wp_head`; skip geo-blocked popup templates at theme location; trust server `rwgc_show` for allowed popups.
- **i18n:** Defer Elementor control registration to `init` priority 20.

## [1.8.27] - 2026-06-06

### Fixed
- **Elementor popups:** Stop calling `document.disable()` on every hide (was blocking geo-matched popups from triggering).

## [1.8.26] - 2026-06-06

### Fixed
- **Elementor popups (close):** On dismiss, call Elementor `document.disable()` so timing triggers stop re-opening; resolve popup ID from modal; close capture runs `forceClosePopup()`.

## [1.8.25] - 2026-06-06

### Fixed
- **Critical:** Fix PHP parse error in Elementor popup script. Load suite textdomains at `init` priority -1.

## [1.8.24] - 2026-06-06

### Changed
- **Targeting rules admin:** Separate portable rule library from builder-attached rules; source labels Elementor / Gutenberg / Geo Core / Geo Commerce; deep-link edit actions.

## [1.8.23] - 2026-06-06

### Fixed
- **Elementor popups (close fix):** Patch each popup document's `showModal` and modal `hide`; listen for `elementor/popup/show|hide` on `elementorFrontend.elements.$document`.

## [1.8.22] - 2026-06-06

### Fixed
- **Elementor popups:** Respect visitor dismiss (session) so geo-allowed popups do not immediately re-open after close.

## [1.8.21] - 2026-06-06

### Changed
- **Release workflow:** Document single-push releases (`main` + tag); CI tests on pull requests only.

## [1.8.20] - 2026-06-06

### Added
- **MaxMind in Integrations:** New **Integrations → System services → MaxMind (GeoLite2)** screen for credentials, download/refresh, manual upload, cache clear, and visitor tests.
- **Admin IA:** Removed MaxMind controls from Settings and legacy Tools.

## [1.8.19] - 2026-06-06

### Changed
- **Country picker UX:** Elementor widgets/sections use SELECT2 country control; Gutenberg post panel uses search-and-add combobox + chip list.

## [1.8.18] - 2026-06-06

### Changed
- **Targeting conformity:** Shared `RWGC_Surface_Settings` and `RWGC_Elementor_Geo_Controls`; all surfaces route through `RWGC_Targeting_Surface_Evaluator`.

## [1.8.0] - 2026-06-06

### Added
- **Page Version URL:** Branded `/_gc/{version-name}` routes on existing pages for portable targeting.

## [1.7.0] - 2026-06-06

### Added
- **Phase 2:** Targeting section hub; visibility rules library (`rwgc_visibility_rule` CPT); unified rule builder; Commerce portable rules integration.

## [1.5.0] - 2026-06-06

### Added
- **Platform UX:** ReactWoo Geo app shell — six goal sections, collapsed wp-admin flyout, live sync topbar, `rw_geo_register_app_route()`.

## [1.3.0] - 2026-06-06

### Added
- **Geo Suite shell (MVP):** Suite Home, Getting Started, workflow launchers, variant creation flow, activity log.

## [1.0.0] - TBD

### Note
- Public **1.0.0** target; current stable development line is **1.8.x** (near RC).

## [0.1.0] - 2026-06-06

### Added
- Initial beta: MaxMind detection, shortcodes, REST location, Gutenberg block, Elementor baseline, page variant routing.

---

Older readme changelog entries that are not repeated in the current `readme.txt` remain in the Git history of that file.
