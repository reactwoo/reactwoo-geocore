/**
 * Post geo editor: legacy hide must stay hide when split-mode meta is empty.
 */
'use strict';

const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(path.join(__dirname, '../assets/js/rwgc-post-geo-editor.js'), 'utf8');

function assert(condition, message) {
	if (!condition) {
		throw new Error(message);
	}
}

const start = src.indexOf('function isHideMode');
const end = src.indexOf('function PostGeoPanel');
assert(start !== -1 && end > start, 'legacy mode resolver is missing');

const resolvePostGeoMode = new Function(
	src.slice(start, end) + '\nreturn resolvePostGeoMode;'
)();

assert(resolvePostGeoMode('', 'hide', false) === 'hide_if', 'empty split mode should keep legacy hide');
assert(resolvePostGeoMode('show_if', 'hide', false) === 'hide_if', 'defaulted show_if should not override legacy hide');
assert(resolvePostGeoMode('hide_if', 'show', true) === 'hide_if', 'explicit split hide stays hide');
assert(resolvePostGeoMode('show_if', 'hide', true) === 'show_if', 'explicit split show stays show');
assert(resolvePostGeoMode('', 'show', false) === 'show_if', 'legacy show stays show');

console.log('post geo editor legacy hide: ok');
