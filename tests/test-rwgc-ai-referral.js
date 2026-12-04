/**
 * Browser classifier for AI referrals (fragment cache mode).
 *
 * Usage: node tests/test-rwgc-ai-referral.js [parity.json]
 * With a parity file (written by PHPUnit), the JS classifier must agree with the PHP classifier on every case.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const api = require(path.join(__dirname, '../assets/js/rwgc-ai-referral.js'));

function assert(cond, msg) {
	if (!cond) {
		throw new Error(msg);
	}
}

const catalogue = {
	hosts: { 'chatgpt.com': 'chatgpt', 'claude.ai': 'claude', 'perplexity.ai': 'perplexity', 'grok.com': 'grok', 'chat.deepseek.com': 'deepseek' },
	apps: { 'com.openai.chatgpt': 'chatgpt' },
	utm_sources: { 'chatgpt.com': 'chatgpt', perplexity: 'perplexity', grok: 'grok', deepseek: 'deepseek' },
	paths: { 'x.com/i/grok': 'grok' },
};

function fakeWindow(opts) {
	const attrs = {};
	const events = [];
	const doc = {
		referrer: opts.referrer || '',
		cookie: opts.cookie || '',
		documentElement: {
			className: '',
			setAttribute: (k, v) => { attrs[k] = v; },
		},
		dispatchEvent: (e) => { events.push(e); },
	};
	const written = [];
	Object.defineProperty(doc, 'cookie', {
		get: () => opts.cookie || '',
		set: (v) => { written.push(v); },
	});
	return {
		win: {
			document: doc,
			location: { search: opts.search || '' },
			navigator: { globalPrivacyControl: !!opts.gpc },
			CustomEvent: function (name, init) { this.type = name; this.detail = init.detail; },
		},
		attrs,
		events,
		written,
		doc,
	};
}

// classify
assert(api.classify(catalogue, 'https://chatgpt.com/c/1', '').assistant === 'chatgpt', 'referrer host');
assert(api.classify(catalogue, 'https://www.claude.ai/x', '').assistant === 'claude', 'www parent walk');
assert(api.classify(catalogue, '', 'perplexity').via === 'utm_source', 'utm');
assert(api.classify(catalogue, 'https://claude.ai/', 'chatgpt.com').assistant === 'chatgpt', 'utm wins');
assert(api.classify(catalogue, 'android-app://com.openai.chatgpt', '').via === 'app', 'app');
assert(api.classify(catalogue, 'https://www.google.com/search?q=chatgpt.com', '') === null, 'google is not AI');
assert(api.classify(catalogue, 'https://chatgpt.com.evil.example/', '') === null, 'suffix lookalike');
assert(api.classify(catalogue, 'https://notchatgpt.com/', '') === null, 'prefix lookalike');
assert(api.classify(catalogue, 'chatgpt.com', '') === null, 'not a URL');
assert(api.classify(catalogue, '', 'newsletter') === null, 'unknown utm');
assert(api.classify(catalogue, '', 'constructor') === null, 'prototype keys are not utm values');
assert(api.classify(catalogue, 'https://constructor/', '') === null, 'prototype keys are not hosts');
assert(api.classify(catalogue, 'https://__proto__/', '') === null, '__proto__ host');
assert(api.classify(catalogue, 'https://grok.com/', '').assistant === 'grok', 'grok.com host');
assert(api.classify(catalogue, 'https://x.com/i/grok', '').assistant === 'grok', 'x.com/i/grok path');
assert(api.classify(catalogue, 'https://www.x.com/i/grok/share/1', '').assistant === 'grok', 'www.x.com deeper path');
assert(api.classify(catalogue, 'https://x.com/i/grok?ref=1', '').assistant === 'grok', 'x.com/i/grok with query');
assert(api.classify(catalogue, 'https://x.com/', '') === null, 'plain x.com is not Grok');
assert(api.classify(catalogue, 'https://x.com/home', '') === null, 'x.com home is not Grok');
assert(api.classify(catalogue, 'https://x.com/i/grokbot', '') === null, 'x.com/i/grokbot is not Grok');
assert(api.classify(catalogue, 'https://chat.deepseek.com/', '').assistant === 'deepseek', 'deepseek chat host');
assert(api.classify(catalogue, 'https://deepseek.com/', '') === null, 'deepseek.com company site is not the assistant');
assert(api.classify(catalogue, '', 'grok').assistant === 'grok', 'utm grok');
assert(api.classify(catalogue, '', 'deepseek').assistant === 'deepseek', 'utm deepseek');
assert(api.classify(catalogue, '', 'x.com') === null, 'utm x.com is not Grok');
assert(api.classify({}, 'https://chatgpt.com/', '') === null, 'empty catalogue');
assert(api.classify(null, 'https://chatgpt.com/', '') === null, 'null catalogue');

// run: marks the document and fires the event, writes no cookie unless opted in
let f = fakeWindow({ referrer: 'https://claude.ai/chat', search: '' });
let st = api.run(f.win, { catalogue, persist: false, cookie: 'rwgc_air', secure: true });
assert(st.assistant === 'claude' && st.via === 'referrer', 'run state');
assert(f.attrs['data-rwgc-ai-referral'] === 'claude', 'data attribute');
assert(/rwgc-ai-referral--claude/.test(f.doc.documentElement.className), 'class');
assert(f.events.length === 1 && f.events[0].type === 'rwgc:ai-referral', 'event');
assert(f.written.length === 0, 'no cookie without opt-in');
assert(f.win.rwgcAiReferralState.assistant === 'claude', 'global state');

f = fakeWindow({ referrer: '', search: '?utm_source=chatgpt.com&x=1' });
st = api.run(f.win, { catalogue, persist: false });
assert(st.assistant === 'chatgpt' && st.via === 'utm_source', 'utm from location.search');

f = fakeWindow({ referrer: 'https://www.google.com/' });
st = api.run(f.win, { catalogue, persist: false });
assert(st.assistant === '' && !f.attrs['data-rwgc-ai-referral'], 'non-AI leaves the document alone');
assert(f.events.length === 1, 'event still fires so listeners can react to "no AI"');

// opt-in persistence
f = fakeWindow({ referrer: 'https://claude.ai/' });
api.run(f.win, { catalogue, persist: true, cookie: 'rwgc_air', secure: true });
assert(f.written.length === 1 && /^rwgc_air=claude; path=\/; SameSite=Lax; Secure$/.test(f.written[0]), 'cookie shape: ' + f.written[0]);

f = fakeWindow({ referrer: '', cookie: 'a=b; rwgc_air=perplexity' });
st = api.run(f.win, { catalogue, persist: true, cookie: 'rwgc_air' });
assert(st.assistant === 'perplexity' && st.via === 'remembered', 'remembered');

f = fakeWindow({ referrer: '', cookie: 'rwgc_air=perplexity' });
st = api.run(f.win, { catalogue, persist: false, cookie: 'rwgc_air' });
assert(st.assistant === '', 'cookie ignored without opt-in');

f = fakeWindow({ referrer: '', cookie: 'rwgc_air=evil' });
st = api.run(f.win, { catalogue, persist: true, cookie: 'rwgc_air' });
assert(st.assistant === '', 'unknown remembered value ignored');

f = fakeWindow({ referrer: 'https://claude.ai/', gpc: true });
st = api.run(f.win, { catalogue, persist: true, cookie: 'rwgc_air' });
assert(st.assistant === 'claude' && f.written.length === 0, 'GPC: still classified, never persisted');

f = fakeWindow({ referrer: '', cookie: 'rwgc_st=%7B%22source%22%3A%22chatgpt.com%22%7D; rwgc_ft=chatgpt.com' });
st = api.run(f.win, { catalogue, persist: true, cookie: 'rwgc_air' });
assert(st.assistant === '', 'attribution cookies are never read');

// server cache mode: utm_source hidden from PHP by a cache layer
function fakeServerWindow(opts) {
	const f = fakeWindow(opts);
	f.replaced = [];
	f.states = [];
	f.win.location = {
		pathname: opts.pathname || '/page/',
		search: opts.search || '',
		hash: opts.hash || '',
		replace: (u) => { f.replaced.push(u); },
	};
	f.win.history = { replaceState: (a, b, u) => { f.states.push(u); } };
	return f;
}
const srv = (seen) => ({ mode: 'server', catalogue, persist: false, cookie: 'rwgc_air', param: 'rwgc_air_utm', server: seen });

// server saw nothing, browser sees a known utm_source: reload once with the mirror parameter
f = fakeServerWindow({ search: '?utm_source=chatgpt.com', hash: '#top' });
st = api.run(f.win, srv({ assistant: '', via: '' }));
assert(st.reload === true && f.replaced.length === 1, 'reloads when the server could not see utm_source');
assert(f.replaced[0] === '/page/?utm_source=chatgpt.com&rwgc_air_utm=chatgpt.com#top', 'mirror url: ' + f.replaced[0]);
assert(f.written.length === 0, 'server mode never writes the cookie');

f = fakeServerWindow({ search: '?foo=1&utm_source=WWW.ChatGPT.com' });
api.run(f.win, srv({ assistant: '', via: '' }));
assert(f.replaced[0] === '/page/?foo=1&utm_source=WWW.ChatGPT.com&rwgc_air_utm=chatgpt.com', 'normalised mirror value: ' + f.replaced[0]);

f = fakeServerWindow({ search: '?utm_source=chatgpt.com&x=%3Cscript%3E' });
api.run(f.win, srv({ assistant: '', via: '' }));
assert(f.replaced.length === 1 && /rwgc_air_utm=chatgpt\.com$/.test(f.replaced[0]), 'only the normalised assistant value is mirrored');

// loop guard: the mirror parameter is already present, even though the server still saw nothing
f = fakeServerWindow({ search: '?utm_source=chatgpt.com&rwgc_air_utm=chatgpt.com' });
st = api.run(f.win, srv({ assistant: '', via: '' }));
assert(st.reload === false && f.replaced.length === 0, 'never reloads twice');

// the server did see the same utm_source (no cache layer in the way): nothing to do
f = fakeServerWindow({ search: '?utm_source=chatgpt.com' });
st = api.run(f.win, srv({ assistant: 'chatgpt', via: 'utm_source' }));
assert(st.reload === false && f.replaced.length === 0 && st.assistant === 'chatgpt', 'no reload when the server saw it');
assert(f.attrs['data-rwgc-ai-referral'] === 'chatgpt', 'document marked from the server state');

// the server matched through the mirror parameter: mark the document and tidy the address bar
f = fakeServerWindow({ search: '?utm_source=chatgpt.com&rwgc_air_utm=chatgpt.com&keep=1' });
st = api.run(f.win, srv({ assistant: 'chatgpt', via: 'utm_source' }));
assert(st.reload === false && f.replaced.length === 0, 'second load does not reload');
assert(f.states.length === 1 && f.states[0] === '/page/?utm_source=chatgpt.com&keep=1', 'mirror removed from address bar: ' + f.states[0]);

// the real utm_source differs from what the server saw (it saw a referrer): reload to let utm win, like PHP does
f = fakeServerWindow({ search: '?utm_source=perplexity' });
st = api.run(f.win, srv({ assistant: 'claude', via: 'referrer' }));
assert(st.reload === true, 'utm_source beats a referrer match');

// not AI: unknown utm_source, no utm_source, referrer only. No reload.
f = fakeServerWindow({ search: '?utm_source=newsletter' });
st = api.run(f.win, srv({ assistant: '', via: '' }));
assert(st.reload === false && f.replaced.length === 0, 'unknown utm_source never reloads');
f = fakeServerWindow({ search: '', referrer: 'https://chatgpt.com/' });
st = api.run(f.win, srv({ assistant: 'chatgpt', via: 'referrer' }));
assert(st.reload === false && f.replaced.length === 0 && st.assistant === 'chatgpt', 'referrer matches are the server\'s business');
f = fakeServerWindow({ search: '?rwgc_air_utm=newsletter' });
st = api.run(f.win, srv({ assistant: '', via: '' }));
assert(st.reload === false && st.assistant === '', 'junk mirror value does nothing');

// GPC changes nothing about reclassification and nothing is persisted
f = fakeServerWindow({ search: '?utm_source=chatgpt.com', gpc: true });
st = api.run(f.win, Object.assign(srv({ assistant: '', via: '' }), { persist: true }));
assert(f.written.length === 0, 'GPC / persist flag: the script never writes the cookie in server mode');

// fragment mode still behaves as before when mode is absent or "fragment"
f = fakeWindow({ referrer: '', search: '?utm_source=chatgpt.com' });
st = api.run(f.win, { mode: 'fragment', catalogue, persist: false });
assert(st.assistant === 'chatgpt' && !('reload' in st), 'fragment mode unchanged');

// parity with PHP
const parity = process.argv[2];
if (parity) {
	const data = JSON.parse(fs.readFileSync(parity, 'utf8'));
	let n = 0;
	data.cases.forEach((c) => {
		const got = api.classify(data.catalogue, c.referrer, c.utm);
		const gotAssistant = got ? got.assistant : null;
		const gotVia = got ? got.via : null;
		assert(gotAssistant === c.assistant && gotVia === c.via, 'parity: ' + JSON.stringify(c) + ' got ' + JSON.stringify(got));
		n++;
	});
	assert(n === data.cases.length && n > 40, 'parity cases ran: ' + n);
}

console.log('OK rwgc-ai-referral browser classifier' + (parity ? ' (PHP parity)' : ''));
