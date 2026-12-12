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
 | Server-rendered bodies for the statistics dashboard cards, built from   |
 | the shared Card API widget markup (card-widgets.css) so they display     |
 | without the dashboard's JavaScript, for example inside Intropage.       |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/reports.php');

const ALARMMANAGER_DASHBOARD_CARDS       = ['transitions', 'severity', 'source', 'deliveries', 'attempts', 'suppression', 'endpoints', 'queues', 'workers'];
const ALARMMANAGER_DASHBOARD_TRANSITIONS = ['raised', 'recovered', 'occurrence', 'updated', 'reminder'];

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
 * Card API distribution rows: label, proportional bar and value.
 *
 * @param list<array{label: string, value: float|int, display: string, tone: string}> $rows
 */
function alarmmanager_dashboard_distribution(array $rows, float $max = 0): string {
	foreach ($rows as $row) {
		$max = max($max, (float) $row['value']);
	}

	$html = '';

	foreach ($rows as $row) {
		$percent = $max > 0 ? min(100, 100 * (float) $row['value'] / $max) : 0;
		$html .= '<div class="ccDistRow"><span class="ccDistLabel" title="' . html_escape($row['label']) . '">' . html_escape($row['label']) . '</span>'
			. '<span class="ccDistTrack"><span class="ccDistFill ccDistFill--' . $row['tone'] . '" style="width:' . number_format($percent, 2, '.', '') . '%"></span></span>'
			. '<span class="ccDistValue">' . html_escape($row['display']) . '</span></div>';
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
 * Events report URL listing exactly the events one transitions tile counts:
 * the card's window and scope, every other report filter set explicitly so a
 * filter remembered in the session cannot hide rows, and the tile's transition.
 *
 * @param array<string, mixed> $filters The alarmmanager_report_filters() the card was counted with.
 */
function alarmmanager_dashboard_events_url(array $filters, string $transition): string {
	global $config;

	$query = [
		'tab'          => 'events',
		'range'        => (int) $filters['range'],
		'until'        => (int) $filters['until'],
		'transition'   => $transition,
		'severity'     => (string) $filters['severity'],
		'source'       => (string) $filters['source'],
		'device_id'    => (int) $filters['device_id'],
		'collector_id' => (int) $filters['collector_id'],
		'query'        => (string) $filters['query'],
		'job'          => 'delivery',
		'status'       => '',
		'reason'       => '',
		'endpoint_id'  => 0,
		'event_id'     => 0,
		'current'      => '0',
		'acknowledged' => '',
		'page'         => 1
	];

	return ($config['url_path'] ?? '') . 'plugins/alarmmanager/alarmmanager.php?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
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
		$title = isset($tile['title']) ? ' title="' . html_escape($tile['title']) . '"' : '';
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
 * Compact, JavaScript-free body of one dashboard card (no card chrome).
 *
 * @param array<int|string, mixed> $data    The card's alarmmanager_dashboard_card_data() result.
 * @param int                      $limit   Row budget (a tile row holds two tiles); 0 renders every row.
 * @param array<string, mixed>     $filters The filters $data was counted with, for a viewer allowed to open
 *                                          the Events report; the transitions tiles then link to their events.
 */
function alarmmanager_dashboard_card_body(string $card, array $data, int $limit = 0, array $filters = []): string {
	$rows  = [];
	$tiles = [];

	if ($card === 'transitions') {
		foreach (alarmmanager_dashboard_transition_totals($data) as $kind => $count) {
			$tile = ['value' => number_format($count), 'label' => $kind, 'tone' => alarmmanager_dashboard_label_tone('transitions', $kind)];

			if ($filters) {
				$tile['href']  = alarmmanager_dashboard_events_url($filters, $kind);
				$tile['title'] = __('List these events', 'alarmmanager');
			}

			$tiles[] = $tile;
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
			$rows[]   = ['label' => (string) $row['label'], 'value' => $attempts > 0 ? 100 * (int) $row['successes'] / $attempts : 0, 'display' => __('%d/%d ok, %d ms', (int) $row['successes'], $attempts, (int) $row['average_ms'], 'alarmmanager'), 'tone' => alarmmanager_dashboard_row_tone('endpoints', $row)];
		}
	} elseif ($card === 'queues') {
		$names = ['processing' => __('Processing', 'alarmmanager'), 'delivery' => __('Delivery', 'alarmmanager')];
		$empty = __('Queues are empty.', 'alarmmanager');

		foreach ($data as $queue => $items) {
			foreach ($items as $row) {
				$rows[] = ['label' => $names[$queue] . ' ' . $row['label'], 'value' => (int) $row['count'], 'display' => __('%d, oldest %ds', (int) $row['count'], (int) $row['oldest_age_seconds'], 'alarmmanager'), 'tone' => alarmmanager_dashboard_row_tone('queues', $row)];
			}
		}
	} else {
		foreach ($data as $row) {
			$rows[] = ['label' => (string) $row['label'], 'value' => (int) $row['count'], 'display' => number_format((int) $row['count']), 'tone' => alarmmanager_dashboard_row_tone($card, $row)];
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
