# AI assistant referral targeting (Core, free)

Show or hide content depending on whether the visit arrived from an AI assistant such as ChatGPT, Claude, Perplexity, Grok or DeepSeek.

## What counts as an AI referral

A visit counts only when **this request** carries the signal:

1. `utm_source` is a known AI tag (for example `chatgpt.com`, `perplexity`, `grok`, `deepseek`), or
2. the `Referer` header (in the browser, `document.referrer`) is a known AI assistant host, a path-qualified host, or an Android app.

A known `utm_source` wins over the referrer; an unknown one (`newsletter`) does not stop the referrer check.

Not AI referrals, on purpose: Google, Bing, DuckDuckGo and other search engines (even when they show AI answers), social networks, and a search URL that merely contains an assistant's name. Look-alike hosts (`chatgpt.com.evil.example`, `notchatgpt.com`) do not match. Plain `x.com` is not Grok; only `grok.com` and the Grok surface on X (`x.com/i/grok`, including deeper paths such as `/i/grok/share/...`) count. `deepseek.com` is the company site, not an assistant surface; only `chat.deepseek.com` counts as DeepSeek.

OpenAI documents that ChatGPT appends `utm_source=chatgpt.com` on referral URLs. No official automatic `utm_source` is documented for Grok or DeepSeek; the short tags `grok` and `deepseek` are accepted when a site owner or tool uses them.

The referrer and `utm_source` are claims by the visitor's browser or the link. Many assistants and in-app browsers strip both, so this is a lower bound.

### What it never reads

`rwgc_st` and `rwgc_ft` (the attribution cookies, one-month lifetime) are **not** read. A visitor who arrived from a ChatGPT link last week and returns directly today is not an AI visitor today. Geo Core's other attribution behaviour is unchanged.

### Remembering for the visit (opt-in)

Off by default. **Settings → General → AI referral → "Remember an AI assistant referral for the rest of the visit"** keeps one assistant key (for example `claude`) in a session cookie, `rwgc_air`, so later pages in the same visit still match. The cookie holds nothing else, is HttpOnly and `SameSite=Lax`, and is not set when:

- the visitor sends Global Privacy Control (`Sec-GPC: 1`), or
- the `rwgc_context_attribution_should_persist` filter returns false (use it from a consent plugin), or
- `rwgc_ai_referral_persist` returns false.

A stored value is accepted only if it is an assistant the catalogue knows. The current request's own signal always beats the stored one.

## Using it

Visibility rules → condition **AI assistant referral**: pick one or more assistants, or **Any AI assistant**. Operators are "is any of" and "is none of". An empty list means any AI assistant. A visit with no AI signal never matches "is any of" and always matches "is none of".

Portable JSON: `{ "type": "ai_referral", "operator": "in", "value": ["chatgpt", "claude"] }` (`"any"` is the preset for every assistant).

Snapshot keys for satellites: `ai_referral` (assistant key or empty) and `ai_referral_via` (`utm_source`, `referrer`, `app`, or empty). Capability ID: `traffic.ai_referral`.

## Page caches

The referral belongs to one landing request, so a full-page cache cannot be keyed on it (the `Referer` differs for almost every visitor). Geo Core does **not** vary a full-page cache by referrer. It reuses the A/B setting, **Settings → General → A/B cache** (`ab_cache_mode`):

| Mode | What a page with an AI referral rule does |
| --- | --- |
| **Server** (default) | Rendered for this visitor's own referral. The response is sent `Cache-Control: private, no-store`, `DONOTCACHEPAGE` is defined and LiteSpeed's `litespeed_control_set_nocache` runs, so no cache stores one visitor's version for another. Only pages that evaluate an AI referral rule are affected; every other page stays cacheable. |
| **Fragment** | The page stays cacheable and is rendered once for everyone as "no AI referral" (the server-side snapshot value is empty by design, so a cached copy can never carry a per-visitor result). `assets/js/rwgc-ai-referral.js` (same-site, no network request) classifies the landing in the browser from `document.referrer` and `utm_source` using the same catalogue, then sets `<html data-rwgc-ai-referral="chatgpt" class="rwgc-ai-referral rwgc-ai-referral--chatgpt">`, fires a `rwgc:ai-referral` event (`detail: { assistant, via }`) and sets `window.rwgcAiReferralState`. |

### Caches that strip `utm_*` (known limitation)

Some cache layers remove `utm_*` from the query string **before PHP runs**: LiteSpeed Cache "Drop Query String" (`CacheKeyModify -qs:utm*` in `.htaccess`), some CDN and security rules. WordPress then never sees `utm_source`, so a server-side rule cannot match on it. The `Referer` header is not affected. This was found on staging: `/page/?utm_source=chatgpt.com` stayed hidden while a `chatgpt.com` Referer matched.

What Geo Core does about it:

- **Server mode.** A page that evaluates an AI referral rule is already `private, no-store`, so it can carry per-request content. On such a page `assets/js/rwgc-ai-referral.js` (`mode: "server"`) compares `utm_source` in the browser with what the server saw. If the browser sees a known AI `utm_source` and the server did not see the same one, the script reloads the page **once** with `rwgc_air_utm=<normalised value>`. The server reads that parameter exactly like `utm_source`, **only when it saw no `utm_source` itself**, and only for that request. The name does not start with `utm`, so those cache settings leave it alone.
  - It never reloads twice (no reload when the parameter is already present) and uses no network request.
  - It never writes a cookie. The server writes the opt-in `rwgc_air` cookie, so Global Privacy Control and the consent filters apply in one place.
  - It removes the parameter from the address bar afterwards (`history.replaceState`).
  - The visitor may see the default content for a moment before the reload. A page that is not cacheable pays one extra request for these visits only.
  - The value is a claim by the link, exactly like `utm_source`. A visitor who types `?rwgc_air_utm=chatgpt.com` gets the same content `?utm_source=chatgpt.com` would give them.
- **Fragment mode.** The browser already reads `utm_source` from the address bar, so nothing changes: the page stays cached and the script marks the document.
- **If a layer strips `rwgc_air_utm` too**, the rule falls back to the referrer. The script does not retry.
- **Pages without an AI referral rule** are untouched: no script, no header, still cacheable.

The script is not enqueued while the block, shortcode or Elementor widget renders. From WordPress 6.9, `WP_Block::render` restores the script queue when a dynamic block (including Geo Content) returns empty HTML, which is exactly the first view of a Server-mode rule when `utm_source` never reached PHP. `note_dependency()` sets a flag instead, and `wp_footer` (priority 1, before the typical script print at 20) enqueues the file if a rule ran on the page.

In Fragment mode the server never shows "AI-only" rule content (it renders the default experience for everybody); use the attribute, class or event for client-side tweaks such as showing a banner. Do not put private content in cached HTML that CSS merely hides.

Rule evaluation in admin, REST, AJAX and WP-CLI never marks a response.

`rwgc_ai_referral_cache_mode` filters the mode for this feature only.

## Library

Classification uses the shared AI detection library vendored under the private namespace `ReactWoo\GeoCore\Vendor\AiDetect` in `includes/vendor/ai-detect/`. Do not edit those files.

```
# regenerate from a checkout of the AI Insights repository
php scripts/vendor-ai-detect.php --source=/path/to/reactwoo-ai-insights/lib/ai-detect
# compare with the source
php scripts/vendor-ai-detect.php --source=/path/to/reactwoo-ai-insights/lib/ai-detect --check
# offline drift guard (no source needed; PHPUnit runs it in CI)
php scripts/vendor-ai-detect.php --verify
```

`VENDORED.json` records a SHA-256 for every vendored file. A hand edit, an extra or missing file, or any use of the shared (un-prefixed) namespace fails `--verify` and `RWGCAiReferralVendorTest`.

## Tests

- `tests/Targeting/RWGCAiReferralTest.php`: classification, false positives, no cookie unless opted in, persistence rules, provider, targeting rule.
- `tests/Targeting/RWGCAiReferralCacheTest.php`: server vs fragment directives; script configuration; nothing varies a cache by referrer.
- `tests/Targeting/RWGCAiReferralVendorTest.php`: drift guard.
- `tests/Targeting/RWGCAiReferralJsParityTest.php` and `tests/test-rwgc-ai-referral.js`: the browser classifier agrees with PHP on every catalogue entry and common URL variants; the server-mode reclassification (reload once, never twice, no cookie).
