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
		'workers'   => (int) $row['age_seconds'] > 30 ? 'down' : 'up',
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
 * Compact, JavaScript-free body of one dashboard card (no card chrome).
 *
 * @param array<int|string, mixed> $data The card's alarmmanager_dashboard_card_data() result.
 */
function alarmmanager_dashboard_card_body(string $card, array $data): string {
	$rows = [];

	if ($card === 'transitions') {
		$html = '<div class="ccTiles">';

		foreach (alarmmanager_dashboard_transition_totals($data) as $kind => $count) {
			$html .= '<div class="ccTile ccTile--' . alarmmanager_dashboard_label_tone('transitions', $kind) . '"><span class="ccTileValue">' . number_format($count) . '</span><span class="ccTileLabel">' . html_escape($kind) . '</span></div>';
		}

		return $html . '</div>';
	}

	if ($card === 'endpoints') {
		foreach ($data as $row) {
			$attempts = (int) $row['attempts'];
			$rows[]   = ['label' => (string) $row['label'], 'value' => $attempts > 0 ? 100 * (int) $row['successes'] / $attempts : 0, 'display' => __('%d/%d ok, %d ms', (int) $row['successes'], $attempts, (int) $row['average_ms'], 'alarmmanager'), 'tone' => alarmmanager_dashboard_row_tone('endpoints', $row)];
		}

		return $rows ? alarmmanager_dashboard_distribution($rows, 100) : alarmmanager_dashboard_empty(__('No attempts in this window.', 'alarmmanager'));
	}

	if ($card === 'queues') {
		$names = ['processing' => __('Processing', 'alarmmanager'), 'delivery' => __('Delivery', 'alarmmanager')];

		foreach ($data as $queue => $items) {
			foreach ($items as $row) {
				$rows[] = ['label' => $names[$queue] . ' ' . $row['label'], 'value' => (int) $row['count'], 'display' => __('%d, oldest %ds', (int) $row['count'], (int) $row['oldest_age_seconds'], 'alarmmanager'), 'tone' => alarmmanager_dashboard_row_tone('queues', $row)];
			}
		}

		return $rows ? alarmmanager_dashboard_distribution($rows) : alarmmanager_dashboard_empty(__('Queues are empty.', 'alarmmanager'));
	}

	if ($card === 'workers') {
		if (!$data) {
			return alarmmanager_dashboard_empty(__('No recent workers.', 'alarmmanager'));
		}

		$html = '<table class="cactiTable"><tr class="tableHeader"><th>' . __esc('Role', 'alarmmanager') . '</th><th>' . __esc('Poller', 'alarmmanager') . '</th><th>' . __esc('PID', 'alarmmanager') . '</th><th>' . __esc('Status', 'alarmmanager') . '</th><th>' . __esc('Heartbeat', 'alarmmanager') . '</th></tr>';

		foreach ($data as $row) {
			$html .= '<tr><td>' . html_escape((string) $row['role']) . '</td><td>' . (int) $row['poller_id'] . '</td><td>' . (int) $row['pid'] . '</td><td><span class="ccPill ccPill--' . alarmmanager_dashboard_row_tone('workers', $row) . '">' . html_escape((string) $row['status']) . '</span></td><td>' . html_escape(__('%ds ago', (int) $row['age_seconds'], 'alarmmanager')) . '</td></tr>';
		}

		return $html . '</table>';
	}

	foreach ($data as $row) {
		$rows[] = ['label' => (string) $row['label'], 'value' => (int) $row['count'], 'display' => number_format((int) $row['count']), 'tone' => alarmmanager_dashboard_row_tone($card, $row)];
	}

	return $rows ? alarmmanager_dashboard_distribution($rows) : alarmmanager_dashboard_empty(__('No matching records.', 'alarmmanager'));
}
