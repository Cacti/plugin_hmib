/*
 * Chooses a card in the 'Add a card' list of the dashboards. Cacti 1.2 turns
 * the list into a select2, which announces a choice with a jQuery event; the
 * card controller listens for the browser's own change event and must see each
 * choice once. jQuery is replaced by a stub that models only what is used.
 * Exits non-zero on failure.
 */
'use strict';

const path   = require('path');
const assert = require('assert');

const handlers = new Map();

/* Like jQuery: a browser event reaches the handlers wrapped, with originalEvent. */
global.$ = (element) => ({
	off(name) {
		element.removeEventListener('change', handlers.get(name));
		handlers.delete(name);

		return this;
	},
	on(name, handler) {
		const listener = (event) => handler.call(element, event.jquery ? {} : {originalEvent: event});

		handlers.set(name, listener);
		element.addEventListener('change', listener);

		return this;
	},
	// A jQuery trigger runs the jQuery handlers only
	trigger() {
		handlers.forEach((listener) => listener({jquery: true}));
	}
});

const bridge = require(path.join(__dirname, '..', '..', 'js/hmib_dashboard.js')).hmibDashBridgeAddSelect;

assert.strictEqual(typeof bridge, 'function', 'bridge exported');

const select = new EventTarget();
let chosen   = [];

/* The controller in js/cards.js reads the value and resets the list. */
select.addEventListener('change', () => {
	if (select.value !== '') {
		chosen.push(select.value);
	}

	select.value = '';
});

// A dashboard that is drawn again sets the bridge up again
bridge(select);
bridge(select);

select.value = 'cpu';
global.$(select).trigger('change');
assert.deepStrictEqual(chosen, ['cpu'], 'a choice in select2 reaches the controller once');

chosen       = [];
select.value = 'memory';
select.dispatchEvent(new Event('change'));
assert.deepStrictEqual(chosen, ['memory'], 'a choice in a plain list is not repeated');

assert.doesNotThrow(() => bridge(null), 'a page without the list');

console.log('ok');
