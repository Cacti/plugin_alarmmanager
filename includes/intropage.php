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
 | Publishes the statistics dashboard cards as Intropage panels through    |
 | Intropage's registration API. Every call is guarded, so the plugin      |
 | works unchanged when Intropage is absent or disabled.                   |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/runtime.php');

const ALARMMANAGER_INTROPAGE_PREFIX = 'alarmmanager_fleet_';

/**
 * One Intropage panel definition per statistics dashboard card.
 *
 * @return list<array<string, mixed>>
 */
function alarmmanager_intropage_panels(): array {
	$cards = [
		'transitions' => [__('Transitions received', 'alarmmanager'), __('Alarm transitions received in the last 24 hours, by kind.', 'alarmmanager')],
		'severity'    => [__('Severity breakdown', 'alarmmanager'), __('Alarm events received in the last 24 hours, by severity.', 'alarmmanager')],
		'source'      => [__('Source breakdown (top 10)', 'alarmmanager'), __('The ten alarm sources with the most events in the last 24 hours.', 'alarmmanager')],
		'deliveries'  => [__('Delivery jobs created', 'alarmmanager'), __('Delivery jobs created in the last 24 hours, by status.', 'alarmmanager')],
		'attempts'    => [__('Attempts started', 'alarmmanager'), __('Delivery attempts started in the last 24 hours, by outcome.', 'alarmmanager')],
		'suppression' => [__('Routing and suppression', 'alarmmanager'), __('Routing and suppression decisions made in the last 24 hours, by reason.', 'alarmmanager')],
		'endpoints'   => [__('Endpoint performance (top 10)', 'alarmmanager'), __('Successful attempts and average duration of the ten busiest endpoints in the last 24 hours.', 'alarmmanager')],
		'queues'      => [__('Current queues', 'alarmmanager'), __('Processing and delivery jobs that are pending, in progress or failed.', 'alarmmanager')],
		'workers'     => [__('Current worker health', 'alarmmanager'), __('Alarm Manager worker processes on the main poller and their heartbeats.', 'alarmmanager')]
	];
	$panels = [];

	foreach ($cards as $card => [$name, $description]) {
		$panels[] = [
			'panel_id'     => ALARMMANAGER_INTROPAGE_PREFIX . $card,
			'plugin'       => 'alarmmanager',
			'name'         => $name,
			'description'  => $description,
			'class'        => 'alarmmanager',
			'level'        => defined('PANEL_SYSTEM') ? PANEL_SYSTEM : 0,
			'alarm'        => 'grey',
			'width'        => 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'include_file' => 'plugins/alarmmanager/includes/intropage.php',
			'update_func'  => 'alarmmanager_intropage_update',
			'enabled'      => true,
			'request_vars' => []
		];
	}

	return $panels;
}
/**
 * Register the panels with Intropage when the definitions or the plugin
 * version changed since the last successful sync, or when forced.
 */
function alarmmanager_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel')) {
		return;
	}

	$panels     = alarmmanager_intropage_panels();
	$info       = parse_ini_file(dirname(__DIR__) . '/INFO', true);
	$hash       = hash('sha256', json_encode($panels, JSON_THROW_ON_ERROR) . ($info['info']['version'] ?? ''));
	$registered = intropage_get_panel_registrations('alarmmanager');

	$ids        = array_column($panels, 'panel_id');
	$expected   = $ids;
	$current    = array_column($registered, 'panel_id');
	sort($expected);
	sort($current);

	// Compare the ids, not just the count: a retired panel can stand in for a missing one.
	if (!$force && read_config_option('alarmmanager_intropage_sync') === $hash && $current === $expected) {
		return;
	}

	foreach ($registered as $row) {
		if (!in_array($row['panel_id'], $ids, true)) {
			intropage_unregister_panel((string) $row['panel_id']);
		}
	}

	$synced = true;

	foreach ($panels as $panel) {
		$result = intropage_register_panel($panel);

		if ($result !== true) {
			$synced = false;
			alarmmanager_log('Intropage panel ' . $panel['panel_id'] . ' was not registered: ' . (is_array($result) ? implode(' ', $result) : 'unknown error'));
		}
	}

	if ($synced) {
		set_config_option('alarmmanager_intropage_sync', $hash);
	}
}
/** Withdraw every Alarm Manager panel from Intropage and forget the sync state. */
function alarmmanager_intropage_unregister(): void {
	if (function_exists('intropage_unregister_plugin_panels')) {
		intropage_unregister_plugin_panels('alarmmanager');
	}

	db_execute_prepared('DELETE FROM settings WHERE name = ?', ['alarmmanager_intropage_sync'], false);
}
/** Intropage alarm colour for a card severity. */
function alarmmanager_intropage_alarm(string $severity): string {
	return match ($severity) {
		'crit', 'down', 'error' => 'red',
		'warn'                  => 'yellow',
		'ok', 'up'              => 'green',
		default                 => 'grey'
	};
}
/** Keep the panel HTML within Intropage's TEXT data column. */
function alarmmanager_intropage_fit(string $html): string {
	return strlen($html) < 60000 ? $html : alarmmanager_dashboard_empty(__('Too much data to show here; open the Alarm Manager dashboard.', 'alarmmanager'));
}
/**
 * Rows the panel body may use, the way Intropage's own panels size their
 * content: the user's "Number of lines" setting, doubled or tripled for
 * taller panels, or 5 when Intropage does not provide it.
 *
 * @param array<string, mixed> $panel
 */
function alarmmanager_intropage_lines(array $panel, int $user_id): int {
	return function_exists('get_panel_lines_count') ? (int) get_panel_lines_count((string) ($panel['height'] ?? 'normal'), $user_id) : 5;
}
/**
 * Intropage update_func shared by every Alarm Manager panel. The panels are
 * system panels: they summarize the whole installation over the dashboard's
 * default 24 hour window, and Intropage's panel grants decide who sees them.
 *
 * @param array<string, mixed> $panel
 */
function alarmmanager_intropage_update(array $panel, int $user_id): void {
	require_once(__DIR__ . '/dashboard_cards.php');

	$card = substr((string) $panel['panel_id'], strlen(ALARMMANAGER_INTROPAGE_PREFIX));

	try {
		$data           = alarmmanager_dashboard_card_data($card, ['user_id' => 0, 'admin' => true, 'device_sql' => '1 = 1'], alarmmanager_report_filters(['range' => 86400]));
		$panel['data']  = alarmmanager_intropage_fit(alarmmanager_dashboard_card_body($card, $data, alarmmanager_intropage_lines($panel, $user_id)));
		$panel['alarm'] = alarmmanager_intropage_alarm(alarmmanager_dashboard_card_severity($card, $data));
	} catch (Throwable $error) {
		alarmmanager_log('Intropage panel ' . $panel['panel_id'] . ' could not be rendered: ' . $error->getMessage());
		$panel['data']  = alarmmanager_dashboard_empty(__('Statistics unavailable.', 'alarmmanager'));
		$panel['alarm'] = 'grey';
	}

	save_panel_result($panel, $user_id);
}
