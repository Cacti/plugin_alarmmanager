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
		$common  = ['tab', 'current', 'query', 'range', 'source', 'severity', 'transition', 'status', 'endpoint_id'];
		$forms   = [
			'dashboard'  => [fn () => alarmmanager_dashboard_toolbar($filters, [], 0), ['job', 'reason', 'collector_id']],
			'events'     => [fn () => alarmmanager_web_filters($filters, 'events'), ['job', 'event_id', 'collector_id']],
			'conditions' => [fn () => alarmmanager_web_filters($filters, 'conditions'), ['reason', 'acknowledged']]
		];

		foreach ($forms as $tab => [$print, $extra]) {
			$html     = $capture($print);
			$expected = array_merge($common, $extra);
			sort($expected);
			expect($names($html))->toBe($expected);
			expect($html)->toContain('<input type="hidden" name="tab" value="' . $tab . '">');
			expect($html)->toContain('href="alarmmanager.php?tab=' . $tab . '&amp;clear=1"');
			expect($html)->toContain('Historical window uses UTC.');
			expect($html)->toContain('<details class="alarmmanagerAdvanced">');
			expect(str_contains($html, '<table class="filterTable">'))->toBe($tab !== 'dashboard');
			expect(substr_count($html, 'role="note"'))->toBe($tab === 'events' ? 1 : 0);
		}
	});

	it('opens the advanced section when one of its filters is set', function () use ($capture): void {
		$open = static fn (array $input, string $tab): bool => str_contains($capture(fn () => alarmmanager_web_advanced_filters(alarmmanager_report_filters($input), $tab)), '<details class="alarmmanagerAdvanced" open>');

		expect($open(['source' => 'thold', 'severity' => 'major'], 'events'))->toBeFalse();
		expect($open(['acknowledged' => '0'], 'conditions'))->toBeTrue();
		expect($open(['acknowledged' => '0'], 'events'))->toBeFalse();
		expect($open(['job' => 'attempt'], 'events'))->toBeTrue();
		expect($open(['reason' => 'cooldown'], 'dashboard'))->toBeTrue();
		expect($open(['query' => '{"version":1,"conditions":[{"field":"source","operator":"=","value":"thold"}]}'], 'dashboard'))->toBeTrue();
	});

	it('selects the submitted value, also one that is not offered', function (): void {
		$field = static fn (string $key, array $input): string => alarmmanager_filter_field($key, alarmmanager_report_filters($input))[1];

		expect($field('acknowledged', []))->toContain('<option value="" selected>')->toContain('<option value="0">');
		expect($field('acknowledged', ['acknowledged' => '0']))->toContain('<option value="0" selected>')->toContain('<option value="">');
		expect($field('collector_id', ['collector_id' => 7]))->toContain('<option value="0">')->toContain('<option value="7" selected>7</option>');
		expect($field('range', ['range' => 3600]))->toContain('<option value="3600" selected>');
		expect($field('event_id', ['event_id' => 12]))->toContain('value="12"');
		expect(static fn () => alarmmanager_filter_field('nosuch', []))->toThrow(InvalidArgumentException::class);
	});

	it('names mirrored collectors and explains their events', function () use ($capture): void {
		$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => str_contains($sql, 'plugin_alarmmanager_remote_history') ? [['poller_id' => 2, 'name' => 'Branch'], ['poller_id' => 3, 'name' => '']] : [];

		try {
			expect(alarmmanager_filter_choices('collector_id'))->toBe([0 => 'Local and mirrored collectors', 2 => '2 - Branch (mirrored)', 3 => '3 - ']);
			expect($capture(fn () => alarmmanager_web_filters(alarmmanager_report_filters(['collector_id' => 2]), 'events')))->toContain('Mirrored events carry no Record ID');
		} finally {
			unset($GLOBALS['alarmmanager_test_query_handler']);
		}
	});

	it('leaves the remembered filters alone when asked to', function (): void {
		expect(alarmmanager_view_filters('')['range'])->toBe(86400);
		expect($GLOBALS['alarmmanager_test_session_prefix'])->toBe('');
		alarmmanager_view_filters();
		expect($GLOBALS['alarmmanager_test_session_prefix'])->toBe('sess_am');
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
