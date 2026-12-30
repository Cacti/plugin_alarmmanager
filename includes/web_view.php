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
require_once(__DIR__ . '/dashboard_cards.php');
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

	validate_store_request_vars($spec, $session);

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

	if (in_array(get_nfilter_request_var('action'), ['dashboard_data', ...ALARMMANAGER_DASHBOARD_ACTIONS], true)) {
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
/**
 * Choices of a filter that is a select; an empty list means a text or number field.
 *
 * @return array<int|string, string>
 */
function alarmmanager_filter_choices(string $key): array {
	if ($key === 'collector_id') {
		$choices = [0 => __('Local and mirrored collectors', 'alarmmanager')];

		foreach (alarmmanager_view_collectors() as $collector) {
			$choices[(int) $collector['poller_id']] = $collector['poller_id'] . ' - ' . $collector['name'] . ($collector['name'] === '' ? '' : ' (' . __('mirrored', 'alarmmanager') . ')');
		}

		return $choices;
	}

	$all  = ['' => __('All', 'alarmmanager')];
	$same = static fn (string ...$values): array => $all + array_combine($values, $values);

	return match ($key) {
		'range'        => [3600 => __('Last hour', 'alarmmanager'), 21600 => __('Last 6 hours', 'alarmmanager'), 86400 => __('Last 24 hours', 'alarmmanager'), 604800 => __('Last 7 days', 'alarmmanager'), 2592000 => __('Last 30 days', 'alarmmanager')],
		'severity'     => $same('critical', 'major', 'minor', 'warning', 'info', 'clear'),
		'transition'   => $same('raised', 'updated', 'reminder', 'recovered', 'occurrence'),
		'job'          => ['delivery' => __('Integration', 'alarmmanager'), 'processing' => __('Processing', 'alarmmanager'), 'attempt' => __('Attempt', 'alarmmanager')],
		'status'       => $all + ['pending' => __('Pending', 'alarmmanager'), 'leased' => __('Sending / processing', 'alarmmanager'), 'completed' => __('Delivered / processed', 'alarmmanager'), 'failed' => __('Failed', 'alarmmanager'), 'success' => __('Successful attempt', 'alarmmanager'), 'retry' => __('Retry attempt', 'alarmmanager'), 'failure' => __('Failed attempt', 'alarmmanager'), 'abandoned' => __('Abandoned attempt', 'alarmmanager'), 'in_progress' => __('Attempt in progress', 'alarmmanager')],
		'acknowledged' => $all + [0 => __('No', 'alarmmanager'), 1 => __('Yes', 'alarmmanager')],
		default        => []
	};
}
/**
 * Label and control of one report filter.
 *
 * @param array<string, mixed> $filters
 *
 * @return array{0: string, 1: string} The label and the control, for the page to place.
 */
function alarmmanager_filter_field(string $key, array $filters): array {
	$label = match ($key) {
		'range'        => __('Time range', 'alarmmanager'),
		'severity'     => __('Severity', 'alarmmanager'),
		'source'       => __('Source', 'alarmmanager'),
		'device_id'    => __('Device ID', 'alarmmanager'),
		'transition'   => __('Transition', 'alarmmanager'),
		'job'          => __('Status type', 'alarmmanager'),
		'status'       => __('Status', 'alarmmanager'),
		'reason'       => __('Reason', 'alarmmanager'),
		'endpoint_id'  => __('Endpoint ID', 'alarmmanager'),
		'event_id'     => __('Event row ID', 'alarmmanager'),
		'collector_id' => __('Collector ID', 'alarmmanager'),
		'acknowledged' => __('Acknowledged', 'alarmmanager'),
		default        => throw new InvalidArgumentException('invalid_filter')
	};
	$id      = 'alarmmanager_filter_' . $key;
	$value   = (string) $filters[$key];
	$choices = alarmmanager_filter_choices($key);
	$label   = '<label class="ccToolbarLabel" for="' . $id . '">' . html_escape($label) . '</label>';

	if (!$choices) {
		$type = in_array($key, ['source', 'reason'], true) ? 'type="text" size="16" maxlength="32"' : 'type="number" min="0"' . ($key === 'event_id' ? '' : ' max="2147483647"');

		return [$label, '<input id="' . $id . '" name="' . $key . '" ' . $type . ' value="' . html_escape($value) . '">'];
	}

	$html = '<select id="' . $id . '" name="' . $key . '">';

	// A value that is not offered, such as a collector without a name, stays selected instead of being dropped on submit.
	foreach ($choices + [$value => $value] as $choice => $text) {
		$html .= '<option value="' . html_escape((string) $choice) . '"' . ((string) $choice === $value ? ' selected' : '') . '>' . html_escape($text) . '</option>';
	}

	return [$label, $html . '</select>'];
}
/**
 * Collapsed filter section with the query builder and the less-used filters of a tab. It is open when one of them is set.
 *
 * @param array<string, mixed> $filters
 */
function alarmmanager_web_advanced_filters(array $filters, string $tab): void {
	$keys = match ($tab) {
		'dashboard' => ['transition', 'job', 'status', 'reason', 'endpoint_id', 'collector_id'],
		'events'    => ['job', 'status', 'transition', 'endpoint_id', 'event_id', 'collector_id'],
		default     => ['transition', 'status', 'reason', 'endpoint_id', 'acknowledged']
	};
	$set    = array_filter($keys, static fn (string $key): bool => !in_array($filters[$key], ['', 0, 'delivery'], true));
	$fields = array_map(static fn (array $field): array => array_diff_key($field, ['column' => true]), alarmmanager_report_query_fields($tab));

	print '<details class="alarmmanagerAdvanced"' . ($set || $filters['query'] !== '' ? ' open' : '') . '><summary>' . __esc('Advanced', 'alarmmanager') . '</summary>';
	print '<fieldset class="alarmmanagerQueryBuilder" data-query-fields="' . html_escape(json_encode($fields, JSON_THROW_ON_ERROR)) . '"><legend>' . __esc('Search conditions', 'alarmmanager') . '</legend><div class="alarmmanagerQueryRows"></div><details class="alarmmanagerQueryRaw"><summary>' . __esc('Advanced filter JSON', 'alarmmanager') . '</summary><label>' . __esc('Filter document', 'alarmmanager') . '<textarea name="query" maxlength="8192">' . html_escape($filters['query']) . '</textarea></label></details></fieldset>';
	print '<div class="alarmmanagerAdvancedFields">';

	foreach ($keys as $key) {
		print '<span>' . implode(' ', alarmmanager_filter_field($key, $filters)) . '</span>';
	}

	print '</div>';

	if ($tab === 'events') {
		print '<p class="alarmmanagerHint" role="note">' . ($filters['collector_id'] > 1
			? __esc('Mirrored events carry no Record ID and no detail view.', 'alarmmanager')
			: __esc('Mirrored collector events are always included here unless you narrow by a specific remote Collector ID.', 'alarmmanager')) . '</p>';
	}

	print '</details>';
}
/**
 * Fields every filter form submits without showing them.
 *
 * @param array<string, mixed> $filters
 */
function alarmmanager_web_hidden_filters(array $filters, string $tab): void {
	print '<input type="hidden" name="tab" value="' . html_escape($tab) . '"><input type="hidden" name="current" value="' . ($filters['current'] ? '1' : '0') . '">';
}
/** Buttons that apply and clear the filters of a tab. */
function alarmmanager_web_filter_buttons(string $tab): void {
	print '<button type="submit" class="ui-button ui-corner-all ui-widget" title="' . __esc('Set/Refresh Filters', 'alarmmanager') . '">' . __esc('Go', 'alarmmanager') . '</button> ';
	print '<a class="ui-button ui-corner-all ui-widget" href="' . html_escape('alarmmanager.php?tab=' . $tab . '&clear=1') . '" title="' . __esc('Clear Filters', 'alarmmanager') . '">' . __esc('Clear', 'alarmmanager') . '</a>';
}
function alarmmanager_web_filter_hint(): void {
	print '<p class="alarmmanagerHint">' . __esc('Historical window uses UTC. Current conditions and queues ignore the time window.', 'alarmmanager') . '</p>';
}
/**
 * Filters of the Active conditions and Events reports, laid out like the filter of a Cacti list page.
 *
 * @param array<string, mixed> $filters
 */
function alarmmanager_web_filters(array $filters, string $tab): void {
	html_start_box(__esc('Filters', 'alarmmanager'), '100%', false, 3, 'center', '');
	print "<tr class='even noprint'><td class='noprint'><form id='alarmmanager_filters' method='get' action='alarmmanager.php'>";
	alarmmanager_web_hidden_filters($filters, $tab);
	print '<table class="filterTable"><tr>';

	foreach (['range', 'source', 'severity', 'device_id'] as $key) {
		print '<td>' . implode('</td><td>', alarmmanager_filter_field($key, $filters)) . '</td>';
	}

	print '<td><span>';
	alarmmanager_web_filter_buttons($tab);
	print '</span></td></tr></table>';
	alarmmanager_web_advanced_filters($filters, $tab);
	print '</form></td></tr>';
	html_end_box(false);
	alarmmanager_web_filter_hint();
}
/**
 * Dashboard toolbar: filters, the cards that can be added and the refresh controls.
 *
 * @param array<string, mixed>  $filters
 * @param array<string, string> $absent  Titles by key of the cards that are not on the dashboard.
 * @param int                   $refresh Automatic refresh interval in seconds; 0 is off.
 */
function alarmmanager_dashboard_toolbar(array $filters, array $absent, int $refresh): void {
	print '<form id="alarmmanager_filters" class="ccToolbar" method="get" action="alarmmanager.php">';
	alarmmanager_web_hidden_filters($filters, 'dashboard');

	foreach (['range', 'source', 'severity', 'device_id'] as $key) {
		print implode('', alarmmanager_filter_field($key, $filters));
	}

	alarmmanager_web_filter_buttons('dashboard');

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
	alarmmanager_web_advanced_filters($filters, 'dashboard');
	print '</form>';
	alarmmanager_web_filter_hint();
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

	foreach ($layout['order'] as $card) {
		print alarmmanager_dashboard_render_card($card, $scope, $filters, !empty($layout['expanded'][$card]));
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
