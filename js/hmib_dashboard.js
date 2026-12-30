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
 * Host MIB dashboard adapter for the shared card chrome (js/cards.js). One
 * factory (hmibDashInit) wires either dashboard - the per-device Host Dashboard
 * or the OS-type-scoped Fleet (Summary) Dashboard - to the CactiCards
 * controller, which owns drag/keyboard reorder and the per-card tools. The
 * factory maps the adapter hooks to hmib's endpoints and adds hmib's extras:
 * sortable card tables, a scope picker, the auto-refresh interval and a manual
 * refresh-all. Card markup uses the shared .cc* contract and the card bodies
 * the shared .cc* chart primitives.
 */

/* Named navigation callback for the device picker. The select2 drop_callback
 * invokes this by name on selection (no change event on older Cacti), so it
 * must stay global for executeFunctionByName(). */
function hmibDashboardNavigate() {
	var host = document.getElementById('hmib_dashboard_host');

	if (host && host.value) {
		window.location = 'hmib.php?action=dashboard&device=' + encodeURIComponent(host.value);
	}
}

/* Make a container's sortable headers focusable and screen-reader friendly. */
function hmibDashPrepSortHeaders(container) {
	if (!container) {
		return;
	}

	container.querySelectorAll('th.hmibDashSortable').forEach(function(th) {
		if (!th.hasAttribute('tabindex')) {
			th.setAttribute('tabindex', '0');
		}
		th.setAttribute('role', 'button');
		if (!th.hasAttribute('aria-sort')) {
			th.setAttribute('aria-sort', 'none');
		}
	});
}

/* Sort a card table by the clicked column header, toggling asc/desc. Numeric
 * columns (data-sort="num") sort by the cell's data-sort-value when present. */
function hmibDashSortTable(th) {
	var table = th.closest('table');
	if (!table) {
		return;
	}

	var tbody = table.tBodies[0];
	if (!tbody) {
		return;
	}

	var headers = Array.prototype.slice.call(th.parentNode.children);
	var index = headers.indexOf(th);
	var numeric = th.dataset.sort === 'num';
	var asc = !th.classList.contains('hmibDashSortAsc');

	headers.forEach(function(header) {
		header.classList.remove('hmibDashSortAsc', 'hmibDashSortDesc');
		if (header.classList.contains('hmibDashSortable')) {
			header.setAttribute('aria-sort', 'none');
		}
	});
	th.classList.add(asc ? 'hmibDashSortAsc' : 'hmibDashSortDesc');
	th.setAttribute('aria-sort', asc ? 'ascending' : 'descending');

	var rows = Array.prototype.slice.call(tbody.rows).filter(function(row) {
		return !row.classList.contains('hmibDashEmptyRow');
	});

	var value = function(row) {
		var cell = row.cells[index];
		if (!cell) {
			return numeric ? 0 : '';
		}
		if (numeric) {
			var raw = cell.dataset.sortValue !== undefined ? cell.dataset.sortValue : cell.textContent;
			var num = Number.parseFloat(String(raw).replace(/[^0-9.\-]/g, ''));
			return Number.isNaN(num) ? 0 : num;
		}
		return cell.textContent.trim().toLowerCase();
	};

	rows.sort(function(a, b) {
		var va = value(a);
		var vb = value(b);
		if (va < vb) { return asc ? -1 : 1; }
		if (va > vb) { return asc ? 1 : -1; }
		return 0;
	});

	rows.forEach(function(row) {
		tbody.appendChild(row);
	});
}

/* Wire sortable-table handlers (mouse + keyboard) on a container. */
function hmibDashBindSort(container, namespace) {
	$(container).off('click.' + namespace).on('click.' + namespace, 'th.hmibDashSortable', function() {
		hmibDashSortTable(this);
	});
	$(container).off('keydown.' + namespace).on('keydown.' + namespace, 'th.hmibDashSortable', function(event) {
		if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
			event.preventDefault();
			hmibDashSortTable(this);
		}
	});
}

/* Cacti's page timer reads the refreshPage, refreshMSeconds and refreshIsLogout
 * globals, and while a dashboard is shown with Refresh set they point at it.
 * Cacti's ajax navigation cancels every timer and interval (clearAllTimeouts())
 * and the next page's footer normally arms its own timer. If, once the grid has
 * left the screen without another dashboard grid taking its place, the globals
 * still point at this dashboard, put back the timer Cacti's footer arms without
 * a page refresh (data-core-timer), so the dashboard cannot be loaded over the
 * page shown now. A MutationObserver is used because, unlike a timer, it
 * survives that sweep, and runs after Cacti has swapped the page in. It watches
 * the whole body: page loads empty #main, but top-tab loads replace
 * #cactiContent, the parent of #main. */
function hmibDashGuardPageTimer(grid, gridSelector, match) {
	var timer  = $(grid).data('coreTimer');
	var target = $('body').get(0);

	if (window.hmibDashTimerGuard) {
		window.hmibDashTimerGuard.disconnect();
		window.hmibDashTimerGuard = null;
	}

	if (!timer || !target || typeof window.MutationObserver !== 'function') {
		return;
	}

	var observer = new MutationObserver(function() {
		if ($(grid).closest('body').length) {
			return;
		}

		observer.disconnect();

		if (window.hmibDashTimerGuard === observer) {
			window.hmibDashTimerGuard = null;
		}

		if ($(gridSelector).length || typeof window.refreshPage !== 'string' || !match.test(window.refreshPage)) {
			return;
		}

		if (typeof window.myRefresh !== 'undefined') {
			clearTimeout(window.myRefresh);
		}

		window.refreshIsLogout = timer.logout === true;
		window.refreshPage     = timer.page || ((window.urlPath || '/') + 'index.php');

		// Cacti's "never" timers (99999999 s) exceed what setTimeout() accepts and
		// would fire at once; setupPageTimeout() arms nothing while it is undefined.
		window.refreshMSeconds = timer.seconds * 1000 <= 2147483647 ? timer.seconds * 1000 : undefined;

		if (typeof window.refreshMSeconds !== 'undefined' && typeof window.setupPageTimeout === 'function') {
			window.setupPageTimeout();
		}
	});

	observer.observe(target, {childList: true, subtree: true});
	window.hmibDashTimerGuard = observer;
}

/*
 * Wire one dashboard grid to the shared card chrome plus hmib's extras. opts:
 *   gridId, addId, dialogId, intervalId, refreshNowId, pickerId  - element ids
 *   cardAction, layoutAction, refreshAction                      - hmib.php actions
 *   refreshReload                                                - URL to reload on interval change
 *   refreshMatch                                                 - RegExp for Cacti's refreshPage while this dashboard owns it
 *   scopeName, scopeAttr                                         - POST param name + grid.dataset key
 *   siteAttr                                                     - optional grid data attribute holding the Site filter
 *   catalogVar                                                   - global catalogue object name
 *   onPickerChange(el)                                           - scope picker handler
 */
function hmibDashInit(opts) {
	$(function() {
		var grid = document.getElementById(opts.gridId);

		if (!grid || !window.CactiCards) {
			return;
		}

		hmibDashGuardPageTimer(grid, '#' + opts.gridId, opts.refreshMatch);

		function catalogue() {
			return typeof window[opts.catalogVar] !== 'undefined' ? window[opts.catalogVar] : null;
		}

		function syncAddOptions() {
			var add = document.getElementById(opts.addId);
			var cat = catalogue();

			if (!add || !cat) {
				return;
			}

			var present = {};

			grid.querySelectorAll('.ccCard').forEach(function(card) {
				if (card.dataset.card) {
					present[card.dataset.card] = true;
				}
			});

			while (add.options.length > 1) {
				add.remove(1);
			}

			Object.keys(cat).forEach(function(key) {
				if (!present[key]) {
					var option = document.createElement('option');
					option.value = key;
					option.textContent = cat[key];
					add.appendChild(option);
				}
			});
		}

		function fetchCard(id, expanded) {
			var data = {action: opts.cardAction, card: id, expanded: expanded ? '1' : '0', __csrf_magic: csrfMagicToken};
			data[opts.scopeName] = grid.dataset[opts.scopeAttr];

			if (opts.siteAttr) {
				data.site = $(grid).attr('data-' + opts.siteAttr) || '-1';
			}

			return $.post('hmib.php', data, null, 'json').then(function(d) {
				return d && d.html ? d.html : null;
			});
		}

		function maximize(card) {
			var dialog = document.getElementById(opts.dialogId);

			if (!dialog) {
				return;
			}

			var title = card.querySelector('.ccTitle');
			var body  = card.querySelector('.ccCardBody');

			dialog.innerHTML = '<div class="ccDialogBody">' + (body ? body.innerHTML : '') + '</div>';

			hmibDashPrepSortHeaders(dialog);
			hmibDashBindSort(dialog, 'hmibdlgsort');

			$(dialog).dialog({
				modal: true,
				appendTo: 'body',
				width: Math.min(900, $(window).width() - 40),
				title: title ? title.textContent : ''
			});
		}

		/* The live card currently in the grid for an id; an overlapping swap may
		 * have detached the node captured when a request was issued. */
		function liveCard(id) {
			var match = null;

			grid.querySelectorAll('.ccCard').forEach(function(card) {
				if (match === null && card.dataset.card === id) {
					match = card;
				}
			});

			return match;
		}

		/* The data-tool of the focused per-card control when focus is inside the
		 * card, so it can be restored to the equivalent button after a swap. */
		function focusedTool(card) {
			var active = document.activeElement;

			if (!card || !active || !active.closest || !card.contains(active)) {
				return null;
			}

			var tool = active.closest('.ccTool');

			return tool ? tool.getAttribute('data-tool') : null;
		}

		/* Restore keyboard focus to the equivalent tool on a freshly swapped card. */
		function restoreTool(card, tool) {
			if (!card || !tool) {
				return;
			}

			var button = card.querySelector('.ccTool[data-tool="' + tool + '"]');

			if (button) {
				button.focus();
			}
		}

		/* A refresh response carries the expanded state captured when the request
		 * was issued; re-apply the card's current live state so a toggle made while
		 * the request was in flight is not undone. */
		function reconcileExpanded(html, card) {
			var tmp = document.createElement('div');
			tmp.innerHTML = String(html).trim();

			var fresh = tmp.querySelector('.ccCard') || tmp.firstElementChild;

			if (!fresh || !card) {
				return html;
			}

			var expanded = card.classList.contains('ccCardExpanded');
			fresh.classList.toggle('ccCardExpanded', expanded);
			fresh.setAttribute('data-expanded', expanded ? '1' : '0');

			return fresh.outerHTML;
		}

		/* Swap a card from a refresh response, preserving the live expanded state
		 * and keyboard focus. Shared by the per-card Refresh tool and refresh-all. */
		function applyRefresh(card, html) {
			var live = liveCard(card.dataset.card) || card;
			var tool = focusedTool(live);
			var fresh = CactiCards.replaceCard(grid, adapter, live, reconcileExpanded(html, live));

			restoreTool(fresh, tool);

			return fresh;
		}

		// Guard against appending duplicate cards when the same absent card is
		// chosen twice before its fetch completes (the shared controller appends
		// every successful add response).
		var pendingAdds = {};

		// Serialize layout saves so a newer snapshot cannot be overwritten by a
		// slower, earlier POST that the shared debounce already released.
		var layoutSaving = false;
		var layoutQueued = null;

		function sendLayout(payload) {
			layoutSaving = true;

			$.post('hmib.php', {
				action: opts.layoutAction,
				layout: JSON.stringify(payload),
				__csrf_magic: csrfMagicToken
			}, null, 'json').always(function() {
				layoutSaving = false;

				if (layoutQueued) {
					var next = layoutQueued;
					layoutQueued = null;
					sendLayout(next);
				}
			});
		}

		var adapter = {
			addControl: opts.addId,

			fetchCard: function(id, state) {
				return fetchCard(id, state && state.expanded);
			},

			// Runs on init, add and replace: keep the grid's sortable table
			// headers keyboard-focusable and screen-reader friendly.
			applyTheme: function(gridEl) {
				hmibDashPrepSortHeaders(gridEl);
			},

			// Own the per-card Refresh swap so the live expanded state and
			// keyboard focus survive the replacement (also when core supplies
			// the controller).
			onRefresh: function(id, card) {
				fetchCard(id, card.classList.contains('ccCardExpanded')).then(function(html) {
					if (html != null && window.CactiCards) {
						applyRefresh(card, html);
					}
				});
			},

			onAddCard: function(id) {
				if (liveCard(id) || pendingAdds[id]) {
					return null;
				}

				pendingAdds[id] = true;

				return fetchCard(id, false).always(function() {
					delete pendingAdds[id];
				});
			},

			onLayoutChange: function(state) {
				var expanded = {};

				state.order.forEach(function(id) {
					if (state.cards[id] && state.cards[id].expanded) {
						expanded[id] = true;
					}
				});

				var payload = {order: state.order, expanded: expanded};

				if (layoutSaving) {
					layoutQueued = payload;
				} else {
					sendLayout(payload);
				}

				syncAddOptions();
			},

			maximize: function(id, mode, card) {
				maximize(card);
			}
		};

		CactiCards.init(grid, adapter);
		hmibDashBridgeAddSelect(document.getElementById(opts.addId));
		syncAddOptions();
		hmibDashBindSort(grid, 'hmibsort');

		var picker = document.getElementById(opts.pickerId);
		if (picker) {
			$(picker).off('change.hmib').on('change.hmib', function() {
				opts.onPickerChange(this);
			});
		}

		var interval = document.getElementById(opts.intervalId);
		if (interval) {
			$(interval).off('change.hmib').on('change.hmib', function() {
				$.post('hmib.php', {action: opts.refreshAction, refresh: this.value, __csrf_magic: csrfMagicToken}, null, 'json').always(function() {
					window.location = opts.refreshReload;
				});
			});
		}

		var refreshNow = document.getElementById(opts.refreshNowId);
		if (refreshNow) {
			$(refreshNow).off('click.hmib').on('click.hmib', function() {
				var icon = this.querySelector('.fa, .fas');
				var cards = Array.prototype.slice.call(grid.querySelectorAll('.ccCard'));
				var pending = cards.length;

				if (!pending) {
					return;
				}

				if (icon) {
					icon.classList.add('fa-spin');
				}

				cards.forEach(function(card) {
					fetchCard(card.dataset.card, card.classList.contains('ccCardExpanded')).then(function(html) {
						if (html && window.CactiCards) {
							applyRefresh(card, html);
						}
					}).always(function() {
						pending--;
						if (pending <= 0 && icon) {
							icon.classList.remove('fa-spin');
						}
					});
				});
			});
		}
	});
}

/* Poll Now: start a forced collection of the Dashboard's Device, follow its
 * run through dashboard_poll_status, then reload the Dashboard so the cards
 * and the collection notice above them both show the new data. The button is
 * only rendered for users who may poll. */
function hmibDashBindPollNow() {
	var button = document.getElementById('hmib_dashboard_poll');
	var status = document.getElementById('hmib_dashboard_poll_status');

	if (!button || !status) {
		return;
	}

	var host     = button.dataset.host;
	var interval = 3000;
	var limit    = 600000;

	function finish(text, isError) {
		button.disabled = false;
		button.querySelector('.fas').classList.remove('fa-spin');
		status.textContent = text;
		status.classList.toggle('hmibPollStatusError', !!isError);
	}

	function check(token, started) {
		$.getJSON('hmib.php', {action: 'dashboard_poll_status', device: host, token: token}).done(function(data) {
			if (data && data.error) {
				finish(data.error, true);
			} else if (data && data.done) {
				finish(hmibPollText.done, false);
				window.location.href = 'hmib.php?action=dashboard&device=' + encodeURIComponent(host);
			} else if (Date.now() - started > limit) {
				finish(hmibPollText.timeout, true);
			} else {
				status.textContent = hmibPollText.running.replace('{seconds}', Math.round((Date.now() - started) / 1000));
				setTimeout(function() {
					check(token, started);
				}, interval);
			}
		}).fail(function() {
			finish(hmibPollText.failed, true);
		});
	}

	$(button).off('click.hmibPoll').on('click.hmibPoll', function() {
		button.disabled = true;
		button.querySelector('.fas').classList.add('fa-spin');
		status.classList.remove('hmibPollStatusError');
		status.textContent = hmibPollText.starting;

		$.post('hmib.php', {action: 'dashboard_poll', device: host, __csrf_magic: csrfMagicToken}, null, 'json').done(function(data) {
			if (!data || data.error) {
				finish(data && data.error ? data.error : hmibPollText.failed, true);
				return;
			}

			check(data.token, Date.now());
		}).fail(function() {
			finish(hmibPollText.failed, true);
		});
	});
}

/* Per-device Host Dashboard. */
function initHmibDashboard() {
	hmibDashBindPollNow();

	hmibDashInit({
		gridId:        'hmib_dashboard',
		addId:         'hmib_dashboard_add',
		dialogId:      'hmib_dashboard_dialog',
		intervalId:    'hmib_dashboard_refresh',
		refreshNowId:  'hmib_dashboard_refresh_now',
		pickerId:      'hmib_dashboard_host',
		cardAction:    'dashboard_card',
		layoutAction:  'dashboard_layout',
		refreshAction: 'dashboard_refresh',
		refreshReload: 'hmib.php?action=dashboard',
		refreshMatch:  /plugins\/hmib\/hmib\.php\?action=dashboard\b/,
		scopeName:     'device',
		scopeAttr:     'host',
		catalogVar:    'hmibDashCatalog',
		onPickerChange: function() {
			hmibDashboardNavigate();
		}
	});
}

/* The Site filter value: the selected site ids joined by ',', or -1 (All Sites)
 * when nothing but All Sites is selected. */
function hmibSiteFilterValue(values) {
	var sites = (values || []).map(String).filter(function(value) {
		return value !== '-1';
	});

	return sites.length ? sites.join(',') : '-1';
}

/* The options that stay selected after the user picked one (picked is its
 * value) or unpicked one (picked is null): All Sites (-1) deselects every
 * site, a site deselects All Sites, and nothing selected becomes All Sites. */
function hmibSiteFilterResolve(values, picked) {
	var kept = (values || []).map(String);

	if (picked === '-1') {
		return ['-1'];
	}

	if (picked !== null) {
		kept = kept.filter(function(value) {
			return value !== '-1';
		});
	}

	return kept.length ? kept : ['-1'];
}

/* Wire the multi-select Site filter (#site.hmibSiteFilter). With the class
 * select2-multi-count Cacti core turns it into its "N Selected" select2 and
 * this only adds the All Sites rules; otherwise jquery.multiselect is used when
 * loaded, else the native multiple select. onChange(value) runs once per
 * change, when the menu closes. */
function hmibSiteFilterInit(onChange) {
	var select = $('#site.hmibSiteFilter');

	if (!select.length) {
		return;
	}

	var current = hmibSiteFilterValue(select.val());

	function apply(picked) {
		var values = hmibSiteFilterResolve(select.val(), picked);

		select.find('option').each(function() {
			$(this).prop('selected', values.indexOf(String(this.value)) > -1);
		});
	}

	function changed() {
		var value = hmibSiteFilterValue(select.val());

		if (value !== current) {
			current = value;
			onChange(value);
		}
	}

	select.off('.hmibSite');

	if (select.hasClass('select2-multi-count')) {
		var redraw = function() {
			var instance = select.data('select2');

			// Core's "N Selected" label and select2's own selection follow 'change'.
			select.trigger('change');

			if (instance && instance.results && instance.results.setClasses) {
				instance.results.setClasses();
			}
		};

		select.on('select2:select.hmibSite', function(event) {
			apply(String(event.params.data.id));
			redraw();
		}).on('select2:unselect.hmibSite', function() {
			apply(null);
			redraw();
		}).on('select2:close.hmibSite', function() {
			// After select2's own close teardown.
			setTimeout(changed, 0);
		});
	} else if (typeof $.fn.multiselect === 'function') {
		select.multiselect({
			noneSelectedText: select.data('noneText'),
			selectedText:     select.data('selectedText'),
			selectedList:     2,
			header:           false,
			click:            function(event, ui) {
				// The widget updates the <option>s after this event.
				setTimeout(function() {
					apply(ui.checked ? String(ui.value) : null);
					select.multiselect('refresh');
				}, 0);
			},
			close:            changed
		});
	} else {
		var last = select.val() || [];

		select.on('change.hmibSite', function() {
			var now = select.val() || [];

			// All Sites added to a selection (Ctrl/Cmd-click) clears the sites.
			apply(now.indexOf('-1') > -1 && last.indexOf('-1') < 0 ? '-1' : '');
			last = select.val() || [];
			changed();
		});
	}
}

/* OS-type-scoped Fleet (Summary) Dashboard. */
function initHmibSummaryDashboard() {
	hmibSiteFilterInit(function(value) {
		window.location = 'hmib.php?action=summary_dashboard&site=' + encodeURIComponent(value);
	});

	hmibDashInit({
		gridId:        'hmib_summary_dashboard',
		addId:         'hmib_summary_add',
		dialogId:      'hmib_summary_dialog',
		intervalId:    'hmib_summary_refresh',
		refreshNowId:  'hmib_summary_refresh_now',
		pickerId:      'hmib_summary_type',
		cardAction:    'summary_card',
		layoutAction:  'summary_layout',
		refreshAction: 'summary_refresh',
		refreshReload: 'hmib.php?action=summary_dashboard',
		refreshMatch:  /plugins\/hmib\/hmib\.php\?action=summary_dashboard\b/,
		scopeName:     'ostype',
		scopeAttr:     'ostype',
		siteAttr:      'site',
		catalogVar:    'hmibSummaryCatalog',
		onPickerChange: function(el) {
			window.location = 'hmib.php?action=summary_dashboard&ostype=' + encodeURIComponent(el.value);
		}
	});
}

/**
 * Passes a choice in the 'Add a card' list on to the card controller. Cacti
 * 1.2 turns the list into a select2, which announces a choice with a jQuery
 * event; the controller listens for the browser's own change event.
 */
function hmibDashBridgeAddSelect(select) {
	if (!select) {
		return;
	}

	$(select).off('change.hmibAdd').on('change.hmibAdd', function(event) {
		// The controller has already seen a browser event
		if (!event.originalEvent && select.value) {
			select.dispatchEvent(new Event('change', {bubbles: true}));
		}
	});
}

/* Lets the Node regression tests in tests/js load these functions. */
if (typeof module !== 'undefined' && module.exports) {
	module.exports = {
		hmibDashBridgeAddSelect: hmibDashBridgeAddSelect,
		hmibDashGuardPageTimer:  hmibDashGuardPageTimer,
		hmibSiteFilterValue:     hmibSiteFilterValue,
		hmibSiteFilterResolve:   hmibSiteFilterResolve,
		hmibSiteFilterInit:      hmibSiteFilterInit
	};
}
