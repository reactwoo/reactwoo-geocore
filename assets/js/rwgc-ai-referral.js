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
 *
 * Server cache mode (rwgcAiReferral.mode === 'server'): the server rendered this page for the request it saw. Cache
 * layers that drop utm_* from the query string (LiteSpeed "Drop Query String") hide utm_source from PHP, so the page
 * may have been rendered as "no AI referral" for a visit that carries a known utm_source. This script then reloads the
 * page once with rwgcAiReferral.param (default rwgc_air_utm) set to the same utm_source value, which the server reads
 * exactly like utm_source. It reloads at most once (never when the parameter is already present), never writes a cookie
 * (the server does, subject to Global Privacy Control and consent filters), and removes the parameter from the address
 * bar afterwards. The page is already private, no-store in this mode.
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
		var rest = s.slice(m[0].length);
		var path = '/';
		if (rest.charAt(0) === '/') {
			var end = rest.search(/[?#]/);
			path = (end === -1 ? rest : rest.slice(0, end)).toLowerCase();
			if (path.length > 1) {
				path = path.replace(/\/+$/, '');
			}
		}
		return { scheme: scheme, host: host, path: path };
	}

	function has(map, key) {
		return Object.prototype.hasOwnProperty.call(map || {}, key);
	}

	/**
	 * Same order as the PHP classifier: known utm_source, then path-qualified hosts, then referrer host
	 * (walking up parent domains), then an android-app referrer.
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
		var pathHit = matchPathRule(cat.paths, parts.host, parts.path);
		if (pathHit) {
			return pathHit;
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

	function hostIsOrSubdomainOf(host, ruleHost) {
		return host === ruleHost || host.slice(-(ruleHost.length + 1)) === '.' + ruleHost;
	}

	function pathHasPrefix(path, prefix) {
		if (prefix === '/') {
			return true;
		}
		return path === prefix || path.indexOf(prefix + '/') === 0;
	}

	/**
	 * Path-qualified host rules such as x.com/i/grok. Plain x.com does not match.
	 */
	function matchPathRule(paths, host, path) {
		if (!paths || !host) {
			return null;
		}
		for (var key in paths) {
			if (!has(paths, key)) {
				continue;
			}
			var slash = key.indexOf('/');
			if (slash <= 0) {
				continue;
			}
			var ruleHost = key.slice(0, slash).toLowerCase();
			var rulePath = '/' + key.slice(slash).replace(/^\/+/, '');
			if (!hostIsOrSubdomainOf(host, ruleHost)) {
				continue;
			}
			if (pathHasPrefix(path, rulePath)) {
				return { assistant: paths[key], via: 'referrer' };
			}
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
		var groups = ['hosts', 'apps', 'utm_sources', 'paths'];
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

	function removeParam(search, key) {
		var kept = String(search || '').replace(/^\?/, '').split('&').filter(function (pair) {
			return pair !== '' && pair.split('=')[0] !== key;
		});
		return kept.length ? '?' + kept.join('&') : '';
	}

	function markDocument(doc, assistant) {
		if (assistant) {
			var el = doc.documentElement;
			el.setAttribute('data-rwgc-ai-referral', assistant);
			el.className += ' rwgc-ai-referral rwgc-ai-referral--' + assistant;
		}
	}

	/**
	 * Server cache mode. Returns the state plus whether a reload was requested.
	 */
	function runServer(w, config) {
		var doc = w.document;
		var cat = config.catalogue || {};
		var param = config.param || 'rwgc_air_utm';
		var search = (w.location && w.location.search) || '';
		var seen = config.server || {};
		var state = { assistant: String(seen.assistant || ''), via: String(seen.via || '') };
		var mirrored = queryParam(search, param) !== '';
		// Only utm_source is reclassified here: the server receives the Referer header, it cannot lose that one.
		var hit = classify(cat, '', queryParam(search, 'utm_source'));
		var reload = false;

		if (hit && !mirrored && !(state.via === 'utm_source' && state.assistant === hit.assistant)) {
			var value = normaliseUtm(queryParam(search, 'utm_source'));
			var loc = w.location;
			var next = (loc.pathname || '/') + (search ? search + '&' : '?') + param + '=' + encodeURIComponent(value) + (loc.hash || '');
			reload = true;
			w.rwgcAiReferralState = state;
			if (typeof loc.replace === 'function') {
				loc.replace(next);
			}
			return { assistant: state.assistant, via: state.via, reload: true };
		}

		if (mirrored && w.history && typeof w.history.replaceState === 'function') {
			var loc2 = w.location;
			try {
				w.history.replaceState(null, '', (loc2.pathname || '/') + removeParam(search, param) + (loc2.hash || ''));
			} catch (e) {
				// Leave the address bar as it is.
			}
		}
		w.rwgcAiReferralState = state;
		markDocument(doc, state.assistant);
		if (typeof w.CustomEvent === 'function') {
			doc.dispatchEvent(new w.CustomEvent('rwgc:ai-referral', { detail: state }));
		}
		return { assistant: state.assistant, via: state.via, reload: reload };
	}

	function run(w, config) {
		if (config && config.mode === 'server') {
			return runServer(w, config);
		}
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

	var api = { classify: classify, normaliseUtm: normaliseUtm, parseReferrer: parseReferrer, run: run, runServer: runServer };
	if (typeof module === 'object' && module.exports) {
		module.exports = api;
	}
	var cfg = root && root.rwgcAiReferral;
	if (cfg && root.document) {
		run(root, cfg);
	}
})(typeof window !== 'undefined' ? window : globalThis);
