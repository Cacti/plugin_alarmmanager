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

const ALARMMANAGER_TABS = ['dashboard', 'conditions', 'events'];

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
 * @return array<string, mixed>
 */
function alarmmanager_view_filters(): array {
	$spec = [
		'range'        => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => 86400, 'options' => ['options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX]]],
		'severity'     => ['filter' => FILTER_CALLBACK, 'pageset' => true, 'default' => '', 'options' => ['options' => static fn ($value) => in_array($value, ['critical', 'major', 'minor', 'warning', 'info', 'clear'], true) ? $value : false]],
		'transition'   => ['filter' => FILTER_CALLBACK, 'pageset' => true, 'default' => '', 'options' => ['options' => static fn ($value) => in_array($value, ['raised', 'updated', 'reminder', 'recovered', 'occurrence'], true) ? $value : false]],
		'job'          => ['filter' => FILTER_CALLBACK, 'pageset' => true, 'default' => 'delivery', 'options' => ['options' => static fn ($value) => in_array($value, ['delivery', 'processing', 'attempt'], true) ? $value : false]],
		'status'       => ['filter' => FILTER_CALLBACK, 'pageset' => true, 'default' => '', 'options' => ['options' => static fn ($value) => in_array($value, ['pending', 'leased', 'completed', 'failed', 'success', 'retry', 'failure', 'abandoned', 'in_progress'], true) ? $value : false]],
		'source'       => ['filter' => FILTER_VALIDATE_REGEXP, 'pageset' => true, 'default' => '', 'options' => ['options' => ['regexp' => '/\A[A-Za-z0-9_.:@\/-]*\z/D']]],
		'reason'       => ['filter' => FILTER_VALIDATE_REGEXP, 'pageset' => true, 'default' => '', 'options' => ['options' => ['regexp' => '/\A[A-Za-z0-9_.:@\/-]*\z/D']]],
		'device_id'    => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => 0, 'options' => ['options' => ['min_range' => 0, 'max_range' => 2147483647]]],
		'collector_id' => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => 0, 'options' => ['options' => ['min_range' => 0, 'max_range' => 2147483647]]],
		'endpoint_id'  => ['filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => 0, 'options' => ['options' => ['min_range' => 0, 'max_range' => 2147483647]]],
		'current'      => ['filter' => FILTER_CALLBACK, 'pageset' => true, 'default' => '0', 'options' => ['options' => static fn ($value) => in_array($value, ['0', '1'], true) ? $value : false]],
		'acknowledged' => ['filter' => FILTER_CALLBACK, 'pageset' => true, 'default' => '', 'options' => ['options' => static fn ($value) => in_array($value, ['', '0', '1'], true) ? $value : false]],
	];

	validate_store_request_vars($spec, 'sess_am');

	$values = [];

	foreach (array_keys($spec) as $key) {
		$values[$key] = get_request_var($key, $spec[$key]['default']);
	}

	$values['until']    = get_filter_request_var('until', FILTER_VALIDATE_INT, ['options' => ['min_range' => 946684800, 'max_range' => time() + 60], 'default' => time()]);
	$values['page']     = get_filter_request_var('page', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 200], 'default' => 1]);
	$values['query']    = get_nfilter_request_var('query') ?? '';
	$values['tab']      = alarmmanager_view_tab();
	$values['event_id'] = $values['tab'] === 'events'
		? get_filter_request_var('event_id', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => PHP_INT_MAX], 'default' => 0]) : 0;

	return alarmmanager_report_filters($values);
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
 * @return never
 */
function alarmmanager_view_error(Throwable $error): void {
	http_response_code($error instanceof InvalidArgumentException ? 400 : ($error instanceof AlarmManager\StorageException ? 503 : 403));

	$message = __('Report unavailable or permission denied.', 'alarmmanager');

	if (get_nfilter_request_var('action') === 'dashboard_data') {
		header('Content-Type: application/json');
		print json_encode(['error' => $message]) . "\n";
		exit;
	}

	print html_escape($message);
	exit;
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
function alarmmanager_web_filters(array $filters, string $tab, bool $dashboard = false): void {
	html_start_box($dashboard ? __esc('Alarm statistics', 'alarmmanager') : __esc('Filters', 'alarmmanager'), '100%', false, 3, 'center', '');
	print "<tr class='even noprint'><td class='noprint'><form id='alarmmanager_filters' method='get' action='alarmmanager.php' class='alarmmanagerDashboardBar'>";
	print '<input type="hidden" name="tab" value="' . html_escape($tab) . '">';
	print '<div class="alarmmanagerSearchHeader"><h2>' . __esc($dashboard ? 'Alarm statistics' : 'Filters', 'alarmmanager') . '</h2><div class="alarmmanagerDashboardTimespan"><label>' . __esc('Time range', 'alarmmanager') . ' <select name="range">';

	foreach ([3600 => 'Last hour', 21600 => 'Last 6 hours', 86400 => 'Last 24 hours', 604800 => 'Last 7 days', 2592000 => 'Last 30 days'] as $value => $label) {
		print '<option value="' . $value . '" ' . ($filters['range'] === $value ? 'selected' : '') . '>' . __esc($label, 'alarmmanager') . '</option>';
	}

	print '</select></label></div><label>' . __esc('Refresh', 'alarmmanager') . ' <select id="alarmmanager_refresh"><option value="0">' . __esc('Off', 'alarmmanager') . '</option><option value="30">30s</option><option value="60">60s</option><option value="300">5m</option></select></label></div><div class="alarmmanagerDashboardBarRow">';
	$fields = array_map(static fn (array $field): array => array_diff_key($field, ['column' => true]), alarmmanager_report_query_fields($tab));
	print '</div><fieldset class="alarmmanagerQueryBuilder" data-query-fields="' . html_escape(json_encode($fields, JSON_THROW_ON_ERROR)) . '"><legend>' . __esc('Search conditions', 'alarmmanager') . '</legend><div class="alarmmanagerQueryRows"></div><details class="alarmmanagerQueryRaw"><summary>' . __esc('Advanced filter JSON', 'alarmmanager') . '</summary><label>' . __esc('Filter document', 'alarmmanager') . '<textarea name="query" maxlength="8192">' . html_escape($filters['query'] ?? '') . '</textarea></label></details></fieldset><details class="alarmmanagerQuickFilters"><summary>' . __esc('Quick filters', 'alarmmanager') . '</summary><div class="alarmmanagerDashboardBarRow">';
	print '<label>' . __esc('Source', 'alarmmanager') . ' <input name="source" maxlength="32" value="' . html_escape((string) $filters['source']) . '"></label><label>' . __esc('Severity', 'alarmmanager') . ' <select name="severity"><option value="">' . __esc('All', 'alarmmanager') . '</option>';

	foreach (['critical', 'major', 'minor', 'warning', 'info', 'clear'] as $value) {
		print '<option ' . ($filters['severity'] === $value ? 'selected' : '') . '>' . html_escape($value) . '</option>';
	}

	print '</select></label>';
	print '<label>' . __esc('Device ID', 'alarmmanager') . ' <input name="device_id" type="number" min="0" max="2147483647" value="' . html_escape((string) $filters['device_id']) . '"></label>';

	if ($tab === 'events') {
		print '<label>' . __esc('Status type', 'alarmmanager') . ' <select name="job">';

		foreach (['delivery' => 'Integration', 'processing' => 'Processing', 'attempt' => 'Attempt'] as $value => $label) {
			print '<option value="' . $value . '"' . (($filters['job'] ?? 'delivery') === $value ? ' selected' : '') . '>' . __esc($label, 'alarmmanager') . '</option>';
		}
		print '</select></label>';
	}

	if (!$dashboard) {
		if ($tab === 'events') {
			print '<label>' . __esc('Status', 'alarmmanager') . ' <select name="status"><option value="">' . __esc('All', 'alarmmanager') . '</option>';

			foreach (['pending' => 'Pending', 'leased' => 'Sending / processing', 'completed' => 'Delivered / processed', 'failed' => 'Failed', 'success' => 'Successful attempt', 'retry' => 'Retry attempt', 'failure' => 'Failed attempt', 'abandoned' => 'Abandoned attempt', 'in_progress' => 'Attempt in progress'] as $value => $label) {
				print '<option value="' . $value . '"' . ($filters['status'] === $value ? ' selected' : '') . '>' . __esc($label, 'alarmmanager') . '</option>';
			}
			print '</select></label>';
		}

		foreach (array_merge($tab === 'events' ? ['transition', 'endpoint_id', 'event_id'] : ['transition', 'status', 'reason', 'endpoint_id', 'acknowledged']) as $key) {
			print '<label>' . __esc($key === 'event_id' ? 'Event row ID' : str_replace('_', ' ', ucfirst($key)), 'alarmmanager') . ' <input name="' . html_escape($key) . '" maxlength="32" value="' . html_escape((string) $filters[$key]) . '"></label>';
		}
	}

	if ($tab === 'events') {
		print '<label>' . __esc('Collector ID', 'alarmmanager') . ' <select name="collector_id"><option value="0">' . __esc('Local and mirrored collectors', 'alarmmanager') . '</option>';

		foreach (alarmmanager_view_collectors() as $collector) {
			print '<option value="' . (int) $collector['poller_id'] . '"' . (($filters['collector_id'] ?? 0) === (int) $collector['poller_id'] ? ' selected' : '') . '>' . html_escape((string) $collector['poller_id'] . ' - ' . $collector['name'] . ($collector['name'] === '' ? '' : ' (' . __('mirrored', 'alarmmanager') . ')')) . '</option>';
		}
		print '</select></label>';

		if (($filters['collector_id'] ?? 0) > 1) {
			print '<p class="alarmmanagerHint" role="note">' . __esc('Mirrored events carry no Record ID and no detail view.', 'alarmmanager') . '</p>';
		} else {
			print '<p class="alarmmanagerHint" role="note">' . __esc('Mirrored collector events are always included here unless you narrow by a specific remote Collector ID.', 'alarmmanager') . '</p>';
		}
	}

	print '</div></details><div class="alarmmanagerDashboardBarRow">';

	if ($dashboard) {
		foreach (['collector_id', 'transition', 'status', 'reason', 'job', 'endpoint_id'] as $key) {
			print '<input type="hidden" name="' . $key . '" value="' . html_escape((string) $filters[$key]) . '">';
		}
	}
	print '<input type="hidden" name="current" value="' . ($filters['current'] ? '1' : '0') . '">';
	print '<button type="submit">' . __esc('Apply', 'alarmmanager') . '</button><a href="' . html_escape('alarmmanager.php?tab=' . $tab . '&clear=1') . '">' . __esc('Reset', 'alarmmanager') . '</a></div></form></td></tr>';
	html_end_box(false);
	print '<p class="alarmmanagerHint">' . __esc('Historical window uses UTC. Current conditions and queues ignore the time window.', 'alarmmanager') . '</p>';
}
/** @return list<array<string, mixed>> */
function alarmmanager_view_collectors(): array {
	return alarmmanager_db_rows('SELECT p.id AS poller_id, p.name FROM poller AS p WHERE p.id > 1 AND EXISTS (SELECT 1 FROM plugin_alarmmanager_remote_history AS h WHERE h.poller_id = p.id) ORDER BY p.name, p.id LIMIT 20');
}
function alarmmanager_report_url(array $filters, string $tab, array $extra = []): string {
	$values = array_intersect_key($filters, array_flip(['job', 'range', 'until', 'source', 'severity', 'transition', 'status', 'reason', 'device_id', 'endpoint_id', 'event_id', 'current', 'acknowledged', 'query', 'collector_id']));

	if ($tab === 'events' && isset($extra['event_id'])) {
		unset($values['query'], $values['status'], $values['endpoint_id']);
	}

	$values = array_merge($values, ['tab' => $tab], $extra);

	if ($tab !== 'events') {
		unset($values['event_id']);
	}

	return 'alarmmanager.php?' . http_build_query($values);
}
function alarmmanager_dashboard_markup(): void {
	print '<div id="alarmmanager_dashboard" aria-live="polite"><p id="alarmmanager_dashboard_status" role="status">' . __esc('Loading statistics…', 'alarmmanager') . '</p><div id="alarmmanager_current" class="alarmmanagerSummary"></div><div id="alarmmanager_historical" class="alarmmanagerSummary"></div><div class="alarmmanagerDashboardGrid">';

	foreach ([
		'transitions' => 'Transitions received',
		'severity'    => 'Severity breakdown',
		'source'      => 'Source breakdown (top 10)',
		'deliveries'  => 'Delivery jobs created',
		'attempts'    => 'Attempts started',
		'suppression' => 'Routing and suppression decisions',
		'endpoints'   => 'Endpoint performance (top 10)',
		'queues'      => 'Current queues',
		'workers'     => 'Current worker health'
	] as $id => $label) {
		print '<article class="ccCard" data-card="' . html_escape($id) . '" data-severity="none" id="alarmmanager_panel_' . html_escape($id) . '"><header class="ccCardHeader"><h3 class="ccTitle">' . __esc($label, 'alarmmanager') . '</h3><span class="ccTools"><button type="button" class="ccTool alarmmanagerCardToggle" aria-expanded="true">' . __esc('Collapse', 'alarmmanager') . '</button></span></header><div class="ccCardBody alarmmanagerCardBody"><div class="alarmmanagerChart" id="alarmmanager_chart_' . html_escape($id) . '" ' . (in_array($id, ['endpoints', 'queues', 'workers'], true) ? 'hidden' : '') . '></div><div class="alarmmanagerLegend" id="alarmmanager_legend_' . html_escape($id) . '"></div></div></article>';
	}

	print '</div></div>';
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
