<?php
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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

describe('Dashboard markup', function (): void {
	/** Output of a function that prints. */
	$capture = static function (callable $print): string {
		ob_start();

		try {
			$print();

			return (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
	};

	/** Names of the fields a rendered form submits. */
	$names = static function (string $html): array {
		preg_match_all('/<(?:input|select|textarea)[^>]* name="([^"]+)"/', $html, $match);
		sort($match[1]);

		return $match[1];
	};

	beforeEach(function (): void {
		alarmmanager_test_reset_state();
		alarmmanager_test_load('includes/web_view.php');
	});

	it('renders the saved cards and offers the others', function () use ($capture): void {
		$GLOBALS['alarmmanager_test_user_settings'] = ['alarmmanager_dashboard_layout' => json_encode(['order' => ['queues', 'overview'], 'expanded' => ['queues' => true], 'hidden' => ['transitions', 'severity', 'source', 'deliveries', 'attempts', 'suppression', 'endpoints', 'workers']]), 'alarmmanager_dashboard_refresh' => '60'];

		$queries                                    = [];
		$GLOBALS['alarmmanager_test_query_handler'] = function (string $sql) use (&$queries): array {
			$queries[] = $sql;

			return [];
		};

		$html = $capture(fn () => alarmmanager_dashboard_markup(['user_id' => 1, 'admin' => false, 'device_sql' => '1 = 1'], alarmmanager_report_filters([])));

		preg_match_all('/<section[^>]* data-card="([a-z]+)"/', $html, $cards);
		expect($cards[1])->toBe(['queues', 'overview']);

		// The page holds the session, so it queries no statistics: each card loads afterwards through dashboard_card.
		preg_match_all('/<div class="ccCardBody">(.*?)<\/div><\/section>/', $html, $bodies);
		expect(array_filter($queries, static fn (string $sql): bool => !str_starts_with($sql, 'SELECT p.id AS poller_id, p.name FROM poller')))->toBe([]);
		expect($bodies[1])->toBe(array_fill(0, 2, '<p class="ccEmpty">Loading…</p>'));
		expect(substr_count($html, 'data-severity="none"'))->toBe(2);
		expect($html)->toMatch('/data-card="queues"[^>]* data-expanded="1"/')->toMatch('/data-card="overview"[^>]* data-expanded="0"/');
		expect($html)->toContain('<span id="alarmmanager_dashboard_status" role="status" aria-live="polite"></span>');
		expect($html)->toContain('id="alarmmanager_dashboard" class="ccGrid"')->toContain('id="alarmmanager_dashboard_dialog" hidden');
		expect($html)->toContain('data-refresh-seconds="60"')->toContain('<option value="60" selected>');

		// The token is escaped for its attribute.
		expect($html)->toContain('data-csrf="' . html_escape(csrf_get_tokens()) . '"');

		// The catalog lists every card this viewer may add, so no worker card.
		preg_match('/data-catalog="([^"]*)"/', $html, $match);
		$catalog = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
		expect(array_keys($catalog))->toBe(alarmmanager_dashboard_available_cards(['admin' => false]))->not->toContain('workers');

		preg_match('/class="ccAdd">(.*?)<\/select>/', $html, $match);
		preg_match_all('/<option value="([^"]*)">/', $match[1], $options);
		expect($options[1])->toBe(['', 'transitions', 'severity', 'source', 'deliveries', 'attempts', 'suppression', 'endpoints']);
	});

	it('submits every filter of a tab', function () use ($capture, $names): void {
		$filters = alarmmanager_report_filters([]);
		$forms   = [
			'dashboard'  => [fn () => alarmmanager_dashboard_toolbar($filters, [], 0), ['range', 'tab']],
			'events'     => [fn () => alarmmanager_web_filters($filters, 'events'), ['query', 'tab']],
			'conditions' => [fn () => alarmmanager_web_filters($filters, 'conditions'), ['query', 'tab']]
		];

		foreach ($forms as $tab => [$print, $submitted]) {
			$html = $capture($print);
			expect($names($html))->toBe($submitted);
			expect($html)->toContain('<input type="hidden" name="tab" value="' . $tab . '">');
			expect($html)->not->toContain('alarmmanagerAdvanced')->not->toContain('name="source"')->not->toContain('name="severity"');
			expect(str_contains($html, 'alarmmanagerQueryBuilder'))->toBe($tab !== 'dashboard');
		}
	});

	it('makes the search the filter of the report pages', function () use ($capture): void {
		$events     = $capture(fn () => alarmmanager_web_filters(alarmmanager_report_filters(['tab' => 'events', 'query' => alarmmanager_default_search('events')]), 'events'));
		$conditions = $capture(fn () => alarmmanager_web_filters(alarmmanager_report_filters([]), 'conditions'));

		expect($events)->toContain('<section class="alarmmanagerSearch"')->toContain('Search events</h3>')
			->toContain('aria-expanded="true"')->toContain('<p class="alarmmanagerSearchSummary" hidden></p>');
		// The time window is a condition like any other, offered in the order of its spans.
		expect($events)->not->toContain('alarmmanagerSearchTime')->not->toContain('name="range"');
		preg_match('/data-query-fields="([^"]+)"/', $events, $match);
		$received = json_decode(html_entity_decode($match[1]), true)['received'];
		expect($received)->toBe(['label' => 'Received', 'operators' => ['last'], 'choices' => ['3600' => '1 hour', '21600' => '6 hours', '86400' => '24 hours', '604800' => '7 days', '2592000' => '30 days']]);
		expect($events)->toContain('<textarea name="query" maxlength="8192" hidden>' . html_escape('{"version":1,"conditions":[{"field":"received","operator":"last","value":"86400"}]}') . '</textarea>');
		expect($events)->not->toContain('Advanced filter JSON')->toContain('Without a Received condition, Events searches all time.');
		expect($events)->toContain('<button type="submit"')->toContain('href="alarmmanager.php?tab=events&amp;clear=1"');
		expect($events)->toContain('<details class="alarmmanagerSearchHelp">')->toContain('Mirrored collector events are included');

		expect($conditions)->toContain('Search active conditions</h3>')->not->toContain('Mirrored collector events')->not->toContain('&quot;received&quot;');
		expect($conditions)->toContain('<details class="alarmmanagerSearchHelp">');
	});

	it('gives the dashboard a time range and no search', function () use ($capture): void {
		$html = $capture(fn () => alarmmanager_dashboard_toolbar(alarmmanager_report_filters(['range' => 3600]), [], 0));

		expect($html)->toContain('<option value="3600" selected>')->not->toContain('type="submit"')->not->toContain('clear=1');
		expect($html)->not->toContain('alarmmanagerSearch')->toContain('Historical window uses UTC.');
	});

	it('uses the core box header that shows the remote connection state', function () use ($capture): void {
		$GLOBALS['alarmmanager_test_boxes'] = [];
		$capture(fn () => alarmmanager_dashboard_toolbar(alarmmanager_report_filters([]), [], 0));

		expect($GLOBALS['alarmmanager_test_boxes'][0])->toBe(['html_start_box', ['Alarm statistics', '100%', false, 3, 'center', '']]);
		expect($GLOBALS['alarmmanager_test_boxes'][1])->toBe(['html_end_box', [false]]);
	});

	it('rejects an invalid dashboard range before core validation can emit HTML or remember it', function (mixed $range): void {
		$GLOBALS['alarmmanager_test_request'] = ['range' => $range];
		$_SESSION['sess_am_dashboard_range']  = 86400;

		try {
			expect(static fn () => alarmmanager_view_filters())->toThrow(InvalidArgumentException::class, 'invalid_filter');
			expect($GLOBALS)->not->toHaveKey('alarmmanager_test_session_prefix');
			expect($_SESSION['sess_am_dashboard_range'])->toBe(86400);
		} finally {
			unset($_SESSION['sess_am_dashboard_range']);
		}
	})->with(['text' => '1h', 'negative' => -1, 'unsupported span' => '60', 'array' => [['3600']], 'integer overflow' => '999999999999999999999999999']);

	it('offers collectors and destinations by name in the search', function () use ($capture): void {
		$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => match (true) {
			str_contains($sql, 'FROM poller')                        => [['poller_id' => 1, 'name' => 'Main'], ['poller_id' => 2, 'name' => 'Branch']],
			str_contains($sql, 'FROM plugin_alarmmanager_endpoints') => [['id' => 9, 'name' => 'Slack'], ['id' => 4, 'name' => 'Pager']],
			default                                                  => []
		};
		$fields = static function (string $tab) use ($capture): array {
			preg_match('/data-query-fields="([^"]*)"/', $capture(fn () => alarmmanager_web_search(alarmmanager_report_filters([]), $tab)), $match);

			return json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
		};

		try {
			foreach (['dashboard', 'events', 'conditions'] as $tab) {
				$found = $fields($tab);
				expect($found['collector_id']['choices'])->toBe(['1' => 'Main', '2' => 'Branch']);
				expect($found)->not->toHaveKey('event_row_id')->not->toHaveKey('destination_id');
				expect($found['delivery_status']['choices'])->toBe(['pending' => 'Pending', 'leased' => 'Sending', 'completed' => 'Delivered', 'failed' => 'Failed']);
				expect($found['destination']['choices'])->toBe(['9' => 'Slack', '4' => 'Pager']);
				expect($found['attempt_destination']['choices'])->toBe($found['destination']['choices']);

				foreach (['collector_id', 'destination', 'attempt_destination'] as $field) {
					expect($found[$field]['custom'])->toBeTrue();
				}
				expect(array_column($found, 'column'))->toBe([]);
			}

			expect($fields('conditions')['acknowledged']['choices'])->toBe(['No', 'Yes']);
			expect($fields('events'))->not->toHaveKey('acknowledged');
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler']);
		}
	});

	it('leaves the remembered filters alone when asked to', function (): void {
		expect(alarmmanager_view_filters('')['range'])->toBe(86400);
		expect($GLOBALS['alarmmanager_test_session_prefix'])->toBe('');
		alarmmanager_view_filters();
		expect($GLOBALS['alarmmanager_test_session_prefix'])->toBe('sess_am_dashboard');
	});

	it('remembers each page its own search and drops one that no longer validates', function (): void {
		$stale                                = json_encode(['version' => 1, 'conditions' => [['field' => 'event_row_id', 'operator' => '=', 'value' => '1']]]);
		$valid                                = json_encode(['version' => 1, 'conditions' => [['field' => 'acknowledged', 'operator' => '=', 'value' => '1']]]);
		$_REQUEST['tab']                      = 'conditions';
		$_SESSION['sess_am_conditions_query'] = $valid;
		$_SESSION['sess_am_events_query']     = $stale;

		try {
			$GLOBALS['alarmmanager_test_request'] = ['tab' => 'conditions'];
			expect(alarmmanager_view_filters()['query'])->toBe($valid);
			expect($GLOBALS['alarmmanager_test_session_prefix'])->toBe('sess_am_conditions');

			// Events never sees the conditions search, and its own stale one gives way to a fresh search.
			$_REQUEST['tab']                      = 'events';
			$GLOBALS['alarmmanager_test_request'] = ['tab' => 'events'];
			expect(alarmmanager_view_filters()['query'])->toBe(alarmmanager_default_search('events'));
			expect($_SESSION)->not->toHaveKey('sess_am_events_query')->toHaveKey('sess_am_conditions_query');

			// A stale search submitted again is still refused.
			$GLOBALS['alarmmanager_test_request'] = ['tab' => 'events', 'query' => $stale];
			expect(static fn () => alarmmanager_view_filters())->toThrow(InvalidArgumentException::class);

			// A link to one event shows that event whatever Events last searched, and Events keeps that search.
			$severity                             = json_encode(['version' => 1, 'conditions' => [['field' => 'severity', 'operator' => '=', 'value' => 'critical']]]);
			$_SESSION['sess_am_events_query']     = $severity;
			$_REQUEST['event_id']                 = '5';
			$GLOBALS['alarmmanager_test_request'] = ['tab' => 'events'];
			expect([alarmmanager_view_filters()['query'], $_SESSION['sess_am_events_query']])->toBe(['', $severity]);
			unset($_REQUEST['event_id'], $_SESSION['sess_am_events_query']);

			// A first visit, or Clear, searches the last 24 hours; only Events has a time condition.
			$GLOBALS['alarmmanager_test_request'] = ['tab' => 'events'];
			expect(alarmmanager_view_filters()['query'])->toBe('{"version":1,"conditions":[{"field":"received","operator":"last","value":"86400"}]}');
			expect(alarmmanager_default_search('conditions'))->toBe('');

			// The dashboard has no search, whatever its address says.
			$_REQUEST['tab']                      = 'dashboard';
			$GLOBALS['alarmmanager_test_request'] = ['tab' => 'dashboard', 'query' => $valid];
			expect(alarmmanager_view_filters()['query'])->toBe('');
		} finally {
			unset($_REQUEST['tab'], $_REQUEST['event_id'], $_SESSION['sess_am_conditions_query'], $_SESSION['sess_am_events_query']);
			$GLOBALS['alarmmanager_test_request'] = [];
		}
	});

	it('answers a failed dashboard action with JSON and a failed page with text', function () use ($capture): void {
		$answer = static function (string $action) use ($capture): string {
			$GLOBALS['alarmmanager_test_request'] = ['action' => $action];

			return $capture(fn () => alarmmanager_view_error(new InvalidArgumentException('invalid_filter')));
		};

		expect(json_decode($answer('dashboard_card'), true))->toBe(['error' => 'Report unavailable or permission denied.']);
		expect($answer(''))->toBe('Report unavailable or permission denied.');
		unset($GLOBALS['alarmmanager_test_request']);
	});
});
