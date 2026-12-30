/*
 * Exercises the query builder of the lists, js/filter-builder.js, in headless
 * Chromium with the jQuery, jQuery UI and time picker of a Cacti checkout:
 *   node filter_builder.cjs <cacti>/include/js
 * Exits 77 when Playwright is not installed, and non-zero on failure.
 */
'use strict';

const fs     = require('fs');
const path   = require('path');
const assert = require('assert');

let chromium;

try {
	chromium = require('playwright').chromium;
} catch (error) {
	console.log('Playwright is not installed');
	process.exit(77);
}

const text   = {type: 'string', operators: ['contains', '=', '!='], choices: [], suggest: false};
const config = {
	action: 'running',
	view: 'running',
	query: '',
	fields: {
		device: {...text, label: 'Device', operators: ['contains']},
		process: {...text, label: 'Process', suggest: true},
		device_id: {...text, label: 'Device ID', type: 'integer', operators: ['=', '>']},
		status: {...text, label: 'Status', type: 'choice', operators: ['=', '!='], choices: [['1', 'Running'], ['2', '<b>Runnable</b>']]},
		time: {...text, label: 'Time', type: 'date', operators: ['last', '>=']}
	},
	presets: {last: [['3600', '1 hour'], ['604800', '1 week']], during: [['this_day', 'Today']]},
	saved: {7: {name: 'Mine', query: {version: 1, conditions: [{join: 'AND', negative: false, field: 'device', operator: 'contains', value: 'mine'}]}, global: false, default: true}, 8: {name: 'All', query: '', global: true, default: false}},
	admin: false,
	labels: {save: 'Save', delete: 'Delete', cancel: 'Cancel', name: 'Name', default: 'Default', global: 'Global', failed: 'Failed', operators: {contains: 'contains', '=': '=', '>=': '>=', last: 'in the last', 'NOT contains': 'does not contain', 'NOT last': 'not in the last'}, save_button: 'Save', show: 'Edit', hide: 'Collapse', nothing: 'No conditions', and: 'AND', or: 'OR', not: 'NOT', group: 'Group', match: 'Match', exclude: 'Exclude', too_long: 'Too long'}
};

const row = (field, operator, value, join = 'AND', negative = false) => ({join, negative, field, operator, value});

/* A wide list scrolls by itself: the page, and so the button of the builder, stays on the screen. */
async function layout() {
	const browser = await chromium.launch(process.env.CHROMIUM_PATH ? {executablePath: process.env.CHROMIUM_PATH} : {});

	for (const width of [412, 980, 1400]) {
		const page = await browser.newPage({viewport: {width, height: 800}});

		await page.setContent('<div style="overflow: hidden"><div id="main" style="display: table; width: 100%"><div class="cactiTable" style="display: table; width: 100%"><form id="hmib_search_form" class="hmibSearchPanel"><button type="button" id="hmib_search_toggle">Edit filters</button><div class="hmibSearchSaved"></div></form></div>'
			+ '<div class="cactiTable" id="list" style="width: 100%"><table style="width: 100%"><tr><td><div style="width: 1600px">wide</div></td></tr></table></div></div></div>');
		await page.addStyleTag({path: path.join(__dirname, '../../css/hmib.css')});

		const [right, scrolls] = await page.evaluate(() => [
			document.querySelector('#hmib_search_toggle').getBoundingClientRect().right,
			document.querySelector('#list').scrollWidth > document.querySelector('#list').clientWidth
		]);

		assert.ok(right <= width, 'the button ends at ' + right + ' on a screen of ' + width);
		assert.ok(scrolls, 'the list does not scroll at ' + width);
		await page.close();
	}

	await browser.close();
}

async function run(widgets) {
	const browser = await chromium.launch(process.env.CHROMIUM_PATH ? {executablePath: process.env.CHROMIUM_PATH} : {});
	const page    = await browser.newPage();
	const errors  = [];

	page.setDefaultTimeout(5000);

	page.on('pageerror', (error) => errors.push(error.message));

	await page.setContent('<form id="hmib_search_form"><button type="button" id="hmib_search_toggle"><span></span><i></i></button><div id="hmib_search_summary"></div><div id="hmib_search_content"><div id="hmib_search"></div></div><div id="hmib_search_error"></div>'
		+ '<div class="hmibSearchOption"><select id="rows"><option value="-1">Default</option><option value="30">30</option></select><select id="view"><option>events</option><option>alarms</option></select></div><select id="saved"><option value="">None</option><option value="7">Mine</option><option value="8">All</option></select>'
		+ '<button type="button" id="search_save">Save</button><button type="button" id="search_delete">Delete</button>'
		+ '<button id="go">Search</button><button type="button" id="search_clear">Clear</button></form><a class="hmibStatusFilter" href="#" data-status="2">x</a>');

	for (const file of ['jquery.js', 'jquery-ui.js', 'jquery.timepicker.js'].concat(widgets)) {
		await page.addScriptTag({path: path.join(process.argv[2], file)});
	}

	await page.evaluate((config) => {
		window.loaded = [];
		window.loadPageNoHeader = (url) => window.loaded.push(url);
		$('#hmib_search').attr('data-config', JSON.stringify(config));
	}, config);
	await page.addScriptTag({path: path.join(__dirname, '../../js/filter-builder.js')});
	// A page of Cacti brings new elements; these stay, so their handlers go.
	const init = (saved = '') => page.evaluate((saved) => {
		$('#hmib_search_form').add('#hmib_search_form *').off();
		$('#saved').val(saved);
		hmibSearch.init();
	}, saved);

	await init();

	const load      = (conditions) => page.evaluate((query) => hmibSearch.load(query), conditions ? {version: 1, conditions} : '');
	const serialize = async () => {
		const query = await page.evaluate(() => hmibSearch.serialize());

		return query ? JSON.parse(query).conditions : query;
	};
	const loaded = () => page.evaluate(() => window.loaded.splice(0));
	// The rows are drawn again after the event, so the answer waits for that.
	const settled = () => page.evaluate(() => new Promise((resolve) => setTimeout(resolve, 10)));
	const click   = async (selector) => {
		await page.click(selector);
		await settled();
	};
	const pick = async (selector, value) => {
		await page.evaluate(([selector, value]) => {
			$(selector).val(value).trigger('change');
		}, [selector, value]);
		await settled();
	};

	// The builder starts open, here without storage to remember it, and folds to the search in words.
	const folded = () => page.evaluate(() => [$('#hmib_search_content').is(':visible'), $('#hmib_search_toggle').attr('aria-expanded'), $('#hmib_search_toggle span').text(), $('#hmib_search_summary:visible').text()]);

	assert.deepStrictEqual(await folded(), [true, 'true', 'Collapse', '']);
	await page.click('#hmib_search_toggle');
	assert.deepStrictEqual(await folded(), [false, 'false', 'Edit', 'No conditions']);
	await load([row('device', 'contains', 'web', 'AND', true), row('status', '=', '2', 'OR'), {join: 'AND', negative: true, rows: [row('time', 'last', '3600')]}]);
	await page.click('#hmib_search_toggle');
	assert.deepStrictEqual(await folded(), [true, 'true', 'Collapse', '']);
	await page.click('#hmib_search_toggle');
	assert.strictEqual((await folded())[3], 'Device does not contain "web" OR Status = <b>Runnable</b> AND NOT (Time in the last 1 hour)');

	// A value that is missing unfolds it.
	await load([row('device_id', '=', 'x')]);
	assert.strictEqual(await serialize(), null);
	assert.strictEqual((await folded())[0], true);
	await load();

	// An untouched builder is a search for everything.
	assert.strictEqual(await serialize(), '');

	// Every connector adds its row.
	await page.fill('.hmibSearchText', 'web');
	await click('.hmibSearchAdd >> nth=0');
	await page.fill('.hmibSearchText >> nth=1', 'a');
	await click('.hmibSearchAdd >> nth=1');
	await page.fill('.hmibSearchText >> nth=2', 'b');
	await click('.hmibSearchAdd >> nth=2');
	await page.fill('.hmibSearchText >> nth=3', 'c');
	await click('.hmibSearchAdd >> nth=3');
	await page.fill('.hmibSearchGroup .hmibSearchText', 'd');
	assert.deepStrictEqual(await serialize(), [
		row('device', 'contains', 'web'), row('device', 'contains', 'a'), row('device', 'contains', 'b', 'OR'), row('device', 'contains', 'c', 'AND', true),
		{join: 'AND', negative: false, rows: [row('device', 'contains', 'd')]}
	]);

	// The remove buttons take their own row; the last leaves an empty one.
	await click('.hmibSearchRemove >> nth=1');
	assert.strictEqual((await serialize()).length, 4);
	await load([row('process', '=', 'x')]);
	await click('.hmibSearchRemove');
	assert.strictEqual(await serialize(), '');

	// A stored search comes back as it was.
	const stored = [row('process', '=', "o'neil <img src=x onerror=window.hacked=1>"), {join: 'OR', negative: true, rows: [row('device_id', '>', '5'), row('status', '=', '2', 'OR')]}];

	await load(stored);
	assert.deepStrictEqual(await serialize(), stored);
	assert.strictEqual(await page.evaluate(() => window.hacked), undefined);
	assert.strictEqual(await page.locator('#hmib_search img, #hmib_search option b').count(), 0);
	await load([row('device_id', '=', '5')]);

	// A new field starts over; a choice and a preset have a value at once, a gone one is kept.
	await pick('.hmibSearchRow select:first', 'status');
	assert.deepStrictEqual(await serialize(), [row('status', '=', '1')]);
	await pick('.hmibSearchRow select:first', 'time');
	assert.deepStrictEqual(await serialize(), [row('time', 'last', '3600')]);
	await pick('.hmibSearchRow select:eq(1)', 'NOT last');
	assert.deepStrictEqual(await serialize(), [row('time', 'last', '3600', 'AND', true)]);
	await pick('.hmibSearchRow select:eq(1)', '>=');
	assert.strictEqual(await serialize(), null);
	await page.fill('.hmibSearchText', '2026-01-31 10:00');
	assert.deepStrictEqual(await serialize(), [row('time', '>=', '2026-01-31 10:00')]);
	await load([row('status', '=', '99')]);
	assert.deepStrictEqual(await serialize(), [row('status', '=', '99')]);

	// The connector and the group's own choice are read from their selects.
	await load([row('device', 'contains', 'a'), {join: 'AND', negative: false, rows: [row('device', 'contains', 'b')]}]);
	await pick('.hmibSearchGroupRow > .hmibSearchConnector select', 'OR');
	await pick('.hmibSearchGroupRow > div:eq(1) select', '1');
	assert.deepStrictEqual((await serialize())[1], {join: 'OR', negative: true, rows: [row('device', 'contains', 'b')]});

	// A value that is missing or no number stops the search.
	await load([row('device_id', '=', '')]);
	assert.strictEqual(await serialize(), null);
	await page.fill('.hmibSearchText', '1e3');
	await page.click('#go');
	assert.deepStrictEqual(await loaded(), []);

	// Go sends the search and the other options, from the first page.
	await page.fill('.hmibSearchText', '49');
	await page.press('.hmibSearchText', 'Enter');
	const [url] = await loaded();
	const sent  = new URL(url, 'http://cacti/').searchParams;

	assert.deepStrictEqual(JSON.parse(sent.get('query')).conditions, [row('device_id', '=', '49')]);
	assert.deepStrictEqual([sent.get('action'), sent.get('page'), sent.get('rows'), sent.get('header')], ['running', '1', '-1', 'false']);

	// A search too long for an address is refused, not cut.
	await load([row('device', 'contains', 'é'.repeat(1100))]);
	await page.evaluate(() => hmibSearch.apply());
	assert.deepStrictEqual(await loaded(), []);
	assert.strictEqual(await page.textContent('#hmib_search_error'), 'Too long');

	// Nor is it saved, as it could never be chosen.
	await page.evaluate(() => $('#hmib_search_error').text(''));
	await page.click('#search_save');
	assert.strictEqual(await page.locator('.hmibSearchDialog').count(), 0);
	assert.strictEqual(await page.textContent('#hmib_search_error'), 'Too long');

	// A search is not changed by opening it: "not changed since" is no such change, not some earlier change.
	const negated = [row('time', '>=', '2026-01-01', 'AND', true), row('device_id', '=', '4', 'OR', true)];

	await load(negated);
	assert.deepStrictEqual(await serialize(), negated);
	assert.strictEqual(await page.locator('.hmibSearchRow').first().locator('option:checked').nth(1).textContent(), 'NOT >=');
	await page.evaluate(() => $('#hmib_search_toggle').trigger('click'));
	assert.strictEqual((await folded())[3], 'Time NOT >= "2026-01-01" OR Device ID NOT = "4"');
	await page.evaluate(() => $('#hmib_search_toggle').trigger('click'));
	await load();

	// Another view gets no search that its fields may not know.
	await pick('#view', 'alarms');
	assert.deepStrictEqual(await loaded(), ['hmib.php?action=running&page=1&view=alarms&header=false']);

	// Clear stays on the view: core's clear would unset it too, so a view is reset instead.
	await page.click('#search_clear');
	assert.deepStrictEqual(await loaded(), ['hmib.php?action=running&reset=1&view=alarms&header=false']);

	// A list without views clears.
	const view = await page.evaluateHandle(() => $('#view').detach());
	await init();
	await page.click('#search_clear');
	assert.deepStrictEqual(await loaded(), ['hmib.php?action=running&clear=true&header=false']);
	await page.evaluate((view) => view.appendTo('.hmibSearchOption'), view);
	await init();

	// A status pill narrows the search, whatever it was, and only runs once per page.
	await load([row('device', 'contains', 'a'), row('device', 'contains', 'b', 'OR')]);
	await init();
	await load([row('device', 'contains', 'a'), row('device', 'contains', 'b', 'OR'), row('status', '=', '1')]);
	await page.click('.hmibStatusFilter');
	const pill = await loaded();

	assert.strictEqual(pill.length, 1);
	assert.deepStrictEqual(JSON.parse(new URL(pill[0], 'http://cacti/').searchParams.get('query')).conditions, [
		{join: 'AND', negative: false, rows: [row('device', 'contains', 'a'), row('device', 'contains', 'b', 'OR')]}, row('status', '=', '2')
	]);

	// A saved search is listed at once. Save starts with what was chosen, and shows a refusal.
	const answer = (value) => page.evaluate((value) => {
		window.posted = [];
		window.csrfMagicToken = 'token';
		$.post = (url, data) => {
			window.posted.push(data);

			return value ? $.Deferred().resolve(value) : $.Deferred().reject();
		};
	}, value);

	// Without the stylesheet of jQuery UI, the dialog covers its own buttons.
	const dialog = (index) => page.evaluate((index) => $('.ui-dialog-buttonset button').eq(index).trigger('click'), index);

	await pick('#saved', '7');
	const picked = new URL((await loaded())[0], 'http://cacti/').searchParams;

	assert.deepStrictEqual(JSON.parse(picked.get('query')).conditions, [row('device', 'contains', 'mine')]);
	assert.strictEqual(picked.get('saved'), '7');
	await pick('#rows', '30');
	assert.strictEqual(new URL((await loaded())[0], 'http://cacti/').searchParams.get('saved'), null);
	await answer({error: '<b>No</b>'});
	await page.click('#search_save');
	assert.strictEqual(await page.inputValue('.hmibSearchDialog [name=name]'), 'Mine');
	assert.strictEqual(await page.locator('.hmibSearchDialog [name=global]').count(), 0);
	await page.fill('.hmibSearchDialog [name=name]', 'Other');
	await page.press('.hmibSearchDialog [name=name]', 'Enter');
	assert.strictEqual(await page.textContent('.hmibSearchProblem'), '<b>No</b>');
	await answer(null);
	await dialog(0);
	assert.strictEqual(await page.textContent('.hmibSearchProblem'), 'Failed');
	assert.deepStrictEqual(await loaded(), []);
	await answer({ok: true});
	await dialog(0);
	const [posted] = await page.evaluate(() => window.posted);

	assert.deepStrictEqual([posted.action, posted.view, posted.name, posted.default, posted.global, posted.__csrf_magic], ['search_save', 'running', 'Other', 'on', '', 'token']);
	assert.deepStrictEqual(JSON.parse(posted.query).conditions, [row('device', 'contains', 'mine')]);
	assert.strictEqual(await page.locator('.hmibSearchDialog').count(), 0);
	assert.strictEqual((await loaded()).length, 1);

	// Delete asks first, and is not offered for what the user may not delete.
	assert.strictEqual(await page.locator('#search_delete').isVisible(), false);
	await init('8');
	assert.strictEqual(await page.locator('#search_delete').isVisible(), false);
	await init('7');
	await answer({ok: true});
	await page.click('#search_delete');
	await dialog(1);
	assert.deepStrictEqual(await page.evaluate(() => window.posted), []);
	await page.click('#search_delete');
	await dialog(0);
	assert.deepStrictEqual(await page.evaluate(() => window.posted), [{__csrf_magic: 'token', action: 'search_delete', id: '7'}]);

	assert.deepStrictEqual(errors, []);
	await browser.close();
}

(async () => {
	await layout();

	// Cacti with select2 where the checkout has it, and Cacti 1.2.31 and older with jQuery UI only.
	await run([]);

	if (fs.existsSync(path.join(process.argv[2], 'select2.js'))) {
		await run(['select2.js']);
	}
})().catch((error) => {
	console.error(error);
	process.exit(1);
});
