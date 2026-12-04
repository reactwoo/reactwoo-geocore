/**
 * Geo Core: classify the landing page's AI referral in the browser (fragment cache mode).
 *
 * Reads only document.referrer and the utm_source query value of this page view, using the catalogue localized as
 * rwgcAiReferral.catalogue. It makes no network request. It marks the document and fires an event:
 *   <html data-rwgc-ai-referral="chatgpt" class="rwgc-ai-referral rwgc-ai-referral--chatgpt">
 *   document 'rwgc:ai-referral' event, detail { assistant, via }
 *   window.rwgcAiReferralState = { assistant, via }
 * Persistence across page views is opt-in: when rwgcAiReferral.persist is true the assistant key (one word) is kept
 * in the session cookie rwgcAiReferral.cookie. Global Privacy Control turns persistence off.
 */
(function (root) {
	'use strict';

	function normaliseUtm(raw) {
		var s = String(raw == null ? '' : raw).trim().toLowerCase();
		if (!s) {
			return '';
		}
		if (s.length > 100) {
			return '';
		}
		s = s.replace(/^https?:\/\//, '');
		s = s.replace(/^www\./, '');
		s = s.replace(/[\/?#].*$/, '');
		return s;
	}

	function parseReferrer(raw) {
		var s = String(raw == null ? '' : raw).trim();
		if (!s || s.length > 2048) {
			return null;
		}
		var m = /^([a-z][a-z0-9+.-]*):\/\/([^\/?#@]*@)?([^\/?#:]+)/i.exec(s);
		if (!m) {
			return null;
		}
		var scheme = m[1].toLowerCase();
		var host = m[3].toLowerCase().replace(/\.$/, '');
		if (scheme === 'android-app') {
			return { scheme: scheme, host: host };
		}
		if (scheme !== 'http' && scheme !== 'https') {
			return null;
		}
		return { scheme: scheme, host: host };
	}

	function has(map, key) {
		return Object.prototype.hasOwnProperty.call(map || {}, key);
	}

	/**
	 * Same order as the PHP classifier: known utm_source, then referrer host (walking up parent domains), then app.
	 */
	function classify(catalogue, referrer, utmSource) {
		var cat = catalogue || {};
		var utm = normaliseUtm(utmSource);
		if (utm && has(cat.utm_sources, utm)) {
			return { assistant: cat.utm_sources[utm], via: 'utm_source' };
		}
		var parts = parseReferrer(referrer);
		if (!parts) {
			return null;
		}
		if (parts.scheme === 'android-app') {
			return has(cat.apps, parts.host) ? { assistant: cat.apps[parts.host], via: 'app' } : null;
		}
		var host = parts.host;
		while (host) {
			if (has(cat.hosts, host)) {
				return { assistant: cat.hosts[host], via: 'referrer' };
			}
			var dot = host.indexOf('.');
			if (dot === -1) {
				break;
			}
			host = host.slice(dot + 1);
		}
		return null;
	}

	function readCookie(doc, name) {
		var parts = String(doc.cookie || '').split('; ');
		for (var i = 0; i < parts.length; i++) {
			var eq = parts[i].indexOf('=');
			if (eq > 0 && parts[i].slice(0, eq) === name) {
				return decodeURIComponent(parts[i].slice(eq + 1));
			}
		}
		return '';
	}

	function writeCookie(doc, name, value, secure) {
		doc.cookie = name + '=' + encodeURIComponent(value) + '; path=/; SameSite=Lax' + (secure ? '; Secure' : '');
	}

	function queryParam(search, key) {
		var re = new RegExp('[?&]' + key + '=([^&#]*)');
		var m = re.exec(search || '');
		if (!m) {
			return '';
		}
		try {
			return decodeURIComponent(m[1].replace(/\+/g, ' '));
		} catch (e) {
			return '';
		}
	}

	function knownAssistant(catalogue, key) {
		var groups = ['hosts', 'apps', 'utm_sources'];
		for (var g = 0; g < groups.length; g++) {
			var map = (catalogue || {})[groups[g]] || {};
			for (var k in map) {
				if (has(map, k) && map[k] === key) {
					return true;
				}
			}
		}
		return false;
	}

	function run(w, config) {
		var doc = w.document;
		var cat = config.catalogue || {};
		var hit = classify(cat, doc.referrer, queryParam(w.location && w.location.search, 'utm_source'));
		var gpc = !!(w.navigator && w.navigator.globalPrivacyControl);
		var persist = !!config.persist && !gpc;
		var assistant = hit ? hit.assistant : '';
		var via = hit ? hit.via : '';

		if (hit && persist) {
			writeCookie(doc, config.cookie, assistant, !!config.secure);
		} else if (!hit && persist) {
			var stored = readCookie(doc, config.cookie).replace(/[^a-z0-9_\-]/g, '');
			if (stored && knownAssistant(cat, stored)) {
				assistant = stored;
				via = 'remembered';
			}
		}

		var state = { assistant: assistant, via: via };
		w.rwgcAiReferralState = state;
		if (assistant) {
			var root = doc.documentElement;
			root.setAttribute('data-rwgc-ai-referral', assistant);
			root.className += ' rwgc-ai-referral rwgc-ai-referral--' + assistant;
		}
		if (typeof w.CustomEvent === 'function') {
			doc.dispatchEvent(new w.CustomEvent('rwgc:ai-referral', { detail: state }));
		}
		return state;
	}

	var api = { classify: classify, normaliseUtm: normaliseUtm, parseReferrer: parseReferrer, run: run };
	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	}
	var cfg = root && root.rwgcAiReferral;
	if (cfg && root.document) {
		run(root, cfg);
	}
})(typeof window !== 'undefined' ? window : globalThis);
