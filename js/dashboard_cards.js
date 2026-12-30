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
/**
 * Dashboard adapter for the shared card chrome. CactiCards (cards.js) owns dragging,
 * the per-card tools and the debounced layout save; this file connects them to
 * alarmmanager.php and adds the toolbar and the in-place refresh.
 */
(() => {
	'use strict';

	const fullRefreshSeconds = 300;
	const loadFailed = 'Statistics unavailable. Check permissions and refresh.';
	const saveFailed = 'The dashboard settings could not be saved. Reload the page and try again.';

	/** Synchronize the widget Cacti attached to a select after its options changed. */
	function refreshSelect(control) {
		if (control.data('select2')) {
			control.trigger('change.select2');
		} else if ($.fn.selectmenu && control.selectmenu('instance')) {
			control.selectmenu('refresh');
		}
	}

	/** Connect one dashboard grid to its toolbar and to the card library. */
	function start(grid) {
		const app = $('#alarmmanager_app');
		const form = app.find('#alarmmanager_filters');
		const add = app.find('#alarmmanager_dashboard_add');
		const catalog = JSON.parse($(grid).attr('data-catalog'));
		const messages = {};
		// The filters the page was rendered with; an edit the user has not applied must not reach one card only.
		const filters = {};
		let timer = null;
		let secondsSinceFull = 0;
		let pending = 0;
		let offered = null;
		// Number of the newest request per card, so an older answer that arrives late is dropped.
		const newest = {};
		// The failure of each card's newest request, so an older refresh that finishes later cannot clear it.
		const failed = {};
		// Settings saves run one at a time, in the order they were made, so a slow older save cannot overwrite a newer one.
		let saving = Promise.resolve();

		form.serializeArray().forEach(({ name, value }) => {
			// A fixed end would freeze every later refresh at the time the page was loaded.
			if (name !== 'until') {
				filters[name] = value;
			}
		});

		/** Show or clear the message of one concern without hiding another one's. */
		function report(concern, message) {
			messages[concern] = message;
			app.find('#alarmmanager_dashboard_status').text(Object.values(messages).filter(Boolean).join(' '));
		}

		/** Record the outcome of a card's newest request and show the failures of all cards. */
		function settle(id, message) {
			if (message) {
				failed[id] = message;
			} else {
				delete failed[id];
			}

			report('load', [...new Set(Object.values(failed))].join(' '));
		}

		/** Queue a settings save behind the ones before it; a failed save does not stop the next. */
		function save(data) {
			saving = saving.then(() => post(data, saveFailed)).then(() => report('save', ''), (message) => report('save', message));
		}

		/** POST one dashboard action; a refusal and a failed request both reject with a message. */
		function post(data, failure) {
			return $.post(app.attr('data-url'), { ...filters, ...data, __csrf_magic: $(grid).attr('data-csrf') }, null, 'json').then(
				(result) => {
					// Tokens expire on Cacti 1.2.x, so a wallboard needs the new one each answer may carry.
					if (result?.csrf) {
						$(grid).attr('data-csrf', result.csrf);
					}

					return !result || result.error ? $.Deferred().reject(result?.error || failure) : result;
				},
				() => $.Deferred().reject(failure)
			);
		}

		/** Request the markup of one card. */
		function fetchCard(card, expanded) {
			return post({ action: 'dashboard_card', card, expanded: expanded ? '1' : '0' }, loadFailed).then((result) => result.html);
		}

		/** Put fresh markup in place of a card, keeping the user's focus and scroll position. */
		function replaceCard(id, html, expanded) {
			const live = $(grid).children('.ccCard').filter((index, card) => $(card).attr('data-card') === id);

			// Replacing the card being dragged would end the drag.
			if (!live.length || live.hasClass('ccCardDragging')) {
				return;
			}

			const focusable = 'a, button, [tabindex]';
			const focused = live.find(focusable).index(document.activeElement);
			const scrolled = live.find('.ccCardBody').scrollTop();
			const fresh = $(window.CactiCards.replaceCard(grid, adapter, live[0], html, expanded));

			fresh.find('.ccCardBody').scrollTop(scrolled);

			if (focused >= 0) {
				fresh.find(focusable)[focused]?.focus({ preventScroll: true });
			}
		}

		/** Refresh cards in place. */
		function refresh(cards) {
			pending++;

			return Promise.all(cards.toArray().map((card) => {
				const id = $(card).attr('data-card');
				const expanded = $(card).hasClass('ccCardExpanded');
				const request = newest[id] = (newest[id] || 0) + 1;

				return fetchCard(id, expanded).then((html) => {
					if (newest[id] === request) {
						replaceCard(id, html, expanded);
						settle(id, '');
					}
				}, (message) => {
					if (newest[id] === request) {
						settle(id, message);
					}
				});
			})).then(() => {
				pending--;
			});
		}

		/** Refresh the live cards, and all of them once five minutes have passed. */
		function tick(seconds) {
			if (!grid.isConnected) {
				clearInterval(timer);
				return;
			}

			secondsSinceFull += seconds;

			if (pending) {
				return;
			}

			let cards = $(grid).children('.ccCard');

			if (secondsSinceFull >= fullRefreshSeconds) {
				secondsSinceFull = 0;
			} else {
				cards = cards.filter('[data-live="1"]');
			}

			void refresh(cards);
		}

		/** Restart the automatic refresh; zero turns it off. */
		function schedule(seconds) {
			clearInterval(timer);

			if (seconds > 0) {
				timer = setInterval(tick, seconds * 1000, seconds);
			}
		}

		/** Offer exactly the cards that are not on the dashboard. */
		function syncAddOptions() {
			const present = $(grid).children('.ccCard').toArray().map((card) => $(card).attr('data-card'));
			const missing = Object.keys(catalog).filter((key) => !present.includes(key));

			// The library also calls this after every card refresh; rebuilding the list then would close it under the user.
			if (missing.join() === offered) {
				return;
			}

			offered = missing.join();
			add.find('option').slice(1).remove();
			missing.forEach((key) => add.append($('<option>').val(key).text(catalog[key])));
			refreshSelect(add);
		}

		const adapter = {
			addControl: add[0],
			applyTheme: syncAddOptions,
			onRefresh: (id, card) => refresh($(card)),
			onAddCard: (id) => {
				newest[id] = (newest[id] || 0) + 1;

				return fetchCard(id, false).then((html) => {
					settle(id, '');
					return html;
				}, (message) => {
					settle(id, message);
					return null;
				});
			},
			onLayoutChange: (state) => {
				const expanded = {};

				state.order.forEach((id) => {
					if (state.cards[id].expanded) {
						expanded[id] = true;
					}
				});
				// A removed card's requests still in flight no longer count, and its failure is no longer on the page.
				Object.keys(newest).filter((id) => !state.order.includes(id)).forEach((id) => {
					newest[id]++;
					settle(id, '');
				});
				syncAddOptions();
				save({ action: 'dashboard_layout', layout: JSON.stringify({ order: state.order, expanded }) });
			},
			maximize: (id, mode, card) => {
				$('#alarmmanager_dashboard_dialog')
					.empty()
					.append($('<div class="ccDialogBody">').append($(card).find('.ccCardBody').contents().clone()))
					.prop('hidden', false)
					.dialog({
						modal: true,
						appendTo: 'body',
						width: Math.min(900, $(window).width() - 40),
						maxHeight: $(window).height() - 40,
						title: $(card).find('.ccTitle').text(),
						close: function() {
							$(this).dialog('destroy').empty().prop('hidden', true);
						}
					});
			}
		};

		window.CactiCards.init(grid, adapter);

		// Select2 and selectmenu announce a choice through jQuery only, and the card library listens natively.
		app.on('change', '#alarmmanager_dashboard_add', function(event) {
			if (!event.originalEvent && this.value) {
				this.dispatchEvent(new Event('change', { bubbles: true }));
				refreshSelect(add);
			}
		});
		app.on('change', '#alarmmanager_filters select[name=range], #alarmmanager_filters select[name=severity]', () => form[0].requestSubmit());
		app.on('change', '#alarmmanager_refresh', function() {
			schedule(Number(this.value));
			save({ action: 'dashboard_refresh', refresh: this.value });
		});
		app.on('click', '#alarmmanager_refresh_now', function() {
			const icon = $(this).find('i');

			if (icon.hasClass('fa-spin')) {
				return;
			}

			icon.addClass('fa-spin');
			secondsSinceFull = 0;
			void refresh($(grid).children('.ccCard')).then(() => icon.removeClass('fa-spin'));
		});
		schedule(Number($(grid).attr('data-refresh-seconds')));
		// The page prints the cards empty, because their statistics would hold the session while it is built.
		void refresh($(grid).children('.ccCard'));
	}

	$(() => {
		const grid = $('#alarmmanager_dashboard');

		// Cacti's page loader may run this file again for a grid that is already connected.
		if (grid.length && window.CactiCards && !grid.data('started')) {
			grid.data('started', true);
			start(grid[0]);
		}
	});
})();
