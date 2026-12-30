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
*/

require_once(__DIR__ . '/../../include/auth.php');
require_once(__DIR__ . '/includes/web_view.php');

header('Cache-Control: no-store');

try {
	$scope  = alarmmanager_web_scope();
	$action = get_nfilter_request_var('action');

	if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($action, ALARMMANAGER_DASHBOARD_ACTIONS, true)) {
			throw new RuntimeException('permission_denied');
		}

		$filters = alarmmanager_view_filters('');
		// Cacti 1.2.x tokens expire, so every answer carries the next one for a dashboard that stays open.
		$next_token = csrf_get_tokens();

		if ($action === 'dashboard_card') {
			// A refresh posts every card at once; without this they and the user's next page wait for each other.
			cacti_session_close();
		}

		header('Content-Type: application/json');
		print json_encode(alarmmanager_dashboard_post($action, $scope, $filters) + ['csrf' => $next_token], JSON_THROW_ON_ERROR);
		exit;
	}

	if ($action === 'dashboard_data') {
		if (get_nfilter_request_var('live_only') === '1') {
			header('Content-Type: application/json');
			print json_encode(alarmmanager_dashboard_data($scope, alarmmanager_view_filters(), true), JSON_THROW_ON_ERROR);
			exit;
		}
		alarmmanager_dashboard_response($scope);
		exit;
	}

	// Routing decisions are part of Events; keep old links and bookmarks working. Read the raw value
	// first because the filtered tab helper below replaces it and caches the replacement.
	$legacy  = get_nfilter_request_var('tab') === 'decisions';
	$filters = alarmmanager_view_filters();

	if ($legacy) {
		cacti_redirect(alarmmanager_report_url($filters, 'events'));
	}
	$tab     = alarmmanager_view_tab();
	$data    = $tab === 'dashboard' ? null : alarmmanager_report_list($tab, $scope, $filters);
	$detail  = $tab === 'events' ? alarmmanager_event_detail($scope, $filters) : null;
} catch (Throwable $error) {
	alarmmanager_view_error($error);
	exit;
}

general_header();

// Shared card chrome, chart-widget stylesheet and card library for the dashboard
// cards: load the plugin's bundled copies only on cores that do not ship them
// globally (Cacti < 1.2.32). The stylesheets come before the plugin's own, which
// override them. Kept here, outside the coverage-measured includes/ tree, because
// the bundled fallback only runs on older cores.
global $config;

if (!file_exists($config['base_path'] . '/include/css/cards.css')) {
	print '<link rel="stylesheet" href="' . html_escape($config['url_path'] . 'plugins/alarmmanager/css/cards.css?v=' . filemtime(__DIR__ . '/css/cards.css')) . '">';
}

if (!file_exists($config['base_path'] . '/include/css/card-widgets.css')) {
	print '<link rel="stylesheet" href="' . html_escape($config['url_path'] . 'plugins/alarmmanager/css/card-widgets.css?v=' . filemtime(__DIR__ . '/css/card-widgets.css')) . '">';
}

alarmmanager_web_assets();

if ($tab === 'dashboard') {
	if (!file_exists($config['base_path'] . '/include/js/cards.js')) {
		print '<script src="' . html_escape($config['url_path'] . 'plugins/alarmmanager/js/cards.js?v=' . filemtime(__DIR__ . '/js/cards.js')) . '" defer></script>';
	}

	print '<script src="' . html_escape($config['url_path'] . 'plugins/alarmmanager/js/dashboard_cards.js?v=' . filemtime(__DIR__ . '/js/dashboard_cards.js')) . '" defer></script>';
}

alarmmanager_web_open($scope, $tab);

if ($tab === 'dashboard') {
	alarmmanager_dashboard_markup($scope, $filters);
} else {
	alarmmanager_web_filters($filters, $tab);

	if ($detail !== null) {
		alarmmanager_event_detail_markup($detail, $scope);
	}

	alarmmanager_report_table($tab, $data, $scope, $filters);
}

print '</main>';

bottom_footer();
