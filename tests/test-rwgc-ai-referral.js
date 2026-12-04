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
	hosts: { 'chatgpt.com': 'chatgpt', 'claude.ai': 'claude', 'perplexity.ai': 'perplexity' },
	apps: { 'com.openai.chatgpt': 'chatgpt' },
	utm_sources: { 'chatgpt.com': 'chatgpt', perplexity: 'perplexity' },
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
