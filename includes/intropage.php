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
			'level'        => defined('PANEL_USER') ? PANEL_USER : 1,
			'alarm'        => 'grey',
			'width'        => 'quarter-panel',
			'height'       => 'normal',
			'refresh'      => 300,
			'trefresh'     => 0,
			'include_file' => 'plugins/alarmmanager/includes/intropage.php',
			'update_func'  => 'alarmmanager_intropage_update',
			'request_vars' => []
		];
	}

	return $panels;
}
/**
 * Locale-independent fingerprint of the panel definitions: the translated
 * name and description are left out, and the source of this file and the
 * plugin version stand in for them, so any change to a definition (or to its
 * untranslated text) re-registers while the poller's locale never does.
 *
 * @param list<array<string, mixed>> $panels
 */
function alarmmanager_intropage_hash(array $panels): string {
	$info = parse_ini_file(dirname(__DIR__) . '/INFO', true);
	$data = array_map(static fn (array $panel): array => array_diff_key($panel, ['name' => true, 'description' => true]), $panels);

	return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR) . hash_file('sha256', __FILE__) . ($info['info']['version'] ?? ''));
}
/**
 * Register the panels with Intropage when the definitions or the plugin
 * version changed since the last successful sync, or when forced. A panel an
 * administrator disabled in Intropage stays disabled.
 */
function alarmmanager_intropage_sync(bool $force = false): void {
	if (!function_exists('intropage_register_panel')) {
		return;
	}

	$panels     = alarmmanager_intropage_panels();
	$hash       = alarmmanager_intropage_hash($panels);
	$registered = array_column(intropage_get_panel_registrations('alarmmanager'), null, 'panel_id');
	$ids        = array_column($panels, 'panel_id');
	$expected   = $ids;
	$current    = array_keys($registered);
	sort($expected);
	sort($current);

	// Compare the ids, not just the count: a retired panel can stand in for a missing one.
	if (!$force && read_config_option('alarmmanager_intropage_sync') === $hash && $current === $expected) {
		return;
	}

	foreach ($current as $id) {
		if (!in_array($id, $ids, true)) {
			intropage_unregister_panel((string) $id);
		}
	}

	$synced = true;

	foreach ($panels as $panel) {
		$previous         = $registered[$panel['panel_id']] ?? null;
		$panel['enabled'] = $previous === null || !empty($previous['enabled']);
		$result           = intropage_register_panel($panel);

		if ($result !== true) {
			$synced = false;
			alarmmanager_log('Intropage panel ' . $panel['panel_id'] . ' was not registered: ' . (is_array($result) ? implode(' ', $result) : 'unknown error'));

			continue;
		}

		if ($previous !== null && (int) $previous['level'] === 0 && (int) $panel['level'] !== 0) {
			alarmmanager_intropage_migrate_system_rows($panel['panel_id']);
		}
	}

	if ($synced) {
		set_config_option('alarmmanager_intropage_sync', $hash);
	}
}
/**
 * Move a former system panel to per-user results without losing anyone's
 * dashboard. Intropage reads a user's panel data with user_id IN (0, user), so
 * the shared user 0 row would go on serving every viewer the old unchecked
 * render, but dashboards place the panel by that row's id. Each user placing
 * it gets an empty row of their own, due at once so the next poller run fills
 * it through the realm check; their placements move to it keeping position and
 * height; then the shared row and its cached renders go. Repeating it is a
 * no-op, and tables an older Intropage lacks are skipped.
 */
function alarmmanager_intropage_migrate_system_rows(string $panel_id): void {
	if (!db_table_exists('plugin_intropage_panel_data')) {
		return;
	}

	$shared = db_fetch_assoc_prepared('SELECT id, priority, refresh_interval, trend_interval, height
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id = 0',
		[$panel_id]) ?: [];
	$own    = array_column(db_fetch_assoc_prepared('SELECT id, user_id
		FROM plugin_intropage_panel_data
		WHERE panel_id = ?
		AND user_id > 0',
		[$panel_id]) ?: [], 'id', 'user_id');
	$placed = db_table_exists('plugin_intropage_panel_dashboard');
	$cached = db_table_exists('plugin_intropage_panel_render_cache');

	foreach ($shared as $row) {
		$users = $placed ? (db_fetch_assoc_prepared('SELECT DISTINCT user_id
			FROM plugin_intropage_panel_dashboard
			WHERE panel_id = ?
			AND user_id > 0',
			[$row['id']]) ?: []) : [];

		foreach ($users as $user) {
			$user_id = (int) $user['user_id'];

			if (!isset($own[$user_id])) {
				db_execute_prepared("INSERT INTO plugin_intropage_panel_data
					(panel_id, user_id, data, priority, alarm, refresh_interval, trend_interval, height, last_update)
					VALUES (?, ?, '', ?, 'grey', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))",
					[$panel_id, $user_id, $row['priority'], $row['refresh_interval'], $row['trend_interval'], $row['height'], (int) $row['refresh_interval'] + 1]);
				$own[$user_id] = (int) db_fetch_cell_prepared('SELECT id
					FROM plugin_intropage_panel_data
					WHERE panel_id = ?
					AND user_id = ?',
					[$panel_id, $user_id]);
			}

			// IGNORE: the user may already place their own row on that dashboard.
			db_execute_prepared('UPDATE IGNORE plugin_intropage_panel_dashboard
				SET panel_id = ?
				WHERE panel_id = ?
				AND user_id = ?',
				[$own[$user_id], $row['id'], $user_id]);
		}

		if ($placed) {
			db_execute_prepared('DELETE FROM plugin_intropage_panel_dashboard
				WHERE panel_id = ?',
				[$row['id']]);
		}

		if ($cached) {
			db_execute_prepared('DELETE FROM plugin_intropage_panel_render_cache
				WHERE panel_data_id = ?',
				[$row['id']]);
		}

		db_execute_prepared('DELETE FROM plugin_intropage_panel_data
			WHERE id = ?',
			[$row['id']]);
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
 * Whether a user may see Alarm Manager statistics: the Alarm Manager View
 * realm, or Alarm Manager administration, exactly as alarmmanager.php requires.
 * Plugin realms are resolved from plugin_realms (id + 100) and checked for the
 * given user, so this works from Intropage's poller without a session.
 */
function alarmmanager_intropage_realm_allowed(int $user_id): bool {
	return $user_id > 0 && (alarmmanager_web_realm('Alarm Manager View', $user_id) || alarmmanager_web_admin($user_id));
}
/**
 * Intropage update_func shared by every Alarm Manager panel. The panels are
 * user panels: each user's render is limited to the devices their Cacti
 * permissions allow, over the dashboard's default 24 hour window, and worker
 * health is shown to Alarm Manager administrators only, like the dashboard.
 *
 * @param array<string, mixed> $panel
 */
function alarmmanager_intropage_update(array $panel, int $user_id): void {
	require_once(__DIR__ . '/dashboard_cards.php');

	$card           = substr((string) $panel['panel_id'], strlen(ALARMMANAGER_INTROPAGE_PREFIX));
	$panel['alarm'] = 'grey';

	try {
		if (!alarmmanager_intropage_realm_allowed($user_id)) {
			$panel['data'] = alarmmanager_dashboard_empty(__('You do not have permission to view Alarm Manager statistics.', 'alarmmanager'));
		} elseif ($card === 'workers' && !alarmmanager_web_admin($user_id)) {
			$panel['data'] = alarmmanager_dashboard_empty(__('Worker health is shown to Alarm Manager administrators only.', 'alarmmanager'));
		} else {
			$filters        = alarmmanager_report_filters(['range' => 86400]);
			$data           = alarmmanager_dashboard_card_data($card, alarmmanager_web_scope($user_id), $filters);
			$panel['data']  = alarmmanager_intropage_fit(alarmmanager_dashboard_card_body($card, $data, alarmmanager_intropage_lines($panel, $user_id), $filters));
			$panel['alarm'] = alarmmanager_intropage_alarm(alarmmanager_dashboard_card_severity($card, $data));
		}
	} catch (Throwable $error) {
		alarmmanager_log('Intropage panel ' . $panel['panel_id'] . ' could not be rendered: ' . $error->getMessage());
		$panel['data']  = alarmmanager_dashboard_empty(__('Statistics unavailable.', 'alarmmanager'));
		$panel['alarm'] = 'grey';
	}

	save_panel_result($panel, $user_id);
}
