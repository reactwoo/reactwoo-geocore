# AI assistant referral targeting (Core, free)

Show or hide content depending on whether the visit arrived from an AI assistant such as ChatGPT, Claude or Perplexity.

## What counts as an AI referral

A visit counts only when **this request** carries the signal:

1. `utm_source` is a known AI tag (for example `chatgpt.com`, `perplexity`), or
2. the `Referer` header (in the browser, `document.referrer`) is a known AI assistant host or Android app.

A known `utm_source` wins over the referrer; an unknown one (`newsletter`) does not stop the referrer check.

Not AI referrals, on purpose: Google, Bing, DuckDuckGo and other search engines (even when they show AI answers), social networks, and a search URL that merely contains an assistant's name. Look-alike hosts (`chatgpt.com.evil.example`, `notchatgpt.com`) do not match.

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
- `tests/Targeting/RWGCAiReferralCacheTest.php`: server vs fragment directives; nothing varies a cache by referrer.
- `tests/Targeting/RWGCAiReferralVendorTest.php`: drift guard.
- `tests/Targeting/RWGCAiReferralJsParityTest.php` and `tests/test-rwgc-ai-referral.js`: the browser classifier agrees with PHP on every catalogue entry and common URL variants.
