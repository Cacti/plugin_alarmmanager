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

if (!function_exists('csrf_get_tokens')) {
	function csrf_get_tokens() {
		return 'sid:"token"';
	}
}

if (!function_exists('validate_store_request_vars')) {
	function validate_store_request_vars($filters, $sess_prefix = '') {
		$GLOBALS['alarmmanager_test_session_prefix'] = $sess_prefix;
	}
}

if (!function_exists('get_request_var')) {
	function get_request_var($name, $default = '') {
		return $GLOBALS['alarmmanager_test_request'][$name] ?? $default;
	}
}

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

		$html = $capture(fn () => alarmmanager_dashboard_markup(['user_id' => 1, 'admin' => false, 'device_sql' => '1 = 1'], alarmmanager_report_filters([])));

		preg_match_all('/<section[^>]* data-card="([a-z]+)"/', $html, $cards);
		expect($cards[1])->toBe(['queues', 'overview']);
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
			'dashboard'  => fn () => alarmmanager_dashboard_toolbar($filters, [], 0),
			'events'     => fn () => alarmmanager_web_filters($filters, 'events'),
			'conditions' => fn () => alarmmanager_web_filters($filters, 'conditions')
		];

		foreach ($forms as $tab => $print) {
			$html = $capture($print);
			expect($names($html))->toBe(['current', 'query', 'range', 'severity', 'source', 'tab']);
			expect($html)->toContain('<input type="hidden" name="tab" value="' . $tab . '">');
			expect($html)->toContain('href="alarmmanager.php?tab=' . $tab . '&amp;clear=1"');
			expect($html)->toContain('Historical window uses UTC.');
			expect($html)->toContain('<details class="alarmmanagerAdvanced">');
			expect(str_contains($html, '<table class="filterTable">'))->toBe($tab !== 'dashboard');
			expect(substr_count($html, 'role="note"'))->toBe($tab === 'events' ? 1 : 0);
		}
	});

	it('opens the advanced section when a search is applied', function () use ($capture): void {
		$open = static fn (array $input, string $tab): bool => str_contains($capture(fn () => alarmmanager_web_advanced_filters(alarmmanager_report_filters($input), $tab)), '<details class="alarmmanagerAdvanced" open>');

		expect($open(['source' => 'thold', 'severity' => 'major'], 'events'))->toBeFalse();
		expect($open(['query' => '{"version":1,"conditions":[{"field":"source","operator":"=","value":"thold"}]}'], 'dashboard'))->toBeTrue();
	});

	it('selects the submitted value', function (): void {
		$field = static fn (string $key, array $input): string => alarmmanager_filter_field($key, alarmmanager_report_filters($input))[1];

		expect($field('range', ['range' => 3600]))->toContain('<option value="3600" selected>')->toContain('<option value="86400">');
		expect($field('severity', ['severity' => 'major']))->toContain('<option value="major" selected>')->toContain('<option value="">');
		expect($field('source', ['source' => 'thold']))->toContain('value="thold"');
		expect(static fn () => alarmmanager_filter_field('nosuch', []))->toThrow(InvalidArgumentException::class);
	});

	it('offers collectors and destinations by name in the search', function () use ($capture): void {
		$GLOBALS['alarmmanager_test_query_handler'] = static fn (string $sql): array => match (true) {
			str_contains($sql, 'FROM poller')                        => [['poller_id' => 1, 'name' => 'Main'], ['poller_id' => 2, 'name' => 'Branch']],
			str_contains($sql, 'FROM plugin_alarmmanager_endpoints') => [['id' => 9, 'name' => 'Slack'], ['id' => 4, 'name' => 'Pager']],
			default                                                  => []
		};
		$fields = static function (string $tab) use ($capture): array {
			preg_match('/data-query-fields="([^"]*)"/', $capture(fn () => alarmmanager_web_advanced_filters(alarmmanager_report_filters([]), $tab)), $match);

			return json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
		};

		try {
			foreach (['dashboard', 'events', 'conditions'] as $tab) {
				$found = $fields($tab);
				expect($found['collector_id']['choices'])->toBe(['1' => 'Main', '2' => 'Branch']);
				expect($found)->not->toHaveKey('event_row_id')->not->toHaveKey('destination_id');
				expect($found['delivery_status']['choices'])->toBe(['pending' => 'Pending', 'leased' => 'Sending', 'completed' => 'Delivered', 'failed' => 'Failed']);
				expect($found['destination']['choices'])->toBe(['9' => 'Slack', '4' => 'Pager']);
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
