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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
 | The list of statistics cards and their server-rendered markup, built    |
 | from the shared Card API widgets (card-widgets.css) so the bodies        |
 | display without the dashboard's JavaScript, for example in Intropage.   |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/reports.php');

const ALARMMANAGER_DASHBOARD_TRANSITIONS = ['raised', 'recovered', 'occurrence', 'updated', 'reminder'];

/**
 * The one list of statistics cards, in default order. The dashboard, its saved
 * layouts and the Intropage panels all derive from it. A title must fit
 * Intropage's 30 character limit; the description is the Intropage panel's,
 * which always counts the last 24 hours. Live cards show current state, whatever
 * the time window, and are the ones the short refresh interval reloads.
 *
 * @return array<string, array{title: string, description: string, span: int, expandable: bool, admin: bool, live: bool}>
 */
function alarmmanager_dashboard_card_meta(): array {
	$cards = [
		'overview'    => [__('Alarm overview', 'alarmmanager'), __('Active and acknowledged conditions, queued and failed deliveries, and whether delivery is running.', 'alarmmanager'), 4],
		'transitions' => [__('Transitions received', 'alarmmanager'), __('Alarm transitions received in the last 24 hours, by kind.', 'alarmmanager'), 4],
		'severity'    => [__('Severity breakdown', 'alarmmanager'), __('Alarm events received in the last 24 hours, by severity.', 'alarmmanager'), 2],
		'source'      => [__('Source breakdown (top 10)', 'alarmmanager'), __('The ten alarm sources with the most events in the last 24 hours.', 'alarmmanager'), 2],
		'deliveries'  => [__('Delivery jobs created', 'alarmmanager'), __('Delivery jobs created in the last 24 hours, by status.', 'alarmmanager'), 2],
		'attempts'    => [__('Attempts started', 'alarmmanager'), __('Delivery attempts started in the last 24 hours, by outcome.', 'alarmmanager'), 2],
		'suppression' => [__('Routing and suppression', 'alarmmanager'), __('Routing and suppression decisions made in the last 24 hours, by reason.', 'alarmmanager'), 4],
		'endpoints'   => [__('Endpoint performance (top 10)', 'alarmmanager'), __('Successful attempts and average duration of the ten busiest endpoints in the last 24 hours.', 'alarmmanager'), 4],
		'queues'      => [__('Current queues', 'alarmmanager'), __('Processing and delivery jobs that are pending, in progress or failed.', 'alarmmanager'), 4],
		'workers'     => [__('Current worker health', 'alarmmanager'), __('Alarm Manager worker processes on the main poller and their heartbeats.', 'alarmmanager'), 4]
	];
	$meta = [];

	foreach ($cards as $card => [$title, $description, $span]) {
		$meta[$card] = [
			'title'       => $title,
			'description' => $description,
			'span'        => $span,
			'expandable'  => in_array($card, ['source', 'suppression', 'endpoints', 'queues', 'workers'], true),
			'admin'       => $card === 'workers',
			'live'        => in_array($card, ['overview', 'queues', 'workers'], true)
		];
	}

	return $meta;
}
/**
 * The cards a viewer may see, in default order.
 *
 * @param array<string, mixed> $scope
 *
 * @return list<string>
 */
function alarmmanager_dashboard_available_cards(array $scope): array {
	return array_keys(array_filter(alarmmanager_dashboard_card_meta(), static fn (array $card): bool => $scope['admin'] || !$card['admin']));
}

/** Card API severity token (up, warn, down or none) for one row label of a card. */
function alarmmanager_dashboard_label_tone(string $card, string $label): string {
	$tones = [
		'transitions' => ['raised' => 'down', 'recovered' => 'up'],
		'severity'    => ['critical' => 'down', 'major' => 'down', 'minor' => 'warn', 'warning' => 'warn', 'info' => 'up', 'clear' => 'up'],
		'deliveries'  => ['failed' => 'down', 'pending' => 'warn', 'leased' => 'warn', 'completed' => 'up'],
		'attempts'    => ['failure' => 'down', 'abandoned' => 'down', 'retry' => 'warn', 'in_progress' => 'warn', 'success' => 'up'],
		'queues'      => ['failed' => 'down', 'pending' => 'warn', 'leased' => 'warn']
	];

	return $tones[$card][$label] ?? 'none';
}
/**
 * Card API severity token for one row of a card's data.
 *
 * @param array<string, mixed> $row
 */
function alarmmanager_dashboard_row_tone(string $card, array $row): string {
	return match ($card) {
		'endpoints' => (int) $row['successes'] === 0 ? 'down' : ((int) $row['successes'] < (int) $row['attempts'] ? 'warn' : 'up'),
		// A worker that exited cleanly records "stopped" and is not expected to heartbeat.
		'workers'   => $row['status'] === 'stopped' ? 'none' : ((int) $row['age_seconds'] > 30 ? 'down' : 'up'),
		'queues'    => (int) $row['count'] > 0 ? alarmmanager_dashboard_label_tone('queues', (string) $row['label']) : 'up',
		default     => alarmmanager_dashboard_label_tone($card, (string) $row['label'])
	};
}
/**
 * Totals per transition kind from the bucketed transitions rows.
 *
 * @param list<array<string, mixed>> $rows
 *
 * @return array<string, int>
 */
function alarmmanager_dashboard_transition_totals(array $rows): array {
	$totals = array_fill_keys(ALARMMANAGER_DASHBOARD_TRANSITIONS, 0);

	foreach ($rows as $row) {
		if (isset($totals[$row['label']])) {
			$totals[$row['label']] += (int) $row['count'];
		}
	}

	return $totals;
}
/**
 * Overall state of one card: crit, warn, ok, or none when it has nothing to report.
 *
 * @param array<int|string, mixed> $data The card's alarmmanager_dashboard_card_data() result.
 */
function alarmmanager_dashboard_card_severity(string $card, array $data): string {
	$tones = [];

	if ($card === 'overview') {
		return $data['failed'] > 0 ? 'crit' : ($data['paused'] || $data['active'] > $data['acknowledged'] ? 'warn' : 'ok');
	}

	if ($card === 'queues') {
		foreach ($data as $rows) {
			foreach ($rows as $row) {
				$tones[] = alarmmanager_dashboard_row_tone('queues', $row);
			}
		}
	} elseif (!$data) {
		return 'none';
	} elseif ($card === 'transitions') {
		$totals = alarmmanager_dashboard_transition_totals($data);

		return $totals['raised'] > $totals['recovered'] ? 'warn' : 'ok';
	} else {
		foreach ($data as $row) {
			$tones[] = alarmmanager_dashboard_row_tone($card, $row);
		}
	}

	return in_array('down', $tones, true) ? 'crit' : (in_array('warn', $tones, true) ? 'warn' : 'ok');
}
/**
 * Card API distribution rows: label, proportional bar and value. A row with an href opens the list behind its number.
 *
 * @param list<array{label: string, value: float|int, display: string, tone: string, href?: string}> $rows
 */
function alarmmanager_dashboard_distribution(array $rows, float $max = 0): string {
	foreach ($rows as $row) {
		$max = max($max, (float) $row['value']);
	}

	$html = '';

	foreach ($rows as $row) {
		$percent = $max > 0 ? min(100, 100 * (float) $row['value'] / $max) : 0;
		// Inline style as in alarmmanager_dashboard_tiles(): Intropage does not load the plugin stylesheet.
		$open = isset($row['href']) ? 'a class="ccDistRow alarmmanagerDashTileLink" href="' . html_escape($row['href']) . '" style="color:inherit;text-decoration:none"' : 'div class="ccDistRow"';
		$html .= '<' . $open . '><span class="ccDistLabel" title="' . html_escape($row['label']) . '">' . html_escape($row['label']) . '</span>'
			. '<span class="ccDistTrack"><span class="ccDistFill ccDistFill--' . $row['tone'] . '" style="width:' . number_format($percent, 2, '.', '') . '%"></span></span>'
			. '<span class="ccDistValue">' . html_escape($row['display']) . '</span></' . (isset($row['href']) ? 'a' : 'div') . '>';
	}

	return $html;
}
/** Card API empty-state line. */
function alarmmanager_dashboard_empty(string $text): string {
	return '<p class="ccEmpty">' . html_escape($text) . '</p>';
}
/**
 * Keep a list within a row budget: when it does not fit, show (budget - 1)
 * rows, at least one, and leave the last row for the "+N more" line.
 *
 * @param list<mixed> $items
 *
 * @return array{0: list<mixed>, 1: int} The visible items and how many were cut.
 */
function alarmmanager_dashboard_budget(array $items, int $limit, int $per_row = 1): array {
	if ($limit < 1 || count($items) <= $limit * $per_row) {
		return [$items, 0];
	}

	$visible = array_slice($items, 0, max(1, $limit - 1) * $per_row);

	return [$visible, count($items) - count($visible)];
}
/** One muted "+N more" line linking to the full dashboard, or nothing when no row was cut. */
function alarmmanager_dashboard_more(int $hidden): string {
	global $config;

	if ($hidden < 1) {
		return '';
	}

	return '<p class="ccEmpty"><a href="' . html_escape(($config['url_path'] ?? '') . 'plugins/alarmmanager/alarmmanager.php?tab=dashboard') . '">' . html_escape(__('+%d more', $hidden, 'alarmmanager')) . '</a></p>';
}
/**
 * Report URL listing the events behind one number: the card's window, scope and
 * filters, every one set explicitly so a filter remembered in the session cannot
 * hide rows, with the number's own filters on top. The list shows events by the
 * time they were received, so a number that counts jobs or attempts can differ.
 *
 * @param array<string, mixed>      $filters The alarmmanager_report_filters() the card was counted with.
 * @param array<string, int|string> $extra   Filters selecting the number's own rows.
 */
function alarmmanager_dashboard_events_url(array $filters, array $extra): string {
	global $config;

	$query = array_replace([
		'tab'          => 'events',
		'range'        => (int) $filters['range'],
		'until'        => (int) $filters['until'],
		'transition'   => (string) $filters['transition'],
		'severity'     => (string) $filters['severity'],
		'source'       => (string) $filters['source'],
		'collector_id' => (int) $filters['collector_id'],
		'query'        => (string) $filters['query'],
		'job'          => (string) $filters['job'],
		'status'       => (string) $filters['status'],
		'reason'       => (string) $filters['reason'],
		'endpoint_id'  => (int) $filters['endpoint_id'],
		'event_id'     => 0,
		'current'      => '0',
		'acknowledged' => '',
		'page'         => 1
	], $extra);

	return ($config['url_path'] ?? '') . 'plugins/alarmmanager/alarmmanager.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
}
/**
 * The href of one row of a card, or nothing for a viewer without filters.
 * Event counts obey every filter. Delivery, attempt, decision and queue counts
 * ignore the status, reason and destination filters, so their lists clear them.
 *
 * @param array<string, mixed> $row
 * @param array<string, mixed> $filters
 * @param string               $queue   The queue of a queues row: processing or delivery.
 *
 * @return array{href?: string}
 */
function alarmmanager_dashboard_row_link(string $card, array $row, array $filters, string $queue = ''): array {
	if (!$filters) {
		return [];
	}

	$label = (string) $row['label'];
	$extra = match ($card) {
		'transitions' => ['transition' => $label],
		'severity'    => ['severity' => $label],
		'source'      => ['source' => $label],
		'deliveries'  => ['job' => 'delivery', 'status' => $label],
		'attempts'    => ['job' => 'attempt', 'status' => $label],
		'suppression' => ['reason' => $label],
		'endpoints'   => ['job' => 'attempt', 'endpoint_id' => (int) $row['endpoint_id']],
		default       => ['job' => $queue, 'status' => $label, 'current' => '1']
	};

	if (!in_array($card, ['transitions', 'severity', 'source'], true)) {
		$extra += ['status' => '', 'reason' => '', 'endpoint_id' => 0];
	}

	return ['href' => alarmmanager_dashboard_events_url($filters, $extra)];
}
/**
 * Card API tile grid. A tile with an href opens the list behind its number.
 *
 * @param list<array{value: string, label: string, tone: string, href?: string, title?: string}> $tiles
 */
function alarmmanager_dashboard_tiles(array $tiles): string {
	$html = '<div class="ccTiles">';

	foreach ($tiles as $tile) {
		$class = 'ccTile ccTile--' . $tile['tone'];
		$title = !empty($tile['title']) ? ' title="' . html_escape($tile['title']) . '"' : '';
		$inner = '<span class="ccTileValue">' . html_escape($tile['value']) . '</span><span class="ccTileLabel">' . html_escape($tile['label']) . '</span>';

		if (isset($tile['href'])) {
			// Inline style too: Intropage, which renders these tiles, does not load the plugin stylesheet.
			$html .= '<a class="' . $class . ' alarmmanagerDashTileLink" href="' . html_escape($tile['href']) . '"' . $title . ' style="color:inherit;text-decoration:none">' . $inner . '</a>';
		} else {
			$html .= '<div class="' . $class . '"' . $title . '>' . $inner . '</div>';
		}
	}

	return $html . '</div>';
}
/**
 * Tiles of the overview card: current state only.
 *
 * @param array<string, mixed> $data
 * @param array<string, mixed> $filters
 *
 * @return list<array{value: string, label: string, tone: string, href?: string, title?: string}>
 */
function alarmmanager_dashboard_overview_tiles(array $data, array $filters): array {
	global $config;

	$job   = ['job' => 'delivery', 'current' => '1', 'reason' => '', 'endpoint_id' => 0];
	$tiles = [];

	foreach ([
		'active'       => [__('Active conditions', 'alarmmanager'), 'warn', ['tab' => 'conditions']],
		'acknowledged' => [__('Acknowledged', 'alarmmanager'), 'none', ['tab' => 'conditions', 'acknowledged' => '1']],
		'queued'       => [__('Queued deliveries', 'alarmmanager'), 'none', ['status' => 'pending'] + $job],
		'failed'       => [__('Failed deliveries', 'alarmmanager'), 'down', ['status' => 'failed'] + $job]
	] as $key => [$label, $tone, $extra]) {
		$tiles[] = ['value' => number_format($data[$key]), 'label' => $label, 'tone' => $data[$key] > 0 ? $tone : 'none']
			+ ($filters ? ['href' => alarmmanager_dashboard_events_url($filters, $extra)] : []);
	}

	$delivery = ['value' => $data['paused'] ? __('Paused', 'alarmmanager') : __('Running', 'alarmmanager'), 'label' => __('Delivery', 'alarmmanager'), 'tone' => $data['paused'] ? 'warn' : 'up'];

	if ($data['admin']) {
		$delivery['href']  = ($config['url_path'] ?? '') . 'plugins/alarmmanager/alarmmanager_admin.php?section=queue';
		$delivery['title'] = __('Manage queue', 'alarmmanager');
	}

	$tiles[] = $delivery;

	return $tiles;
}
/**
 * Compact, JavaScript-free body of one dashboard card (no card chrome).
 *
 * @param array<int|string, mixed> $data    The card's alarmmanager_dashboard_card_data() result.
 * @param int                      $limit   Row budget (a tile row holds two tiles); 0 renders every row.
 * @param array<string, mixed>     $filters The filters $data was counted with, for a viewer allowed to open
 *                                          the reports; every number then links to the records behind it.
 */
function alarmmanager_dashboard_card_body(string $card, array $data, int $limit = 0, array $filters = []): string {
	$rows  = [];
	$tiles = [];

	if ($card === 'overview') {
		$tiles = alarmmanager_dashboard_overview_tiles($data, $filters);
	} elseif ($card === 'transitions') {
		foreach (alarmmanager_dashboard_transition_totals($data) as $kind => $count) {
			$tiles[] = ['value' => number_format($count), 'label' => $kind, 'tone' => alarmmanager_dashboard_label_tone('transitions', $kind), 'title' => $filters ? __('List these events', 'alarmmanager') : '']
				+ alarmmanager_dashboard_row_link('transitions', ['label' => $kind], $filters);
		}
	} elseif ($card === 'workers') {
		if (!$data) {
			return alarmmanager_dashboard_empty(__('No recent workers.', 'alarmmanager'));
		}

		foreach ($data as $row) {
			$tiles[] = ['value' => (string) $row['role'], 'label' => __('%s, poller %d, PID %d, heartbeat %ds ago', (string) $row['status'], (int) $row['poller_id'], (int) $row['pid'], (int) $row['age_seconds'], 'alarmmanager'), 'tone' => alarmmanager_dashboard_row_tone('workers', $row)];
		}
	}

	if ($tiles) {
		[$tiles, $hidden] = alarmmanager_dashboard_budget($tiles, $limit, 2);

		return alarmmanager_dashboard_tiles($tiles) . alarmmanager_dashboard_more($hidden);
	}

	$max   = 0;
	$empty = __('No matching records.', 'alarmmanager');

	if ($card === 'endpoints') {
		$max   = 100;
		$empty = __('No attempts in this window.', 'alarmmanager');

		foreach ($data as $row) {
			$attempts = (int) $row['attempts'];
			$rows[]   = ['label' => (string) $row['label'], 'value' => $attempts > 0 ? 100 * (int) $row['successes'] / $attempts : 0, 'display' => __('%d/%d ok, %d ms', (int) $row['successes'], $attempts, (int) $row['average_ms'], 'alarmmanager'), 'tone' => alarmmanager_dashboard_row_tone('endpoints', $row)] + alarmmanager_dashboard_row_link('endpoints', $row, $filters);
		}
	} elseif ($card === 'queues') {
		$names = ['processing' => __('Processing', 'alarmmanager'), 'delivery' => __('Delivery', 'alarmmanager')];
		$empty = __('Queues are empty.', 'alarmmanager');

		foreach ($data as $queue => $items) {
			foreach ($items as $row) {
				$rows[] = ['label' => $names[$queue] . ' ' . $row['label'], 'value' => (int) $row['count'], 'display' => __('%d, oldest %ds', (int) $row['count'], (int) $row['oldest_age_seconds'], 'alarmmanager'), 'tone' => alarmmanager_dashboard_row_tone('queues', $row)] + alarmmanager_dashboard_row_link('queues', $row, $filters, $queue);
			}
		}
	} else {
		foreach ($data as $row) {
			$rows[] = ['label' => (string) $row['label'], 'value' => (int) $row['count'], 'display' => number_format((int) $row['count']), 'tone' => alarmmanager_dashboard_row_tone($card, $row)] + alarmmanager_dashboard_row_link($card, $row, $filters);
		}
	}

	if (!$rows) {
		return alarmmanager_dashboard_empty($empty);
	}

	// Scale the bars against every row, so cutting rows never changes the visible bars.
	$max                = max($max, ...array_column($rows, 'value'));
	[$visible, $hidden] = alarmmanager_dashboard_budget($rows, $limit);

	return alarmmanager_dashboard_distribution($visible, (float) $max) . alarmmanager_dashboard_more($hidden);
}
/**
 * Zero-filled transition counts per time bucket of the window, one series per kind, for card_multiline().
 *
 * @param list<array<string, mixed>> $rows
 * @param array<string, mixed>       $filters
 *
 * @return list<array{label: string, values: list<int>}>
 */
function alarmmanager_dashboard_trend(array $rows, array $filters): array {
	$bucket = alarmmanager_dashboard_bucket($filters['range']);
	$first  = intdiv($filters['until'] - $filters['range'], $bucket) * $bucket;
	$series = array_fill_keys(ALARMMANAGER_DASHBOARD_TRANSITIONS, array_fill_keys(range($first, $filters['until'] - 1, $bucket), 0));

	foreach ($rows as $row) {
		if (isset($series[$row['label']][(int) $row['bucket']])) {
			$series[$row['label']][(int) $row['bucket']] += (int) $row['count'];
		}
	}

	return array_map(static fn (string $kind, array $values): array => ['label' => $kind, 'values' => array_values($values)], array_keys($series), array_values($series));
}
/**
 * Body of one card on the dashboard page: the compact body, with core's donut
 * or trend chart where the card has one. Cores before 1.2.32 have no card_*
 * helpers and keep the compact body.
 *
 * @param array<int|string, mixed> $data
 * @param array<string, mixed>     $filters
 */
function alarmmanager_dashboard_page_body(string $card, array $data, array $filters): string {
	if ($data && $card === 'transitions' && function_exists('card_multiline')) {
		return '<div class="alarmmanagerTrend">' . card_multiline(alarmmanager_dashboard_trend($data, $filters), __('Transitions received over time', 'alarmmanager')) . '</div>'
			. alarmmanager_dashboard_card_body($card, $data, 0, $filters);
	}

	if (!$data || !in_array($card, ['severity', 'deliveries', 'attempts'], true) || !function_exists('card_donut')) {
		return alarmmanager_dashboard_card_body($card, $data, 0, $filters);
	}

	// Severities take the series colours in this fixed order (css/dashboard.css), so none share one; the rest go worst first by tone.
	$levels   = $card === 'severity' ? ['critical', 'major', 'minor', 'warning', 'clear', 'info'] : [];
	$rank     = array_flip(['down', 'none', 'warn', 'up']);
	$total    = array_sum(array_map(intval(...), array_column($data, 'count')));
	$segments = [];
	$legend   = '';

	// An abandoned attempt has no known outcome, so it does not share the failure colour.
	$tone_of = static fn (array $row): string => $row['label'] === 'abandoned' ? 'none' : alarmmanager_dashboard_row_tone($card, $row);

	if ($levels) {
		$counts = array_column($data, 'count', 'label');
		$data   = array_map(static fn (string $level): array => ['label' => $level, 'count' => (int) ($counts[$level] ?? 0)], $levels);
	} else {
		usort($data, static fn (array $a, array $b): int => $rank[$tone_of($a)] <=> $rank[$tone_of($b)]);
	}

	foreach ($data as $index => $row) {
		$tone       = $levels ? 's' . ($index + 1) : $tone_of($row);
		$segments[] = ['label' => (string) $row['label'], 'percent' => 100 * (int) $row['count'] / max(1, $total)] + ($levels ? [] : ['severity' => $tone]);

		if ((int) $row['count'] > 0) {
			$legend .= '<span><span class="ccStackChip ccStackChip--' . $tone . '"></span><a href="' . html_escape(alarmmanager_dashboard_row_link($card, $row, $filters)['href'] ?? '') . '">' . html_escape($row['label'] . ': ' . number_format((int) $row['count'])) . '</a></span>';
		}
	}

	// Cacti 1.2.32's top-tab loader (loadTopTab) keeps the page only up to its second '</title>', so the segment tooltips
	// would cut the dashboard short there; the legend and the chart's aria-label already name every segment.
	return preg_replace('~<title>[^<]*</title>~', '', card_donut($segments, number_format($total))) . '<div class="ccStackLegend' . ($levels ? ' alarmmanagerSeverityLegend' : '') . '">' . $legend . '</div>';
}
/**
 * One complete dashboard card: Card API chrome, tools and body. A card that
 * cannot load says so instead of breaking the page; a card the viewer may not
 * see renders nothing.
 *
 * @param array<string, mixed> $scope
 * @param array<string, mixed> $filters
 * @param bool                 $load    False for the frame only, which the page fills in through dashboard_card.
 */
function alarmmanager_dashboard_render_card(string $card, array $scope, array $filters, bool $expanded = false, bool $load = true): string {
	if (!in_array($card, alarmmanager_dashboard_available_cards($scope), true)) {
		return '';
	}

	$meta = alarmmanager_dashboard_card_meta()[$card];

	$body     = alarmmanager_dashboard_empty(__('Loading…', 'alarmmanager'));
	$severity = 'none';

	if ($load) {
		try {
			$data     = alarmmanager_dashboard_card_data($card, $scope, $filters);
			$body     = alarmmanager_dashboard_page_body($card, $data, $filters);
			$severity = ['crit' => 'down', 'warn' => 'warn', 'ok' => 'up'][alarmmanager_dashboard_card_severity($card, $data)] ?? 'none';
		} catch (Throwable) {
			alarmmanager_log('dashboard card ' . $card . ' failed: card_render_failed');
			$body = alarmmanager_dashboard_empty(__('Statistics unavailable.', 'alarmmanager'));
		}
	}

	$expanded = $expanded && $meta['expandable'];
	$tools    = ($meta['expandable'] ? [
		'expand'   => [__('Show more', 'alarmmanager'), 'fa-chevron-down'],
		'collapse' => [__('Show less', 'alarmmanager'), 'fa-chevron-up']
	] : []) + [
		'maximize' => [__('Open in a dialog', 'alarmmanager'), 'fa-window-maximize'],
		'refresh'  => [__('Refresh', 'alarmmanager'), 'fa-sync-alt'],
		'remove'   => [__('Remove from page', 'alarmmanager'), 'fa-times']
	];
	$buttons = '';

	foreach ($tools as $tool => [$label, $icon]) {
		$buttons .= '<button type="button" class="ccTool" data-tool="' . $tool . '" aria-label="' . html_escape($label) . '" title="' . html_escape($label) . '"><i class="fas ' . $icon . '" aria-hidden="true"></i></button>';
	}

	return '<section class="ccCard ccW' . $meta['span'] . ($meta['expandable'] ? ' ccCardExpandable' : '') . ($expanded ? ' ccCardExpanded' : '') . '"'
		. ' data-card="' . $card . '" data-severity="' . $severity . '"' . ($meta['expandable'] ? ' data-expandable="1"' : '')
		. ' data-expanded="' . ($expanded ? '1' : '0') . '" data-live="' . ($meta['live'] ? '1' : '0') . '">'
		. '<header class="ccCardHeader"><button type="button" class="ccDrag" aria-label="' . __esc('Drag to reorder card', 'alarmmanager') . '"><i class="fas fa-bars" aria-hidden="true"></i></button>'
		. '<h2 class="ccTitle">' . html_escape($meta['title']) . '</h2><span class="ccTools">' . $buttons . '</span></header>'
		. '<div class="ccCardBody">' . $body . '</div></section>';
}
