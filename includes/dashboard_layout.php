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
 | Each user's saved statistics dashboard: card order, expansion and        |
 | refresh interval, and the POST actions that change them.                |
 +-------------------------------------------------------------------------+
*/

require_once(__DIR__ . '/dashboard_cards.php');

const ALARMMANAGER_DASHBOARD_INTERVALS = [0, 30, 60, 300];

/**
 * The available cards named in untrusted input, in its order and without repeats.
 *
 * @param list<string> $available
 *
 * @return list<string>
 */
function alarmmanager_dashboard_known_cards(mixed $cards, array $available): array {
	return is_array($cards) ? array_values(array_unique(array_intersect(array_filter($cards, is_string(...)), $available))) : [];
}
/**
 * The cards saved as expanded that are available and can expand.
 *
 * @param list<string> $available
 *
 * @return array<string, bool>
 */
function alarmmanager_dashboard_expanded_cards(mixed $expanded, array $available): array {
	$expandable = array_filter(alarmmanager_dashboard_card_meta(), static fn (array $card): bool => $card['expandable']);
	$known      = alarmmanager_dashboard_known_cards(is_array($expanded) ? array_keys(array_filter($expanded)) : [], array_intersect($available, array_keys($expandable)));

	return array_fill_keys($known, true);
}
/**
 * The signed-in user's dashboard. A card the saved layout neither shows nor
 * hides is new since it was saved, and is appended.
 *
 * @param array<string, mixed> $scope
 *
 * @return array{order: list<string>, expanded: array<string, bool>}
 */
function alarmmanager_dashboard_layout(array $scope): array {
	$available = alarmmanager_dashboard_available_cards($scope);
	$saved     = json_decode((string) read_user_setting('alarmmanager_dashboard_layout', '', true), true);

	if (!is_array($saved) || !is_array($saved['order'] ?? null)) {
		return ['order' => $available, 'expanded' => []];
	}

	$order  = alarmmanager_dashboard_known_cards($saved['order'], $available);
	$hidden = alarmmanager_dashboard_known_cards($saved['hidden'] ?? null, $available);

	return [
		'order'    => [...$order, ...array_values(array_diff($available, $order, $hidden))],
		'expanded' => alarmmanager_dashboard_expanded_cards($saved['expanded'] ?? null, $available)
	];
}
/** The signed-in user's refresh interval in seconds; 0 is off. */
function alarmmanager_dashboard_refresh_seconds(): int {
	$seconds = (int) read_user_setting('alarmmanager_dashboard_refresh', 0, true);

	return in_array($seconds, ALARMMANAGER_DASHBOARD_INTERVALS, true) ? $seconds : 0;
}
/**
 * Run one dashboard POST action for the signed-in user.
 *
 * @param array<string, mixed> $scope
 * @param array<string, mixed> $filters
 *
 * @return array{error: string}|array{ok: true}|array{card: string, html: string} The JSON response.
 */
function alarmmanager_dashboard_post(string $action, array $scope, array $filters): array {
	$invalid = ['error' => __('Invalid request. Please try again.', 'alarmmanager')];

	if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrf_check(false)) {
		return $invalid;
	}

	$available = alarmmanager_dashboard_available_cards($scope);

	if ($action === 'dashboard_card') {
		$card = get_nfilter_request_var('card');

		if (!in_array($card, $available, true)) {
			return ['error' => __('Unknown card.', 'alarmmanager')];
		}

		return ['card' => $card, 'html' => alarmmanager_dashboard_render_card($card, $scope, $filters, get_nfilter_request_var('expanded') === '1')];
	}

	if ($action === 'dashboard_layout') {
		$layout = get_nfilter_request_var('layout');
		$layout = is_string($layout) ? json_decode($layout, true) : null;

		if (!is_array($layout) || !is_array($layout['order'] ?? null)) {
			return $invalid;
		}

		foreach ($layout['order'] as $card) {
			if (!in_array($card, $available, true)) {
				return ['error' => __('Unknown card.', 'alarmmanager')];
			}
		}

		$order = alarmmanager_dashboard_known_cards($layout['order'], $available);
		set_user_setting('alarmmanager_dashboard_layout', json_encode([
			'order'    => $order,
			'expanded' => alarmmanager_dashboard_expanded_cards($layout['expanded'] ?? null, $available),
			'hidden'   => array_values(array_diff($available, $order))
		], JSON_THROW_ON_ERROR));

		return ['ok' => true];
	}

	if ($action === 'dashboard_refresh') {
		$seconds = get_nfilter_request_var('refresh');

		if (!in_array($seconds, array_map(strval(...), ALARMMANAGER_DASHBOARD_INTERVALS), true)) {
			return ['error' => __('Invalid refresh interval.', 'alarmmanager')];
		}

		set_user_setting('alarmmanager_dashboard_refresh', (int) $seconds);

		return ['ok' => true];
	}

	return $invalid;
}
