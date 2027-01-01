/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Renders the Device Dashboard toolbar and a card in headless Chromium with the
 * Midwinter (light and dark) and Paper-plane stylesheets of a Cacti checkout
 * plus this plugin's css/, and checks the contrast of the card tools, the drag
 * handle, the Poll Now icon and the Device status badges:
 *   node theme_contrast.cjs <cacti>/include
 * Icons need 3:1 and badge text 4.5:1 (WCAG 2.1 AA). Exits 77 when Playwright
 * or the themes are missing or Chromium cannot be started, and 1 on failure.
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

const inc = process.argv[2] || '';
const css = path.join(__dirname, '../../css');

for (const theme of ['midwinter', 'paper-plane']) {
	if (!fs.existsSync(path.join(inc, 'themes', theme, 'main.css'))) {
		console.log('The Cacti checkout has no ' + theme + ' theme');
		process.exit(77);
	}
}

const statuses = ['deviceUp', 'deviceDown', 'deviceRecovering', 'deviceError', 'deviceUnknown', 'deviceDisabled'];
const badges = (where) => '<table class="hmibDashTable hmibDashKv"><tbody>'
	+ statuses.map((s) => '<tr><th>Status</th><td><span class="deviceStatus ' + s + '" data-probe="' + s + where + '">' + s.replace('device', '') + '</span></td></tr>').join('')
	+ '</tbody></table>';
const body = '<div id="cactiContent" class="cactiContent"><div id="navigation_right" class="cactiConsoleContentArea"><div id="main">'
	+ '<div id="hmib_dashboard_toolbar" class="ccToolbar"><div class="hmibPollNow"><button type="button" id="hmib_dashboard_poll" class="ui-button ui-corner-all ui-widget"><i class="fas fa-satellite-dish"></i> Poll Now</button></div>'
	+ '<button type="button" id="hmib_dashboard_refresh_now" class="ccTool hmibDashRefreshNow"><i class="fas fa-sync-alt"></i></button></div>'
	+ '<div id="hmib_dashboard" class="ccGrid"><div class="ccCard ccW4" id="card"><div class="ccCardHeader"><h3 class="ccTitle">System</h3><button type="button" class="ccDrag"><i class="fas fa-bars"></i></button>'
	+ '<span class="ccTools"><button type="button" class="ccTool" data-tool="maximize"><i class="fas fa-window-maximize"></i></button><button type="button" class="ccTool" data-tool="refresh"><i class="fas fa-sync-alt"></i></button></span></div>'
	+ '<div class="ccCardBody">' + badges('') + '</div></div></div></div></div></div>'
	// The maximized card: jQuery UI moves the dialog under <body>, on the theme's dialog surface.
	+ '<div class="ui-dialog ui-widget ui-widget-content"><div id="hmib_dashboard_dialog" class="hmibDashDialog ui-dialog-content ui-widget-content">'
	+ '<div class="ccDialogBody">' + badges(' in the dialog') + '</div></div></div>';

async function measure(page) {
	return page.evaluate(() => {
		const parse = (c) => {
			let m = c.match(/^rgba?\(([^)]+)\)/);
			if (m) {
				const p = m[1].split(/[ ,\/]+/).filter(Boolean).map(Number);
				return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1];
			}
			m = c.match(/^color\(srgb ([^)]+)\)/);
			if (m) {
				const p = m[1].split(/[ \/]+/).filter(Boolean).map(Number);
				return [p[0] * 255, p[1] * 255, p[2] * 255, p.length > 3 ? p[3] : 1];
			}
			return null;
		};
		const over = (top, bottom) => {
			const a = top[3];
			return [0, 1, 2].map((i) => top[i] * a + bottom[i] * (1 - a)).concat([1]);
		};
		const bgOf = (el) => {
			const chain = [];
			for (let e = el; e; e = e.parentElement) chain.unshift(e);
			let bg = [255, 255, 255, 1];
			for (const e of chain) {
				const s = getComputedStyle(e);
				const img = s.backgroundImage.match(/gradient\((?:[^,]*deg,|to [^,]*,)?\s*(rgba?\([^)]*\)|color\([^)]*\))/);
				if (img) bg = over(parse(img[1]), bg);
				const c = parse(s.backgroundColor);
				if (c) bg = over(c, bg);
			}
			return bg;
		};
		const lum = (c) => {
			const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
			return 0.2126 * f(c[0]) + 0.7152 * f(c[1]) + 0.0722 * f(c[2]);
		};
		const ratio = (a, b) => { const x = lum(a), y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
		const probe = (label, el, min) => {
			const bg = bgOf(el);
			const fg = over(parse(getComputedStyle(el).color), bg);
			return {label, min, fg: fg.slice(0, 3).map(Math.round).join(','), bg: bg.slice(0, 3).map(Math.round).join(','), ratio: Math.round(ratio(fg, bg) * 100) / 100};
		};
		const out = [];
		out.push(probe('the drag handle', document.querySelector('.ccDrag i'), 3));
		out.push(probe('a card tool', document.querySelector('.ccCard .ccTool i'), 3));
		out.push(probe('the toolbar Refresh', document.querySelector('#hmib_dashboard_refresh_now i'), 3));
		out.push(probe('the Poll Now icon', document.querySelector('#hmib_dashboard_poll i'), 3));
		document.querySelectorAll('[data-probe]').forEach((el) => out.push(probe('the ' + el.dataset.probe + ' badge', el, 4.5)));
		return out;
	});
}

(async () => {
	let browser;

	// Playwright without its browser cannot render: that is a skip, not a contrast failure.
	try {
		browser = await chromium.launch(process.env.CHROMIUM_PATH ? {executablePath: process.env.CHROMIUM_PATH} : {});
	} catch (error) {
		console.log('Chromium cannot be started: ' + String(error.message).split('\n')[0]);
		process.exit(77);
	}

	const failures = [];

	for (const [theme, mode] of [['midwinter', 'light'], ['midwinter', 'dark'], ['paper-plane', '']]) {
		const page = await browser.newPage({viewport: {width: 1200, height: 900}});

		await page.goto('file://' + __dirname + '/');
		await page.setContent('<!DOCTYPE html><html' + (mode ? ' data-theme-color="' + mode + '"' : '') + '><head></head><body>' + body + '</body></html>');

		// The order of html_common_header(), then hmib.php's own sheets.
		const sheets = ['jquery-ui.css', 'default/style.css', 'main.css'].map((file) => path.join(inc, 'themes', theme, file))
			.concat([path.join(inc, 'fa/css/all.css'), ...['cards.css', 'card-widgets.css'].map((file) => fs.existsSync(path.join(inc, 'css', file)) ? path.join(inc, 'css', file) : path.join(css, file))])
			.filter((file) => fs.existsSync(file))
			.concat([path.join(css, 'hmib.css'), path.join(css, theme + '.css')]);

		// The sheets @import their parts by relative URL, so load them from their files.
		for (const sheet of sheets) {
			await page.addStyleTag({url: 'file://' + sheet});
		}

		for (const result of await measure(page)) {
			if (result.ratio < result.min) {
				failures.push(theme + (mode ? ' ' + mode : '') + ': ' + result.label + ' has a contrast of ' + result.ratio + ':1 (' + result.fg + ' on ' + result.bg + '), less than ' + result.min + ':1');
			}
		}

		await page.close();
	}

	await browser.close();

	assert.deepStrictEqual(failures, []);
})().catch((error) => {
	console.error(error);
	process.exit(1);
});
