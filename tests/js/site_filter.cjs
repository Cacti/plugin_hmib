/*
 * Exercises the Fleet Dashboard Sites filter in js/hmib_dashboard.js: the
 * All Sites (-1) rules and that the dashboard reloads once per change, with
 * core's select2 "N Selected" widget, with jquery.multiselect and with the
 * native select. jQuery is replaced by a stub that models only what the
 * filter uses. Exits non-zero on failure.
 */
'use strict';

const path   = require('path');
const assert = require('assert');

let site;

/* A <select multiple> with the filter's options and recorded handlers. */
function makeSelect(widget, selected) {
	const options = ['-1', '0', '7', '9'].map((value) => ({value: value, selected: selected.indexOf(value) > -1}));

	return {
		widget:   widget,
		options:  options,
		handlers: {},
		triggers: [],
		widgetCalls: [],
		val: () => options.filter((o) => o.selected).map((o) => o.value)
	};
}

function wrap(s) {
	const api = {
		length: 1,
		val: () => s.val(),
		hasClass: (name) => s.widget === name,
		data: (key) => (key === 'select2' ? {results: {setClasses: () => s.triggers.push('setClasses')}} : key),
		find: () => ({each: (fn) => s.options.forEach((o) => fn.call(o))}),
		off: () => api,
		on: (name, handler) => {
			s.handlers[name.split('.')[0]] = handler;

			return api;
		},
		trigger: (name) => {
			s.triggers.push(name);

			return api;
		},
		multiselect: (opts) => {
			s.widgetCalls.push(opts);

			return api;
		}
	};

	return api;
}

global.$ = function(arg) {
	if (arg === '#site.hmibSiteFilter') {
		return wrap(site);
	}

	// $(option) inside find('option').each()
	return {prop: (name, value) => { arg[name] = value; }};
};

global.$.fn = {};

/* Run deferred callbacks at once so each step can be checked in order. */
global.setTimeout = (fn) => fn();

const {hmibSiteFilterValue, hmibSiteFilterResolve, hmibSiteFilterInit} = require(path.join(__dirname, '..', '..', 'js', 'hmib_dashboard.js'));

function pick(value) {
	site.options.forEach((o) => {
		if (o.value === value) {
			o.selected = !o.selected;
		}
	});
}

// The value sent to the server.
assert.strictEqual(hmibSiteFilterValue([]), '-1');
assert.strictEqual(hmibSiteFilterValue(['-1']), '-1');
assert.strictEqual(hmibSiteFilterValue(['0', '9']), '0,9');
assert.strictEqual(hmibSiteFilterValue(null), '-1');

// The All Sites rules.
assert.deepStrictEqual(hmibSiteFilterResolve(['-1', '7', '9'], '-1'), ['-1']);
assert.deepStrictEqual(hmibSiteFilterResolve(['-1', '7'], '7'), ['7']);
assert.deepStrictEqual(hmibSiteFilterResolve(['7'], null), ['7']);
assert.deepStrictEqual(hmibSiteFilterResolve([], null), ['-1']);
assert.deepStrictEqual(hmibSiteFilterResolve(null, ''), ['-1']);

// Core's select2: rules on select/unselect, one reload when the menu closes.
let reloads = [];

site = makeSelect('select2-multi-count', ['-1']);
hmibSiteFilterInit((value) => reloads.push(value));

pick('7');
site.handlers['select2:select']({params: {data: {id: 7}}});
assert.deepStrictEqual(site.val(), ['7']);
assert.deepStrictEqual(site.triggers, ['change', 'setClasses']);

pick('0');
site.handlers['select2:select']({params: {data: {id: '0'}}});
assert.deepStrictEqual(site.val(), ['0', '7']);

site.handlers['select2:close']();
site.handlers['select2:close']();
assert.deepStrictEqual(reloads, ['0,7']);

pick('-1');
site.handlers['select2:select']({params: {data: {id: '-1'}}});
assert.deepStrictEqual(site.val(), ['-1']);

pick('-1');
site.handlers['select2:unselect']({params: {data: {id: '-1'}}});
assert.deepStrictEqual(site.val(), ['-1']);

site.handlers['select2:close']();
assert.deepStrictEqual(reloads, ['0,7', '-1']);
assert.strictEqual(site.widgetCalls.length, 0);

// jquery.multiselect without its header.
reloads = [];
global.$.fn.multiselect = function() {};
site = makeSelect('multiselect', ['-1']);
hmibSiteFilterInit((value) => reloads.push(value));

const opts = site.widgetCalls[0];

assert.strictEqual(opts.header, false);
assert.strictEqual(opts.noneSelectedText, 'noneText');

pick('9');
opts.click({}, {value: '9', checked: true});
assert.deepStrictEqual(site.val(), ['9']);
assert.strictEqual(site.widgetCalls[1], 'refresh');

pick('9');
opts.click({}, {value: '9', checked: false});
assert.deepStrictEqual(site.val(), ['-1']);

opts.close();
assert.deepStrictEqual(reloads, []);

pick('0');
opts.click({}, {value: '0', checked: true});
opts.close();
assert.deepStrictEqual(reloads, ['0']);

// The native select.
reloads = [];
delete global.$.fn.multiselect;
site = makeSelect('', ['-1']);
hmibSiteFilterInit((value) => reloads.push(value));

pick('7');
site.handlers.change();
assert.deepStrictEqual(site.val(), ['7']);
assert.deepStrictEqual(reloads, ['7']);

// Ctrl/Cmd-clicking All Sites while a site is selected clears the site.
pick('-1');
site.handlers.change();
assert.deepStrictEqual(site.val(), ['-1']);
assert.deepStrictEqual(reloads, ['7', '-1']);

// Ctrl/Cmd-clicking a site while All Sites is selected clears All Sites.
pick('9');
site.handlers.change();
assert.deepStrictEqual(site.val(), ['9']);
assert.deepStrictEqual(reloads, ['7', '-1', '9']);

console.log('site filter: All Sites rules and reloads passed');
