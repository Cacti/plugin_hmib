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
		any: {...text, label: 'Any Text', operators: ['contains']},
		process: {...text, label: 'Process', suggest: true},
		device_id: {...text, label: 'Device ID', type: 'integer', operators: ['=', '>']},
		status: {...text, label: 'Status', type: 'choice', operators: ['=', '!='], choices: [['1', 'Running'], ['2', '<b>Runnable</b>']]},
		time: {...text, label: 'Time', type: 'date', operators: ['last', '>=']}
	},
	presets: {last: [['3600', '1 hour'], ['604800', '1 week']], during: [['this_day', 'Today']]},
	labels: {operators: {}, and: 'AND', or: 'OR', not: 'NOT', group: 'Group', match: 'Match', exclude: 'Exclude', too_long: 'Too long'}
};

const row = (field, operator, value, join = 'AND', negative = false) => ({join, negative, field, operator, value});

async function run(widgets) {
	const browser = await chromium.launch(process.env.CHROMIUM_PATH ? {executablePath: process.env.CHROMIUM_PATH} : {});
	const page    = await browser.newPage();
	const errors  = [];

	page.on('pageerror', (error) => errors.push(error.message));

	await page.setContent('<form id="hmib_search_form"><div id="hmib_search"></div><div id="hmib_search_error"></div>'
		+ '<div class="hmibSearchOption"><select id="rows"><option value="-1">Default</option><option value="30">30</option></select><select id="view"><option>events</option><option>alarms</option></select></div>'
		+ '<button id="refresh">Go</button><button type="button" id="clear">Clear</button></form><a class="hmibStatusFilter" href="#" data-status="2">x</a>');

	for (const file of ['jquery.js', 'jquery-ui.js', 'jquery.timepicker.js'].concat(widgets)) {
		await page.addScriptTag({path: path.join(process.argv[2], file)});
	}

	await page.evaluate((config) => {
		window.loaded = [];
		window.loadPageNoHeader = (url) => window.loaded.push(url);
		$('#hmib_search').attr('data-config', JSON.stringify(config));
	}, config);
	await page.addScriptTag({path: path.join(__dirname, '../../js/filter-builder.js')});
	await page.evaluate(() => hmibSearch.init());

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
		row('any', 'contains', 'web'), row('any', 'contains', 'a'), row('any', 'contains', 'b', 'OR'), row('any', 'contains', 'c', 'AND', true),
		{join: 'AND', negative: false, rows: [row('any', 'contains', 'd')]}
	]);

	// The remove buttons take their own row; the last leaves an empty one.
	await click('.hmibSearchRemove >> nth=1');
	assert.strictEqual((await serialize()).length, 4);
	await load([row('process', '=', 'x')]);
	await click('.hmibSearchRemove');
	assert.strictEqual(await serialize(), '');

	// A stored search comes back as it was; a negated comparison as its opposite.
	const stored = [row('process', '=', "o'neil <img src=x onerror=window.hacked=1>"), {join: 'OR', negative: true, rows: [row('device_id', '>', '5'), row('status', '=', '2', 'OR')]}];

	await load(stored);
	assert.deepStrictEqual(await serialize(), stored);
	assert.strictEqual(await page.evaluate(() => window.hacked), undefined);
	assert.strictEqual(await page.locator('#hmib_search img, #hmib_search option b').count(), 0);
	await load([row('device_id', '=', '5', 'AND', true)]);
	assert.deepStrictEqual(await serialize(), [row('device_id', '!=', '5')]);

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
	await load([row('any', 'contains', 'a'), {join: 'AND', negative: false, rows: [row('any', 'contains', 'b')]}]);
	await pick('.hmibSearchGroupRow > .hmibSearchConnector select', 'OR');
	await pick('.hmibSearchGroupRow > div:eq(1) select', '1');
	assert.deepStrictEqual((await serialize())[1], {join: 'OR', negative: true, rows: [row('any', 'contains', 'b')]});

	// A value that is missing or no number stops the search.
	await load([row('device_id', '=', '')]);
	assert.strictEqual(await serialize(), null);
	await page.fill('.hmibSearchText', '1e3');
	await page.click('#refresh');
	assert.deepStrictEqual(await loaded(), []);

	// Go sends the search and the other options, from the first page.
	await page.fill('.hmibSearchText', '49');
	await page.press('.hmibSearchText', 'Enter');
	const [url] = await loaded();
	const sent  = new URL(url, 'http://cacti/').searchParams;

	assert.deepStrictEqual(JSON.parse(sent.get('query')).conditions, [row('device_id', '=', '49')]);
	assert.deepStrictEqual([sent.get('action'), sent.get('page'), sent.get('rows'), sent.get('header')], ['running', '1', '-1', 'false']);

	// A search too long for an address is refused, not cut.
	await load([row('any', 'contains', 'é'.repeat(1100))]);
	await page.evaluate(() => hmibSearch.apply());
	assert.deepStrictEqual(await loaded(), []);
	assert.strictEqual(await page.textContent('#hmib_search_error'), 'Too long');

	// Another view gets no search that its fields may not know.
	await pick('#view', 'alarms');
	assert.deepStrictEqual(await loaded(), ['hmib.php?action=running&page=1&view=alarms&header=false']);

	await page.click('#clear');
	assert.deepStrictEqual(await loaded(), ['hmib.php?action=running&clear=true&header=false']);

	// A status pill narrows the search, whatever it was, and only runs once per page.
	await load([row('any', 'contains', 'a'), row('any', 'contains', 'b', 'OR')]);
	await page.evaluate(() => hmibSearch.init());
	await load([row('any', 'contains', 'a'), row('any', 'contains', 'b', 'OR'), row('status', '=', '1')]);
	await page.click('.hmibStatusFilter');
	const pill = await loaded();

	assert.strictEqual(pill.length, 1);
	assert.deepStrictEqual(JSON.parse(new URL(pill[0], 'http://cacti/').searchParams.get('query')).conditions, [
		{join: 'AND', negative: false, rows: [row('any', 'contains', 'a'), row('any', 'contains', 'b', 'OR')]}, row('status', '=', '2')
	]);

	assert.deepStrictEqual(errors, []);
	await browser.close();
}

(async () => {
	// Cacti with select2 where the checkout has it, and Cacti 1.2.31 and older with jQuery UI only.
	await run([]);

	if (fs.existsSync(path.join(process.argv[2], 'select2.js'))) {
		await run(['select2.js']);
	}
})().catch((error) => {
	console.error(error);
	process.exit(1);
});
