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

require_once(__DIR__ . '/reports.php');
require_once(__DIR__ . '/dashboard_layout.php');

const ALARMMANAGER_TABS              = ['dashboard', 'conditions', 'events'];
const ALARMMANAGER_DASHBOARD_ACTIONS = ['dashboard_card', 'dashboard_layout', 'dashboard_refresh'];

function alarmmanager_web_assets(): void {
	global $config;

	print '<link rel="stylesheet" href="' . html_escape($config['url_path'] . 'plugins/alarmmanager/css/dashboard.css' . '?v=' . filemtime(__DIR__ . '/../css/dashboard.css')) . '">';

	// The theme name is a user setting, so it is sanitised before it reaches the filesystem; a theme without a file keeps dashboard.css's neutral palette.
	$theme = preg_replace('/[^a-z0-9_-]/i', '', (string) get_selected_theme());

	if ($theme !== '' && is_file(__DIR__ . '/../css/' . $theme . '.css')) {
		print '<link rel="stylesheet" href="' . html_escape($config['url_path'] . 'plugins/alarmmanager/css/' . $theme . '.css' . '?v=' . filemtime(__DIR__ . '/../css/' . $theme . '.css')) . '">';
	}

	print '<script src="' . html_escape($config['url_path'] . 'plugins/alarmmanager/js/dashboard.js' . '?v=' . filemtime(__DIR__ . '/../js/dashboard.js')) . '" defer></script>';
}
/**
 * Filters validated both by the Cacti request-var machinery (persistence in
 * the session) and by the report engine's own whitelists.
 *
 * @param string $session Session prefix; '' neither reads nor writes the session, so a card refreshed in
 *                        one browser tab cannot change the filters another tab remembers.
 *
 * @return array<string, mixed>
 */
function alarmmanager_view_filters(string $session = 'sess_am'): array {
	$tab    = alarmmanager_view_tab();
	$prefix = $session === '' ? '' : $session . '_' . $tab;
	$fresh  = alarmmanager_default_search($tab);

	// Reject invalid input before Cacti's validator exits with HTML or stores it in the session.
	if ($tab === 'dashboard' && isset_request_var('range')) {
		alarmmanager_report_filters(['range' => get_nfilter_request_var('range')]);
	}

	// The dashboard has a time range and no search. Each report page remembers its own search, because their fields differ.
	$spec = $tab === 'dashboard'
		? ['range' => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => 86400, 'options' => ['options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX]]]]
		: ['query' => ['filter' => FILTER_UNSAFE_RAW, 'pageset' => true, 'default' => $fresh]];

	$submitted = isset_request_var('query');
	validate_store_request_vars($spec, $prefix);

	$event  = $tab === 'events' ? get_filter_request_var('event_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX], 'default' => 0]) : 0;
	$values = [
		'range'    => get_request_var('range', 86400),
		'until'    => get_filter_request_var('until', FILTER_VALIDATE_INT, ['options' => ['min_range' => 946684800, 'max_range' => time() + 60], 'default' => time()]),
		'page'     => get_filter_request_var('page', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200], 'default' => 1]),
		// A link to one event carries no search: it opens that event, and Events keeps the search it remembers.
		'query'    => $tab === 'dashboard' || ($event > 0 && !$submitted) ? '' : (string) get_request_var('query', $fresh),
		'tab'      => $tab,
		'event_id' => $event
	];

	try {
		return alarmmanager_report_filters($values);
	} catch (InvalidArgumentException $error) {
		// A remembered search stops validating when an upgrade renames a field; start a fresh one instead of failing the page.
		if ($submitted || $prefix === '' || $values['query'] === $fresh) {
			throw $error;
		}
		kill_session_var($prefix . '_query');

		return alarmmanager_report_filters(['query' => $fresh] + $values);
	}
}
/** The search a page starts with, and returns to on Clear: Events looks at the last 24 hours. */
function alarmmanager_default_search(string $tab): string {
	return $tab === 'events' ? '{"version":1,"conditions":[{"field":"received","operator":"last","value":"86400"}]}' : '';
}
/**
 * The report tab, validated as an enum by Cacti's own filter machinery.
 * The retired decisions tab maps to events so an old link is redirected instead of rejected as invalid input.
 */
function alarmmanager_view_tab(): string {
	$tab = (string) get_filter_request_var('tab', FILTER_CALLBACK, ['options' => static fn ($value) => $value === 'decisions' ? 'events' : (in_array($value, ALARMMANAGER_TABS, true) ? $value : false), 'default' => 'dashboard']);

	return $tab;
}
/**
 * Handle an uncaught page error: JSON payload for the dashboard endpoint, a
 * bare translated notice otherwise. The Cacti chrome is deliberately skipped
 * so a reporting failure cannot cascade into the shell.
 *
 * @return void
 */
function alarmmanager_view_error(Throwable $error): void {
	http_response_code($error instanceof InvalidArgumentException ? 400 : ($error instanceof AlarmManager\StorageException ? 503 : 403));

	$message = __('Report unavailable or permission denied.', 'alarmmanager');

	if (in_array(get_nfilter_request_var('action'), ['dashboard_data', ...ALARMMANAGER_DASHBOARD_ACTIONS], true)) {
		header('Content-Type: application/json');
		print json_encode(['error' => $message]) . "\n";

		return;
	}

	print html_escape($message);
}
/**
 * Dashboard statistics as JSON; the JS client drives this with
 * action=dashboard_data so the page shell is never rendered.
 *
 * @param array<string, mixed> $scope
 */
function alarmmanager_dashboard_response(array $scope): void {
	header('Content-Type: application/json');

	try {
		$filters = alarmmanager_view_filters();
		print json_encode(alarmmanager_dashboard_data($scope, $filters, get_nfilter_request_var('live_only') === '1'), JSON_THROW_ON_ERROR);
		exit;
	} catch (JsonException $error) {
		http_response_code(503);
		print json_encode(['error' => __('Statistics could not be rendered.', 'alarmmanager')]) . "\n";
		exit;
	} catch (Throwable $error) {
		alarmmanager_view_error($error);
	}
}
function alarmmanager_web_open(array $scope, string $tab, bool $show_title = true): void {
	global $config;

	// Cacti's AJAX page loader runs this page's scripts before pushState, so dashboard.js needs an absolute data URL.
	print '<main id="alarmmanager_app" data-theme="' . html_escape((string) get_selected_theme()) . '" data-url="' . html_escape($config['url_path'] . 'plugins/alarmmanager/alarmmanager.php') . '">';

	if ($show_title) {
		print '<h1>' . __esc('Alarm Manager', 'alarmmanager') . '</h1>';
	}

	if ($tab === 'admin') {
		return;
	}

	print '<div class="tabs"><nav aria-label="' . __esc('Alarm Manager pages', 'alarmmanager') . '"><ul>';

	foreach ([
		'dashboard'  => 'Dashboard',
		'conditions' => 'Active conditions',
		'events'     => 'Events'
	] as $key => $label) {
		print '<li><a class="tab' . ($tab === $key ? ' selected' : '') . '" ' . ($tab === $key ? 'aria-current="page" ' : '') . 'href="' . html_escape('alarmmanager.php?tab=' . $key) . '">' . __esc($label, 'alarmmanager') . '</a></li>';
	}

	print '</ul></nav></div>';
}
/**
 * A select of the given choices with the current value selected.
 *
 * @param array<int|string, string> $choices
 */
function alarmmanager_web_select(string $id, string $name, array $choices, string $value): string {
	$html = '<select id="' . $id . '" name="' . $name . '">';

	foreach ($choices as $choice => $text) {
		$html .= '<option value="' . html_escape((string) $choice) . '"' . ((string) $choice === $value ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	return $html . '</select>';
}
/**
 * The search of a report page, as Syslog's tab has it: the page's only filter, with Search and Clear beside it.
 * Destinations and collectors are offered by name; the field list itself stays free of lookups because every card compiles it.
 *
 * @param array<string, mixed> $filters
 */
function alarmmanager_web_search(array $filters, string $tab): void {
	$fields = array_map(static fn (array $field): array => array_diff_key($field, ['column' => true, 'exists' => true, 'until' => true]), alarmmanager_report_query_fields($tab));

	$fields['collector_id']['choices'] = (object) array_column(alarmmanager_view_collectors(), 'name', 'poller_id');

	if (isset($fields['destination'])) {
		$destinations                     = (object) array_column(alarmmanager_db_rows('SELECT id, name FROM plugin_alarmmanager_endpoints ORDER BY name, id LIMIT 500'), 'name', 'id');
		$fields['destination']['choices'] = $fields['attempt_destination']['choices'] = $destinations;
	}

	$hide = __esc('Collapse filters', 'alarmmanager');
	print '<section class="alarmmanagerSearch" aria-labelledby="alarmmanager_search_title"><header><h3 id="alarmmanager_search_title"><i class="fa fa-search" aria-hidden="true"></i> ' . ($tab === 'events' ? __esc('Search events', 'alarmmanager') : __esc('Search active conditions', 'alarmmanager')) . '</h3>';
	print '<button type="button" class="alarmmanagerSearchToggle ui-button ui-corner-all ui-widget" aria-expanded="true" aria-controls="alarmmanager_search_body" data-hide="' . $hide . '" data-show="' . __esc('Edit filters', 'alarmmanager') . '">' . $hide . '</button></header>';
	print '<p class="alarmmanagerSearchSummary" hidden></p><div id="alarmmanager_search_body" class="alarmmanagerSearchBody">';

	print '<div class="alarmmanagerSearchQuery"><fieldset class="alarmmanagerQueryBuilder" data-query-fields="' . html_escape(json_encode($fields, JSON_THROW_ON_ERROR)) . '"><legend>' . __esc('Search conditions', 'alarmmanager') . '</legend><div class="alarmmanagerQueryRows"></div><textarea name="query" maxlength="8192" hidden>' . html_escape($filters['query']) . '</textarea></fieldset>';
	print '<span class="alarmmanagerSearchButtons"><button type="submit" class="ui-button ui-corner-all ui-widget">' . __esc('Search', 'alarmmanager') . '</button> <a class="ui-button ui-corner-all ui-widget" href="' . html_escape('alarmmanager.php?tab=' . $tab . '&clear=1') . '" title="' . __esc('Clear Filters', 'alarmmanager') . '">' . __esc('Clear', 'alarmmanager') . '</a></span></div>';
	print '<details class="alarmmanagerSearchHelp"><summary>' . __esc('Search help', 'alarmmanager') . '</summary><p>' . __esc('Choose a field, an operator and a value. AND takes precedence over OR; use Group to combine conditions another way, and NOT to exclude one. Times are in UTC.', 'alarmmanager') . '</p>';

	if ($tab === 'events') {
		print '<p>' . __esc('Without a Received condition, Events searches all time.', 'alarmmanager') . '</p><p>' . __esc('Mirrored collector events are included; they carry no Record ID and no detail view.', 'alarmmanager') . '</p>';
	}

	print '</details></div></section>';
}
/**
 * The filter of the Active conditions and Events reports: their search, in Cacti's filter box.
 *
 * @param array<string, mixed> $filters
 */
function alarmmanager_web_filters(array $filters, string $tab): void {
	html_start_box(__esc('Filters', 'alarmmanager'), '100%', false, 3, 'center', '');
	print "<tr class='even noprint'><td class='noprint'><form id='alarmmanager_filters' method='get' action='alarmmanager.php'><input type=\"hidden\" name=\"tab\" value=\"" . html_escape($tab) . '">';
	alarmmanager_web_search($filters, $tab);
	print '</form></td></tr>';
	html_end_box(false);
}
/**
 * Dashboard toolbar: the time window, the cards that can be added and the refresh controls. A dashboard has no search.
 *
 * @param array<string, mixed>  $filters
 * @param array<string, string> $absent  Titles by key of the cards that are not on the dashboard.
 * @param int                   $refresh Automatic refresh interval in seconds; 0 is off.
 */
function alarmmanager_dashboard_toolbar(array $filters, array $absent, int $refresh): void {
	html_start_box(__esc('Alarm statistics', 'alarmmanager'), '100%', false, 3, 'center', '');
	print '<tr class="even noprint"><td>';

	// The time range applies as soon as it changes, so the toolbar needs no Go button.
	print '<form id="alarmmanager_filters" class="ccToolbar" method="get" action="alarmmanager.php"><input type="hidden" name="tab" value="dashboard">';
	print '<label class="ccToolbarLabel" for="alarmmanager_filter_range">' . __esc('Time range', 'alarmmanager') . '</label>' . alarmmanager_web_select('alarmmanager_filter_range', 'range', [3600 => __('Last hour', 'alarmmanager'), 21600 => __('Last 6 hours', 'alarmmanager'), 86400 => __('Last 24 hours', 'alarmmanager'), 604800 => __('Last 7 days', 'alarmmanager'), 2592000 => __('Last 30 days', 'alarmmanager')], (string) $filters['range']);

	// The next two controls have no name: they are not filters, so they stay out of the submitted URL.
	print '<label class="ccToolbarLabel" for="alarmmanager_dashboard_add">' . __esc('Add card', 'alarmmanager') . '</label><select id="alarmmanager_dashboard_add" class="ccAdd"><option value="">' . __esc('Add a card…', 'alarmmanager') . '</option>';

	foreach ($absent as $card => $title) {
		print '<option value="' . html_escape($card) . '">' . html_escape($title) . '</option>';
	}

	print '</select><div class="ccRefresh"><label class="ccToolbarLabel" for="alarmmanager_refresh">' . __esc('Refresh', 'alarmmanager') . '</label><select id="alarmmanager_refresh" class="ccRefreshInterval">';

	foreach ([0 => __('No Refresh', 'alarmmanager'), 30 => __('30 Seconds', 'alarmmanager'), 60 => __('1 Minute', 'alarmmanager'), 300 => __('5 Minutes', 'alarmmanager')] as $seconds => $text) {
		print '<option value="' . $seconds . '"' . ($seconds === $refresh ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	print '</select><button type="button" id="alarmmanager_refresh_now" class="ccTool" aria-label="' . __esc('Refresh', 'alarmmanager') . '" title="' . __esc('Refresh', 'alarmmanager') . '"><i class="fas fa-sync-alt" aria-hidden="true"></i></button></div>';
	print '</form><p class="alarmmanagerHint">' . __esc('Historical window uses UTC. Current conditions and queues ignore the time window.', 'alarmmanager') . '</p>';
	print '</td></tr>';
	html_end_box(false);
}
/**
 * This poller and the collectors with mirrored history.
 *
 * @return list<array<string, mixed>>
 */
function alarmmanager_view_collectors(): array {
	return alarmmanager_db_rows("SELECT p.id AS poller_id, COALESCE(NULLIF(p.name, ''), CONCAT('Poller #', p.id)) AS name FROM poller AS p WHERE p.id = ? OR (p.id > 1 AND EXISTS (SELECT 1 FROM plugin_alarmmanager_remote_history AS h WHERE h.poller_id = p.id)) ORDER BY p.name, p.id LIMIT 20", [alarmmanager_local_poller()]);
}
function alarmmanager_report_url(array $filters, string $tab, array $extra = []): string {
	$values = array_intersect_key($filters, array_flip(['until', 'event_id', 'query']));

	if ($tab === 'events' && isset($extra['event_id'])) {
		unset($values['query']);
	}

	$values = array_merge($values, ['tab' => $tab], $extra);

	if ($tab !== 'events') {
		unset($values['event_id']);
	}

	return 'alarmmanager.php?' . http_build_query($values);
}
/**
 * The dashboard: its toolbar and the viewer's cards, in the order and size they saved.
 *
 * @param array<string, mixed> $scope
 * @param array<string, mixed> $filters
 */
function alarmmanager_dashboard_markup(array $scope, array $filters): void {
	$layout  = alarmmanager_dashboard_layout($scope);
	$refresh = alarmmanager_dashboard_refresh_seconds();
	$catalog = [];

	foreach (array_intersect_key(alarmmanager_dashboard_card_meta(), array_flip(alarmmanager_dashboard_available_cards($scope))) as $card => $meta) {
		$catalog[$card] = $meta['title'];
	}

	alarmmanager_dashboard_toolbar($filters, array_diff_key($catalog, array_flip($layout['order'])), $refresh);

	print '<span id="alarmmanager_dashboard_status" role="status" aria-live="polite"></span>';
	print '<div id="alarmmanager_dashboard" class="ccGrid" data-csrf="' . html_escape(csrf_get_tokens()) . '" data-refresh-seconds="' . $refresh . '" data-catalog="' . html_escape(json_encode($catalog, JSON_THROW_ON_ERROR)) . '">';

	// Statistics can take seconds and the page holds the session, so the cards load afterwards through dashboard_card, which does not.
	foreach ($layout['order'] as $card) {
		print alarmmanager_dashboard_render_card($card, $scope, $filters, !empty($layout['expanded'][$card]), false);
	}

	print '</div><div id="alarmmanager_dashboard_dialog" hidden></div>';
}
/**
 * Report headers are derived from the row column aliases; the action column
 * is appended for administrative users on interactive kinds.
 */
function alarmmanager_report_table(string $kind, array $result, array $scope, array $filters, bool $detail = false): void {
	$action_kinds = ['conditions', 'deliveries', 'processing'];

	$title = $detail ? match ($kind) {
		'deliveries' => __('Integration results', 'alarmmanager'),
		'attempts'   => __('Delivery attempts', 'alarmmanager'),
		'decisions'  => __('Routing decisions', 'alarmmanager'),
		default      => __('Processing', 'alarmmanager')
	} : __($kind === 'conditions' ? 'Current active conditions' : ucfirst($kind), 'alarmmanager');
	print '<div class="alarmmanagerTableScroll" tabindex="0" role="region" aria-label="' . html_escape($title) . '">';
	html_start_box(html_escape($title), '100%', false, 3, 'center', '');

	if (!$result['rows']) {
		print "<tr class='odd'><td>" . __esc('No matching records.', 'alarmmanager') . '</td></tr>';
		html_end_box(true);
		print '</div>';

		return;
	}

	$headers      = array_keys($result['rows'][0]);
	$display_text = [];

	if ($kind === 'events') {
		$headers = array_values(array_filter(
			$headers,
			static fn (string $key): bool => !in_array($key, ['id', 'collector_id', 'collector_name'], true)
		));
		array_unshift($headers, 'collector_name');
	}

	foreach ($headers as $key) {
		$display_text[$key] = match ($key) {
			'integration_status'  => __esc('Integration status', 'alarmmanager'),
			'collector_name'      => __esc('Collector Name', 'alarmmanager'),
			'attempts'            => __esc('Attempts in current retry cycle', 'alarmmanager'),
			default               => __esc(ucfirst(str_replace('_', ' ', $key)), 'alarmmanager')
		};
	}

	if ($scope['admin'] && in_array($kind, $action_kinds, true)) {
		$display_text['action'] = __esc('Action', 'alarmmanager');
	}

	html_header(array_values($display_text), 1);

	foreach ($result['rows'] as $row) {
		form_alternate_row();

		foreach ($headers as $key) {
			$value = html_escape((string) ($row[$key] ?? '—'));

			$is_mirror = !isset($row['id']);

			if (($key === 'event_row_id' || ($key === 'id' && in_array($kind, ['events', 'conditions'], true))) && !$is_mirror) {
				$link = '<a class="linkOverDark" href="' . html_escape(alarmmanager_report_url($filters, 'events', ['event_id' => $row[$key]])) . '">' . html_escape((string) $row[$key]) . '</a>';
			} elseif ($key === 'payload' && !empty($row[$key])) {
				$link = '<a class="linkOverDark alarmmanagerPayloadLink" href="#" data-payload="' . $value . '">' . __esc('Display', 'alarmmanager') . '</a>';
			} elseif ($key === 'external_url' && !empty($row['external_id']) && !empty($row[$key])) {
				require_once(__DIR__ . '/integrations.php');

				try {
					$reference = alarmmanager_external_reference_validate(['id' => $row['external_id'], 'url' => $row[$key]]);
					$link      = '<a class="linkOverDark" href="' . html_escape($reference['url']) . '" target="_blank" rel="noopener noreferrer">' . $value . '</a>';
				} catch (Throwable $error) {
					$link = $value;
				}
			} else {
				$link = $value;
			}

			form_selectable_cell($link, (int) ($row['id'] ?? 0), '', 'left');
		}

		if ($scope['admin'] && in_array($kind, $action_kinds, true)) {
			print '<td>';

			if ($kind === 'conditions') {
				// Mirrored collector conditions have no state row on main to acknowledge.
				if (isset($row['id'])) {
					alarmmanager_post_form('acknowledge', ['stream_key' => $row['stream_key'], 'acknowledged' => $row['acknowledged'] ? 'no' : 'yes'], $row['acknowledged'] ? __('Clear acknowledgment', 'alarmmanager') : __('Acknowledge', 'alarmmanager'));
				}
			} elseif ($row['status'] === 'failed') {
				alarmmanager_post_form('replay', ['queue' => $kind === 'processing' ? 'processing' : 'delivery', 'id' => $row['id']] + ($detail ? ['event_id' => $filters['event_id']] : []), __('Replay failed job', 'alarmmanager'), true);
			}

			print '</td>';
		}

		form_end_row();
	}

	html_end_box(true);
	print '</div>';

	if ($detail) {
		if (count($result['rows']) === 100) {
			print '<p class="alarmmanagerHint">' . __esc('Latest 100 records for this event.', 'alarmmanager') . '</p>';
		}

		return;
	}
	print '<p class="alarmmanagerHint">' . __esc('Showing at most 50 records per page.', 'alarmmanager') . '</p>';
	print '<nav class="alarmmanagerPagination" aria-label="' . __esc('Pages', 'alarmmanager') . '">';

	if ($result['page'] > 1) {
		print '<a class="linkEdit" href="' . html_escape(alarmmanager_report_url($filters, $kind, ['page' => $result['page'] - 1])) . '">' . __esc('Previous', 'alarmmanager') . '</a>';
	}

	print '<span>' . __esc('Page %d', $result['page'], 'alarmmanager') . '</span>';

	if ($result['more'] && $result['page'] < 200) {
		print '<a class="linkEdit" href="' . html_escape(alarmmanager_report_url($filters, $kind, ['page' => $result['page'] + 1])) . '">' . __esc('Next', 'alarmmanager') . '</a>';
	}

	print '</nav>';
}
/** @param array<string, mixed> $scope */
function alarmmanager_event_detail_markup(array $event, array $scope = []): void {
	print '<details open class="alarmmanagerDashboardCard"><summary>' . __esc('Selected event details', 'alarmmanager') . '</summary><dl class="alarmmanagerEventDetail">';

	foreach (['event_id' => 'Source event ID', 'source' => 'Source', 'source_instance' => 'Source instance', 'resource_id' => 'Resource', 'alarm_key' => 'Alarm key', 'episode_id' => 'Episode', 'sequence' => 'Sequence', 'transition' => 'Transition', 'severity' => 'Severity', 'occurred_at' => 'Occurred at (UTC)', 'summary' => 'Summary', 'details' => 'Details'] as $key => $label) {
		print '<dt>' . __esc($label, 'alarmmanager') . '</dt><dd>' . html_escape((string) ($event[$key] ?? '—')) . '</dd>';
	}

	foreach (['device' => 'Device metadata', 'context' => 'Source context'] as $key => $label) {
		print '<dt>' . __esc($label, 'alarmmanager') . '</dt><dd><details><summary>' . __esc('Show metadata', 'alarmmanager') . '</summary><pre>' . html_escape(json_encode($event[$key], JSON_PRETTY_PRINT)) . '</pre></details></dd>';
	}

	print '</dl></details>';

	foreach ($event['_workflow'] ?? [] as $kind => $rows) {
		alarmmanager_report_table($kind, ['rows' => $rows], ['admin' => $scope['admin'] ?? false], ['event_id' => $event['_row_id']], true);
	}
}
function alarmmanager_csrf_field(): void {
	print '<input type="hidden" name="__csrf_magic" value="' . html_escape(csrf_get_tokens()) . '">';
}
function alarmmanager_post_form(string $action, array $hidden, string $label, bool $confirm = false): void {
	print '<form method="post" action="alarmmanager_admin.php" class="alarmmanagerInlineForm">';
	alarmmanager_csrf_field();
	print '<input type="hidden" name="action" value="' . html_escape($action) . '">';

	foreach ($hidden as $key => $value) {
		print '<input type="hidden" name="' . html_escape($key) . '" value="' . html_escape((string) $value) . '">';
	}

	if ($confirm) {
		print '<label><input type="checkbox" name="confirmed" value="yes" required> ' . __esc('Confirm replay may repeat an external effect', 'alarmmanager') . '</label>';
	}

	print '<button type="submit">' . html_escape($label) . '</button></form>';
}
