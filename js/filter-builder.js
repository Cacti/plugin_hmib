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
 * The visual query builder of the Host MIB lists, after the syslog plugin's.
 * hmib_search_form() prints #hmib_search with its fields, the current search and
 * every label in data-config. Each row edits one condition of the search, the
 * filter document that includes/QueryBuilder.php compiles. Labels and values
 * only reach the page as text or as the value of a control.
 */

// Cacti loads this file again with each page, so nothing here may be declared twice.
var hmibSearch = (function() {
	'use strict';

	// A web server refuses a longer address, 8190 bytes by default.
	var MAX_QUERY = 6000;

	var config, rows;

	/* A new condition, on the first field, joined with AND, OR or, negated, NOT. */
	function newRow(connector) {
		var field = Object.keys(config.fields)[0];

		return {join: connector === 'OR' ? 'OR' : 'AND', negative: connector === 'NOT', field: field, operator: config.fields[field].operators[0], value: ''};
	}

	/* The rows to edit, as they are in the filter document. */
	function editable(conditions) {
		return $.map(conditions, function(row) {
			var copy = {join: row.join || 'AND', negative: !!row.negative};

			return row.rows ? $.extend(copy, {rows: editable(row.rows)}) : $.extend(copy, {field: row.field, operator: row.operator, value: String(row.value)});
		});
	}

	/* Remove rows with the menus their widgets have added to the page. */
	function clear($container) {
		$container.find('select').each(function() {
			if ($(this).data('select2')) {
				$(this).select2('destroy');
			} else if ($.fn.selectmenu && $(this).selectmenu('instance')) {
				$(this).selectmenu('destroy');
			}
		});

		$container.find('.hasDatepicker').datetimepicker('destroy');
		$container.empty();
	}

	/* A select; options is a list of [value, label]. */
	function select(options, value, label, change) {
		var $select = $('<select>').attr('aria-label', label);

		$.each(options, function(index, option) {
			$('<option>').val(option[0]).text(option[1]).appendTo($select);
		});

		$select.val(value);

		return $select.on('change', function() {
			change($select.val());
		});
	}

	function operatorLabel(operator, negative) {
		return config.labels.operators[(negative ? 'NOT ' : '') + operator] || config.labels.not + ' ' + operator;
	}

	/* A comparison has an opposite to choose, so its negation is only offered to a search that has it. */
	function operatorOptions(row) {
		var options = [];

		$.each(config.fields[row.field].operators, function(index, operator) {
			options.push([operator, operatorLabel(operator, false)]);

			if (config.labels.operators['NOT ' + operator] || (row.negative && row.operator === operator)) {
				options.push(['NOT ' + operator, operatorLabel(operator, true)]);
			}
		});

		return options;
	}

	/* The control for the value of a condition: a list, a date or text. */
	function valueControl(row) {
		var field   = config.fields[row.field];
		var options = field.type === 'choice' ? field.choices : config.presets[row.operator];
		var label   = config.labels.value;

		if (options) {
			options = options.slice();

			// The value of an older search may be gone from the list.
			if (row.value !== '' && !options.some(function(option) { return option[0] === row.value; })) {
				options.push([row.value, row.value]);
			}

			if (row.value === '' && options.length) {
				row.value = options[0][0];
			}

			return select(options, row.value, label, function(value) {
				row.value = value;
			});
		}

		var $input = $('<input>', {type: 'text', 'class': 'hmibSearchText', maxlength: 2048, required: true})
			.attr({'aria-label': label, placeholder: field.type === 'date' ? 'YYYY-MM-DD HH:MM:SS' : config.labels.placeholder})
			.val(row.value)
			.on('input change', function() {
				row.value = $input.val();
			});

		if (field.type === 'integer' || field.type === 'number') {
			$input.attr({inputmode: 'decimal', title: config.labels.number, placeholder: '0', pattern: field.type === 'integer' ? '[0-9]{1,18}' : '[0-9]{1,18}([.][0-9]{1,9})?'});
		} else if (field.type === 'date') {
			$input.attr({title: config.labels.date, pattern: '[0-9]{4}-[0-9]{2}-[0-9]{2}( [0-9]{2}:[0-9]{2}(:[0-9]{2})?)?'});
		}

		return $input;
	}

	/* The widgets that need the row to be in the page. */
	function enhance($input, row) {
		var field = config.fields[row.field];

		if (field.type === 'date') {
			$input.datetimepicker({
				dateFormat: 'yy-mm-dd',
				timeFormat: 'HH:mm:ss',
				showButtonPanel: false,
				onSelect: function(value) {
					row.value = value;
				}
			});
		} else if (field.suggest) {
			$input.autocomplete({
				delay: 250,
				minLength: 0,
				source: function(request, respond) {
					$.getJSON('hmib.php', {action: 'search_values', view: config.view, field: row.field, term: request.term})
						.done(respond)
						.fail(function() {
							respond([]);
						});
				},
				select: function(event, ui) {
					row.value = ui.item.value;
				}
			}).on('focus', function() {
				$input.autocomplete('search');
			}).autocomplete('widget').addClass('hmibSearchSuggestions');
		}
	}

	function button(text, label, css) {
		return $('<button>', {type: 'button', 'class': css}).attr({'aria-label': label, title: label}).text(text);
	}

	/* Draw a list of rows; focus is the row to put the cursor in. */
	function draw($container, list, focus) {
		clear($container);

		// Later, as a select's widget is still at work when it reports a change.
		var redraw = function(row) {
			setTimeout(function() {
				draw($container, list, row);
			}, 0);
		};

		$.each(list, function(index, row) {
			var $line      = $('<div>', {'class': 'hmibSearchRow' + (row.rows ? ' hmibSearchGroupRow' : '')}).appendTo($container);
			var $connector = $('<div>', {'class': 'hmibSearchConnector'}).appendTo($line);
			var $value;

			if (index) {
				$connector.append(select([['AND', config.labels.and], ['OR', config.labels.or]], row.join, config.labels.connector, function(value) {
					row.join = value;
				}));
			}

			if (row.rows) {
				$line.append($('<div>').append(select([['0', config.labels.match], ['1', config.labels.exclude]], row.negative ? '1' : '0', config.labels.group, function(value) {
					row.negative = value === '1';
				})));
			} else {
				$('<div>').append(select($.map(config.fields, function(field, name) {
					return [[name, field.label]];
				}), row.field, config.labels.field, function(value) {
					row.field    = value;
					row.operator = config.fields[value].operators[0];
					row.negative = false;
					row.value    = '';
					redraw(row);
				})).appendTo($line);

				$('<div>').append(select(operatorOptions(row), (row.negative ? 'NOT ' : '') + row.operator, config.labels.operator, function(value) {
					var before = row.operator;

					row.negative = value.indexOf('NOT ') === 0;
					row.operator = row.negative ? value.slice(4) : value;

					// A preset list and a date are other controls.
					if (config.presets[before] !== config.presets[row.operator]) {
						row.value = '';
						redraw(row);
					}
				})).appendTo($line);

				$value = valueControl(row);
				$('<div>').append($value).appendTo($line);
			}

			button('\u00d7', config.labels.remove, 'hmibSearchRemove').on('click', function() {
				list.splice(index, 1);

				if (!list.length) {
					list.push(newRow());
				}

				redraw(list[Math.min(index, list.length - 1)]);
			}).appendTo($line);

			if (row.rows) {
				draw($('<div>', {'class': 'hmibSearchGroup'}).appendTo($line), row.rows, focus);
			} else if ($value.is('input')) {
				enhance($value, row);
			}

			if (row === focus) {
				$line.find($value && $value.is('input') ? 'input' : 'select').last().trigger('focus');
			}
		});

		var $actions = $('<div>', {'class': 'hmibSearchActions'}).appendTo($container);

		$.each(['AND', 'OR', 'NOT', 'GROUP'], function(index, connector) {
			button(config.labels[connector.toLowerCase()], config.labels['add_' + connector.toLowerCase()], 'hmibSearchAdd').on('click', function() {
				var row = newRow(connector);

				list.push(connector === 'GROUP' ? {join: 'AND', negative: false, rows: [row]} : row);
				redraw(row);
			}).appendTo($actions);
		});
	}

	/* An untouched builder, which searches for everything. */
	function blank() {
		var first = rows[0];

		return rows.length === 1 && !first.rows && !first.negative && first.value === '' && first.field === Object.keys(config.fields)[0];
	}

	/* The search in words, for the folded panel. */
	function describe(list) {
		return $.map(list, function(row, index) {
			var join = index ? config.labels[row.join.toLowerCase()] + ' ' : '';

			if (row.rows) {
				return join + (row.negative ? config.labels.not + ' ' : '') + '(' + describe(row.rows) + ')';
			}

			var field = config.fields[row.field];
			var named = (field.type === 'choice' ? field.choices : config.presets[row.operator] || []).filter(function(option) {
				return option[0] === row.value;
			})[0];

			return join + field.label + ' ' + operatorLabel(row.operator, row.negative) + ' ' + (named ? named[1] : '"' + row.value + '"');
		}).join(' ');
	}

	/* Unfold the builder, or fold it to the search in words. */
	function toggle(open) {
		var label = open ? config.labels.hide : config.labels.show;

		$('#hmib_search_content').toggle(open);
		$('#hmib_search_summary').toggle(!open).text(blank() ? config.labels.nothing : describe(rows));
		$('#hmib_search_toggle').attr({'aria-expanded': String(open), title: label}).toggleClass('ui-state-active', open)
			.find('span').text(label).end()
			.find('i').toggleClass('fa-chevron-up', open).toggleClass('fa-chevron-down', !open);
	}

	/* The builder is open unless the user folded it; storage may be turned off. */
	function unfolded(open) {
		try {
			if (open !== undefined) {
				localStorage.setItem('hmib.search.open', String(open));
			}

			return localStorage.getItem('hmib.search.open') !== 'false';
		} catch (error) {
			return true;
		}
	}

	/* Red, green and blue of a computed color, or null for a transparent one. */
	function rgb(color) {
		var parts = String(color).match(/[\d.]+/g);

		return parts && parts.length > 2 && parts[3] !== '0' ? parts.slice(0, 3).map(Number) : null;
	}

	/* The WCAG contrast of two colors. */
	function contrast(one, two) {
		var light = [one, two].map(function(color) {
			return color.reduce(function(sum, value, index) {
				value /= 255;

				return sum + (value <= 0.03928 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4)) * [0.2126, 0.7152, 0.0722][index];
			}, 0);
		}).sort(function(a, b) { return b - a; });

		return (light[0] + 0.05) / (light[1] + 0.05);
	}

	/* Give the panel the colors of the theme's own widgets, as the syslog plugin does. */
	function paint($element) {
		var $sample = $('<div class="ui-widget-content"><button type="button" class="ui-button ui-widget ui-state-default"></button></div>').hide().appendTo('body');
		var $button = $sample.find('button');
		var surface = $sample.css('background-color');
		var text    = $sample.css('color');
		var accent  = $button.css('color');
		var tint    = $button.css('background-color');

		// Some themes have light text on dark buttons, which cannot be read on the panel.
		if (rgb(accent) && rgb(surface) && rgb(text) && contrast(rgb(accent), rgb(surface)) < 3) {
			accent = text;
			tint   = 'rgba(' + rgb(text).join(', ') + ', 0.1)';
		}

		$element.css({
			'--search-surface': surface,
			'--search-card': surface,
			'--search-text': text,
			'--search-muted': text,
			'--search-border': $sample.css('border-top-color'),
			'--search-accent': accent,
			'--search-tint': tint
		});

		$sample.remove();
	}

	/* The search as a filter document, '' for everything, or null when a value is missing or wrong. */
	function serialize() {
		if (blank()) {
			return '';
		}

		var valid = true;

		$('#hmib_search').find('input.hmibSearchText').each(function() {
			// A folded box cannot show what is wrong with it.
			if (!this.checkValidity()) {
				toggle(true);
			}

			valid = this.reportValidity();

			return valid;
		});

		return valid ? JSON.stringify({version: 1, conditions: rows}) : null;
	}

	/* Show a problem with the search. */
	function error(text) {
		toggle(true);
		$('#hmib_search_error').text(text);
	}

	/* The search for an address; null when it is not valid or too long. */
	function encoded() {
		var query = serialize();

		if (query !== null && encodeURIComponent(query).length > MAX_QUERY) {
			error(config.labels.too_long);

			return null;
		}

		return query === null ? null : encodeURIComponent(query);
	}

	/* List what the search finds, from the first page; saved is the id of the saved search it is. */
	function apply(saved) {
		var query = encoded();

		if (query === null) {
			return;
		}

		var url = 'hmib.php?action=' + config.action + '&page=1&query=' + query + (saved ? '&saved=' + saved : '');

		$('#hmib_search_form').find('.hmibSearchOption select').each(function() {
			url += '&' + $(this).attr('id') + '=' + encodeURIComponent($(this).val());
		});

		loadPageNoHeader(url + '&header=false');
	}

	/* Search on field = value too, in place of another value of it, as a link in a row does. */
	function set(field, value) {
		rows = $.grep(rows, function(row) {
			return row.rows || (row.field !== field && row.value !== '');
		});

		// An OR would let the other rows of the search in.
		if (rows.some(function(row, index) { return index > 0 && row.join === 'OR'; })) {
			rows = [{join: 'AND', negative: false, rows: rows}];
		}

		rows.push({join: 'AND', negative: false, field: field, operator: '=', value: String(value)});
		draw($('#hmib_search'), rows);
		apply();
	}

	/* Edit a search: a filter document or '' for everything. */
	function load(query) {
		rows = query ? editable(query.conditions) : [];

		if (!rows.length) {
			rows = [newRow()];
		}

		draw($('#hmib_search'), rows);
	}

	/* Ask in a dialog; done is called with the dialog and may keep it open. */
	function ask(title, $content, text, done) {
		var buttons = [{
			text: text,
			click: function() {
				done($(this));
			}
		}, {
			text: config.labels.cancel,
			click: function() {
				$(this).dialog('close');
			}
		}];

		$('<div>', {'class': 'hmibSearchDialog'}).append($content, $('<p>', {'class': 'hmibSearchProblem', role: 'alert'})).dialog({
			title: title,
			modal: true,
			resizable: false,
			width: Math.min(420, $(window).width() - 20),
			buttons: buttons,
			open: function() {
				paint($(this));
			},
			close: function() {
				$(this).dialog('destroy').remove();
			}
		}).on('keydown', 'input', function(event) {
			if (event.key === 'Enter') {
				event.preventDefault();
				done($(event.delegateTarget));
			}
		});
	}

	/* Post a change of the saved searches, then list again what is in the builder. */
	function change($dialog, data) {
		$.post('hmib.php', $.extend({__csrf_magic: csrfMagicToken}, data), null, 'json').done(function(answer) {
			if (answer.error) {
				$dialog.find('.hmibSearchProblem').text(answer.error);
			} else {
				$dialog.dialog('close');
				apply();
			}
		}).fail(function() {
			$dialog.find('.hmibSearchProblem').text(config.labels.failed);
		});
	}

	function save() {
		var query = encoded();
		var saved = config.saved[$('#saved').val()] || {name: '', global: false, 'default': false};

		if (query === null) {
			return;
		}

		var check = function(name, on) {
			var id = 'hmib_search_' + name;

			// The markup of a Cacti check box, which some themes only draw so.
			return $('<div>').append(
				$('<label>', {'class': 'checkboxSwitch'}).append($('<input>', {type: 'checkbox', 'class': 'formCheckbox', id: id, name: name}).prop('checked', on), $('<span>', {'class': 'checkboxSlider checkboxRound'})),
				$('<label>', {'class': 'checkboxLabel checkboxLabelWanted', 'for': id}).text(config.labels[name])
			);
		};
		var $name = $('<input>', {type: 'text', name: 'name', maxlength: 128}).val(saved.name);

		ask(config.labels.save, $('<div>').append(
			$('<label>').text(config.labels.name + ' ').append($name),
			$('<p>').text(config.labels.replaces),
			check('default', saved['default']),
			config.admin ? check('global', saved.global) : ''
		), config.labels.save_button, function($dialog) {
			change($dialog, {
				action: 'search_save',
				view: config.view,
				name: $name.val(),
				query: decodeURIComponent(query),
				'default': $dialog.find('[name=default]').is(':checked') ? 'on' : '',
				global: $dialog.find('[name=global]').is(':checked') ? 'on' : ''
			});
		});
	}

	function init() {
		config = $('#hmib_search').data('config');

		paint($('#hmib_search_form'));
		load(config.query);
		toggle(unfolded() || $('#hmib_search_error').text() !== '');

		$('#hmib_search_toggle').on('click', function() {
			var open = $(this).attr('aria-expanded') !== 'true';

			unfolded(open);
			toggle(open);
		});

		// A menu closes with Escape or a click elsewhere.
		$(document).off('.hmibSearchMenu').on('click.hmibSearchMenu keydown.hmibSearchMenu', function(event) {
			if (event.type === 'click' ? !$(event.target).closest('.hmibSearchMenu > summary').length : event.key === 'Escape') {
				$('.hmibSearchMenu').prop('open', false);
			}
		});

		$('#hmib_search_form').on('submit', function(event) {
			event.preventDefault();
			apply();
		}).on('change', '.hmibSearchOption select:not(#view)', function() {
			apply();
		});

		// Another view has other fields: the server keeps the search only if it fits them.
		$('#view').on('change', function() {
			loadPageNoHeader('hmib.php?action=' + config.action + '&page=1&view=' + encodeURIComponent($(this).val()) + '&header=false');
		});

		// Core's clear unsets every filter, the view too, which falls back to its default.
		// A reset forgets the filters as well but takes the view it is given, so Clear stays on it.
		$('#search_clear').on('click', function() {
			if ($('#view').length) {
				loadPageNoHeader('hmib.php?action=' + config.action + '&reset=1&view=' + encodeURIComponent($('#view').val()) + '&header=false');
			} else {
				loadPageNoHeader('hmib.php?action=' + config.action + '&clear=true&header=false');
			}
		});

		$('#saved').on('change', function() {
			var saved = config.saved[$(this).val()];

			if (saved) {
				load(saved.query);
				apply($(this).val());
			}
		});

		$('#search_save').on('click', save);

		// A global search is for the administrators to delete.
		var chosen = $('#saved').val();

		$('#search_delete').toggle(chosen !== '' && (config.admin || !config.saved[chosen].global)).on('click', function() {
			ask(config.labels['delete'], $('<p>').text(config.labels.delete_sure).append($('<b>').text(' ' + config.saved[chosen].name)), $(this).text(), function($dialog) {
				change($dialog, {action: 'search_delete', id: chosen});
			});
		});

		// The Status pills of the Hardware list.
		$(document).off('click.hmibStatus').on('click.hmibStatus', '.hmibStatusFilter', function(event) {
			event.preventDefault();
			set('status', $(this).data('status'));
		});
	}

	return {init: init, load: load, serialize: serialize, apply: apply, set: set};
})();
