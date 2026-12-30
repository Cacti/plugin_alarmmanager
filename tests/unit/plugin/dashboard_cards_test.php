<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Dashboard cards', function (): void {
	beforeEach(function (): void {
		alarmmanager_test_load('includes/dashboard_cards.php');
		$GLOBALS['alarmmanager_test_log'] = [];
	});

	$admin  = ['user_id' => 1, 'admin' => true, 'device_sql' => '1 = 1'];
	$viewer = ['user_id' => 5, 'admin' => false, 'device_sql' => 'e.device_id IN (42)'];

	/**
	 * Answer card queries by SQL fragment and record them.
	 *
	 * @param array<string, list<array<string, mixed>>> $rows
	 */
	$answer = static function (array $rows): void {
		$GLOBALS['alarmmanager_test_queries']       = [];
		$GLOBALS['alarmmanager_test_query_handler'] = static function (string $sql, array $params) use ($rows): array {
			$GLOBALS['alarmmanager_test_queries'][] = $sql;

			foreach ($rows as $fragment => $result) {
				if (str_contains($sql, $fragment)) {
					return $result;
				}
			}

			return [];
		};
	};

	/** Query strings of every link in the HTML, parsed. */
	$links = static function (string $html): array {
		preg_match_all('/href="([^"]*)"/', $html, $matches);

		return array_map(static function (string $href): array {
			parse_str((string) parse_url(html_entity_decode($href), PHP_URL_QUERY), $query);

			return $query;
		}, $matches[1]);
	};

	it('lists the cards in the agreed order and size', function () use ($admin, $viewer): void {
		$meta = alarmmanager_dashboard_card_meta();

		expect(array_map(static fn (array $card): int => $card['span'], $meta))->toBe(['overview' => 4, 'transitions' => 4, 'severity' => 2, 'source' => 2, 'deliveries' => 2, 'attempts' => 2, 'suppression' => 4, 'endpoints' => 4, 'queues' => 4, 'workers' => 4]);
		expect(array_keys(array_filter($meta, static fn (array $card): bool => $card['admin'])))->toBe(['workers']);
		expect(array_keys(array_filter($meta, static fn (array $card): bool => $card['live'])))->toBe(['overview', 'queues', 'workers']);
		expect(array_keys(array_filter($meta, static fn (array $card): bool => $card['expandable'])))->toBe(['source', 'suppression', 'endpoints', 'queues', 'workers']);
		expect(alarmmanager_dashboard_available_cards($admin))->toBe(array_keys($meta));
		expect(alarmmanager_dashboard_available_cards($viewer))->toBe(array_values(array_diff(array_keys($meta), ['workers'])));
	});

	it('wraps every card in the card chrome', function () use ($admin, $answer): void {
		$answer([]);

		foreach (alarmmanager_dashboard_card_meta() as $card => $meta) {
			$html = alarmmanager_dashboard_render_card($card, $admin, alarmmanager_report_filters([]), true);

			expect($html)->toStartWith('<section class="ccCard ccW' . $meta['span']);
			expect($html)->toContain('data-card="' . $card . '"');
			expect($html)->toContain('data-live="' . ($meta['live'] ? '1' : '0') . '"');
			expect(str_contains($html, 'data-expandable="1"'))->toBe($meta['expandable']);
			expect(str_contains($html, 'data-tool="expand"'))->toBe($meta['expandable']);
			// Only an expandable card can open expanded.
			expect($html)->toContain('data-expanded="' . ($meta['expandable'] ? '1' : '0') . '"');
			expect(str_contains($html, 'ccCardExpanded'))->toBe($meta['expandable']);
			expect($html)->toMatch('/data-severity="(up|warn|down|none)"/');
			expect($html)->toContain('class="ccDrag"');

			foreach (['maximize', 'refresh', 'remove'] as $tool) {
				expect($html)->toContain('data-tool="' . $tool . '"');
			}
		}

		expect($GLOBALS['alarmmanager_test_log'])->toBe([]);
		expect(alarmmanager_dashboard_render_card('queues', $admin, alarmmanager_report_filters([])))->toContain('data-expanded="0"');
	});

	it('colours the header from the state of the card', function () use ($admin, $answer): void {
		$state = static function (string $label) use ($admin, $answer): string {
			$answer(['d.status AS label' => $label === '' ? [] : [['label' => $label, 'count' => 1]]]);
			preg_match('/data-severity="(\w+)"/', alarmmanager_dashboard_render_card('deliveries', $admin, alarmmanager_report_filters([])), $match);

			return $match[1];
		};

		expect(array_map($state, ['failed', 'pending', 'completed', '']))->toBe(['down', 'warn', 'up', 'none']);
	});

	it('never renders a card the viewer may not see', function () use ($viewer, $answer): void {
		$answer(['plugin_alarmmanager_workers' => [['role' => 'delivery', 'status' => 'idle', 'pid' => 1, 'poller_id' => 1, 'age_seconds' => 1]]]);

		expect(alarmmanager_dashboard_render_card('workers', $viewer, alarmmanager_report_filters([])))->toBe('');
		expect(alarmmanager_dashboard_render_card('unknown', $viewer, alarmmanager_report_filters([])))->toBe('');
		expect($GLOBALS['alarmmanager_test_queries'])->toBe([]);
	});

	it('keeps the device scope of the viewer in every query of every card', function () use ($viewer, $answer): void {
		$answer([]);

		foreach (alarmmanager_dashboard_available_cards($viewer) as $card) {
			$GLOBALS['alarmmanager_test_queries'] = [];
			alarmmanager_dashboard_render_card($card, $viewer, alarmmanager_report_filters([]));
			$queries = array_filter($GLOBALS['alarmmanager_test_queries'], static fn (string $sql): bool => !str_contains($sql, 'alarmmanager_notifications_paused'));

			expect($queries)->not->toBe([]);

			foreach ($queries as $sql) {
				expect($sql)->toContain('(e.device_id IN (42))');
			}
		}
	});

	it('shows a notice instead of breaking the page when a card fails', function () use ($admin): void {
		$GLOBALS['alarmmanager_test_query_handler'] = static fn () => throw new RuntimeException('database gone');
		$html                                       = alarmmanager_dashboard_render_card('source', $admin, alarmmanager_report_filters([]));

		expect($html)->toContain('<div class="ccCardBody"><p class="ccEmpty">Statistics unavailable.</p></div>');
		expect($html)->toContain('data-severity="none"');
		expect(implode("\n", $GLOBALS['alarmmanager_test_log']))->toContain('dashboard card source failed: card_render_failed')->not->toContain('database gone');
	});

	it('shows only current state on the overview', function () use ($admin, $viewer, $answer, $links): void {
		$answer([
			'AS active'         => [['active' => 5, 'acknowledged' => 2]],
			'AS total'          => [['total' => 1]],
			'j.status AS label' => [['label' => 'pending', 'count' => 7, 'oldest_age_seconds' => 5], ['label' => 'failed', 'count' => 3, 'oldest_age_seconds' => 9]]
		]);
		$applied = [['field' => 'hostname', 'operator' => 'contains', 'value' => 'web']];
		$filters = alarmmanager_report_filters(['source' => 'thold', 'query' => json_encode(['version' => 1, 'conditions' => $applied])]);
		$html    = alarmmanager_dashboard_render_card('overview', $admin, $filters);
		$queries = $links($html);
		$search  = static fn (array $link): array => json_decode($link['query'], true)['conditions'];

		preg_match_all('/ccTileValue">([^<]*)</', $html, $values);
		expect($values[1])->toBe(['6', '2', '7', '3', 'Running']);
		expect($html)->toContain('data-severity="down"');
		expect($queries)->toHaveCount(5);
		// Each number keeps the applied search and adds its own condition, which the list it opens shows.
		expect([$queries[0]['tab'], $queries[0]['source'], $search($queries[0])])->toBe(['conditions', 'thold', $applied]);
		expect([$queries[1]['tab'], $search($queries[1])])->toBe(['conditions', [['rows' => $applied], ['join' => 'AND', 'field' => 'acknowledged', 'operator' => '=', 'value' => '1']]]);
		expect([$queries[2]['tab'], $queries[2]['current'], $search($queries[2])[1]])->toBe(['events', '1', ['join' => 'AND', 'field' => 'delivery_status', 'operator' => '=', 'value' => 'pending']]);
		expect([$queries[3]['current'], $search($queries[3])[1]['value']])->toBe(['1', 'failed']);

		foreach (array_slice($queries, 0, 4) as $link) {
			expect(AlarmManager\QueryBuilder::compile($link['query'], alarmmanager_report_query_fields($link['tab']))['sql'])->toContain('LIKE ?');
		}
		expect($html)->toContain('/cacti/plugins/alarmmanager/alarmmanager_admin.php?section=queue');

		foreach ($GLOBALS['alarmmanager_test_queries'] as $sql) {
			expect($sql)->not->toContain('received_at >=');
		}

		expect(alarmmanager_dashboard_render_card('overview', $viewer, $filters))->not->toContain('alarmmanager_admin.php');

		$answer(['alarmmanager_notifications_paused' => [['value' => '1']]]);
		$html = alarmmanager_dashboard_render_card('overview', $admin, $filters);
		expect($html)->toContain('ccTileValue">Paused<');
		expect($html)->toContain('data-severity="warn"');
	});

	it('links every number to the records behind it', function () use ($admin, $answer, $links): void {
		$answer([
			'AS bucket'          => [['bucket' => 1699999200, 'label' => 'raised', 'count' => 2]],
			'e.severity AS label'=> [['label' => 'critical', 'count' => 3]],
			'e.source AS label'  => [['label' => 'syslog', 'count' => 4]],
			'd.status AS label'  => [['label' => 'failed', 'count' => 1]],
			'a.outcome AS label' => [['label' => 'retry', 'count' => 5]],
			'r.reason AS label'  => [['label' => 'cooldown', 'count' => 6]],
			'AS average_ms'      => [['endpoint_id' => '9', 'label' => 'Slack', 'attempts' => 2, 'successes' => 2, 'average_ms' => 10]],
			'_jobs AS j'         => [['label' => 'leased', 'count' => 1, 'oldest_age_seconds' => 5]],
			'_deliveries AS j'   => [['label' => 'pending', 'count' => 1, 'oldest_age_seconds' => 5]]
		]);
		$applied  = [['field' => 'hostname', 'operator' => 'contains', 'value' => 'web']];
		$filters  = alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000, 'query' => json_encode(['version' => 1, 'conditions' => $applied])]);
		$expected = [
			'transitions' => [[], ['transition', 'raised']],
			'severity'    => [['severity' => 'critical'], null],
			'source'      => [['source' => 'syslog'], null],
			'deliveries'  => [[], ['delivery_status', 'failed']],
			'attempts'    => [[], ['attempt_outcome', 'retry']],
			'suppression' => [[], ['decision_reason', 'cooldown']],
			'endpoints'   => [[], ['destination', '9']],
			'queues'      => [['current' => '1'], ['processing_status', 'leased']]
		];

		foreach ($expected as $card => [$query, $condition]) {
			$found  = $links(alarmmanager_dashboard_render_card($card, $admin, $filters));
			$search = json_decode($found[0]['query'], true)['conditions'];

			expect($found)->toHaveCount(['transitions' => 5, 'queues' => 2][$card] ?? 1);
			expect(array_intersect_key($found[0], $query))->toEqual($query);
			expect([$found[0]['tab'], $found[0]['range'], $found[0]['until'], $found[0]['current']])->toBe(['events', '3600', '1700000000', $query['current'] ?? '0']);
			expect(array_keys($found[0]))->toBe(['tab', 'range', 'until', 'severity', 'source', 'query', 'current', 'page']);
			expect($search)->toBe($condition === null ? $applied : [['rows' => $applied], ['join' => 'AND', 'field' => $condition[0], 'operator' => '=', 'value' => $condition[1]]]);
			expect(AlarmManager\QueryBuilder::compile($found[0]['query'], alarmmanager_report_query_fields('events'))['params'])->toContain('%web%');

			if ($card === 'queues') {
				expect([json_decode($found[1]['query'], true)['conditions'][1]['field'], $found[1]['current']])->toBe(['delivery_status', '1']);
			}
		}

		// Without an applied search a link carries only its own condition.
		$found = $links(alarmmanager_dashboard_render_card('deliveries', $admin, alarmmanager_report_filters([])));
		expect(json_decode($found[0]['query'], true))->toBe(['version' => 1, 'conditions' => [['field' => 'delivery_status', 'operator' => '=', 'value' => 'failed']]]);
	});

	it('draws donuts with a linked legend', function () use ($admin, $answer): void {
		$answer(['e.severity AS label' => [['label' => 'info', 'count' => 5], ['label' => 'major', 'count' => 3], ['label' => 'warning', 'count' => 1], ['label' => 'critical', 'count' => 1]]]);
		$html = alarmmanager_dashboard_render_card('severity', $admin, alarmmanager_report_filters([]));

		// Every severity keeps its own slot, so its colour never depends on which others are present.
		expect($GLOBALS['alarmmanager_test_charts'])->toEqual([[
			['label' => 'critical', 'percent' => 10],
			['label' => 'major', 'percent' => 30],
			['label' => 'minor', 'percent' => 0],
			['label' => 'warning', 'percent' => 10],
			['label' => 'clear', 'percent' => 0],
			['label' => 'info', 'percent' => 50]
		]]);
		expect($html)->toContain('alarmmanagerSeverityLegend');
		expect($html)->not->toContain('minor: 0');
		expect($html)->toContain('aria-label="10"');
		expect($html)->toMatch('~<span class="ccStackChip ccStackChip--s2"></span><a href="[^"]*&amp;severity=major&amp;[^"]*">major: 3</a>~');
		expect($html)->not->toContain('ccDistRow');
	});

	/** Cacti 1.2.32's top-tab loader keeps only the page up to its second '</title>', so a tooltip there cut the dashboard short. */
	it('keeps SVG titles out of the donuts', function () use ($admin, $answer): void {
		$answer(['AS label' => [['label' => 'major', 'count' => 1], ['label' => 'clear', 'count' => 1]]]);

		foreach (['severity', 'deliveries', 'attempts'] as $card) {
			expect(alarmmanager_dashboard_render_card($card, $admin, alarmmanager_report_filters([])))->toContain('<circle>')->not->toContain('<title>');
		}
	});

	it('tells abandoned attempts apart from failures', function () use ($admin, $answer): void {
		$answer(['a.outcome AS label' => [['label' => 'success', 'count' => 2], ['label' => 'abandoned', 'count' => 1], ['label' => 'failure', 'count' => 1]]]);
		alarmmanager_dashboard_render_card('attempts', $admin, alarmmanager_report_filters([]));

		expect(array_column($GLOBALS['alarmmanager_test_charts'][0], 'severity', 'label'))->toBe(['failure' => 'down', 'abandoned' => 'none', 'success' => 'up']);
	});

	it('draws the transitions trend over every bucket of the window', function () use ($admin, $answer): void {
		$answer(['AS bucket' => [['bucket' => '1699996380', 'label' => 'raised', 'count' => 2], ['bucket' => 1699999980, 'label' => 'raised', 'count' => 4], ['bucket' => 1699999980, 'label' => 'recovered', 'count' => 1]]]);
		$html                 = alarmmanager_dashboard_render_card('transitions', $admin, alarmmanager_report_filters(['range' => 3600, 'until' => 1700000000]));
		[$raised, $recovered] = $GLOBALS['alarmmanager_test_charts'][0];

		expect($GLOBALS['alarmmanager_test_charts'][0])->toHaveCount(5);
		expect($raised['values'])->toHaveCount(61);
		expect([$raised['label'], $raised['values'][0], $raised['values'][1], $raised['values'][60]])->toBe(['raised', 2, 0, 4]);
		expect(array_sum($recovered['values']))->toBe(1);
		expect($html)->toContain('<div class="alarmmanagerTrend"><svg');
		expect(substr_count($html, 'class="ccTile '))->toBe(5);
	});

	it('renders empty cards without a chart', function () use ($admin, $answer): void {
		$answer([]);

		foreach (['severity', 'source', 'deliveries', 'attempts', 'suppression', 'endpoints', 'queues', 'workers'] as $card) {
			expect(alarmmanager_dashboard_render_card($card, $admin, alarmmanager_report_filters([])))->toContain('<p class="ccEmpty">');
		}

		$html = alarmmanager_dashboard_render_card('transitions', $admin, alarmmanager_report_filters([]));
		expect(substr_count($html, 'ccTileValue">0<'))->toBe(5);
		expect($GLOBALS['alarmmanager_test_charts'])->toBe([]);
	});

	it('keeps long names in the row, escaped, with the full text as title', function () use ($admin, $answer): void {
		$name = str_repeat('endpoint-', 28) . '"<b>';
		$answer(['AS average_ms' => [['endpoint_id' => 9, 'label' => $name, 'attempts' => 2, 'successes' => 2, 'average_ms' => 10]]]);

		expect(alarmmanager_dashboard_render_card('endpoints', $admin, alarmmanager_report_filters([])))->toContain('<span class="ccDistLabel" title="' . html_escape($name) . '">');
	});

	it('falls back to bars and tiles on a core without the chart helpers', function (): void {
		$script = 'function html_escape($v) { return htmlspecialchars((string) $v, ENT_QUOTES); } function __($t, ...$a) { array_pop($a); return $a ? vsprintf($t, $a) : $t; }'
			. ' define("POLLER_VERBOSITY_MEDIUM", 5); require ' . var_export(dirname(__DIR__, 3) . '/includes/dashboard_cards.php', true) . ';'
			. ' $f = alarmmanager_report_filters([]);'
			. ' echo alarmmanager_dashboard_page_body("severity", [["label" => "critical", "count" => 3]], $f), alarmmanager_dashboard_page_body("transitions", [["bucket" => 0, "label" => "raised", "count" => 3]], $f);';
		$html = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script));

		expect($html)->toContain('class="ccDistRow ');
		expect(substr_count($html, 'class="ccTile '))->toBe(5);
		expect($html)->not->toContain('<svg');
	});
});
