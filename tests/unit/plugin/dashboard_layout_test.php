<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Dashboard layout', function (): void {
	beforeEach(function (): void {
		alarmmanager_test_load('includes/dashboard_layout.php');
		$GLOBALS['alarmmanager_test_csrf_valid'] = true;
		$GLOBALS['alarmmanager_test_request']    = [];
		$_SERVER['REQUEST_METHOD']               = 'POST';
	});

	afterEach(function (): void {
		unset($GLOBALS['alarmmanager_test_csrf_valid'], $GLOBALS['alarmmanager_test_request'], $_SERVER['REQUEST_METHOD']);
	});

	$admin  = ['user_id' => 1, 'admin' => true, 'device_sql' => '1 = 1'];
	$viewer = ['user_id' => 5, 'admin' => false, 'device_sql' => '1 = 1'];

	$save = static function (mixed $saved): void {
		$GLOBALS['alarmmanager_test_user_settings']['alarmmanager_dashboard_layout'] = is_string($saved) ? $saved : json_encode($saved);
	};

	$post = static function (string $action, array $scope, array $request): array {
		$GLOBALS['alarmmanager_test_request'] = $request;

		return alarmmanager_dashboard_post($action, $scope, alarmmanager_report_filters([]));
	};

	it('shows every card by default and for an unreadable layout', function () use ($admin, $viewer, $save): void {
		expect(alarmmanager_dashboard_layout($admin))->toBe(['order' => alarmmanager_dashboard_available_cards($admin), 'expanded' => []]);

		foreach (['', '{', '7', '"text"', '[]', '{"order":"queues"}', '{"order":null}'] as $saved) {
			$save($saved);
			expect(alarmmanager_dashboard_layout($viewer))->toBe(['order' => alarmmanager_dashboard_available_cards($viewer), 'expanded' => []]);
		}
	});

	it('drops unknown, duplicate and malformed entries of a saved layout', function () use ($admin, $save): void {
		$all = alarmmanager_dashboard_available_cards($admin);
		$save([
			'order'    => ['queues', 'retired', ['overview'], 'queues', 7, null, 'severity'],
			'hidden'   => array_merge(array_diff($all, ['queues', 'severity']), ['queues', ['x']]),
			'expanded' => ['queues' => true, 'source' => false, 'retired' => true, 'severity' => true]
		]);

		expect(alarmmanager_dashboard_layout($admin))->toBe(['order' => ['queues', 'severity'], 'expanded' => ['queues' => true]]);

		$save(['order' => ['queues'], 'hidden' => 'all', 'expanded' => 'yes']);
		expect(alarmmanager_dashboard_layout($admin)['expanded'])->toBe([]);
		expect(alarmmanager_dashboard_layout($admin)['order'])->toHaveCount(count($all));
	});

	it('appends a card added by an upgrade but not one the user removed', function () use ($admin, $save): void {
		$known = array_values(array_diff(alarmmanager_dashboard_available_cards($admin), ['overview', 'source']));
		$save(['order' => $known, 'expanded' => [], 'hidden' => ['source']]);

		expect(alarmmanager_dashboard_layout($admin)['order'])->toBe([...$known, 'overview']);
	});

	it('keeps an empty dashboard empty', function () use ($admin, $post): void {
		expect($post('dashboard_layout', $admin, ['layout' => '{"order":[],"expanded":{}}']))->toBe(['ok' => true]);
		expect(alarmmanager_dashboard_layout($admin))->toBe(['order' => [], 'expanded' => []]);
	});

	it('never gives a viewer the administrator cards of a saved layout', function () use ($viewer, $save): void {
		$save(['order' => ['workers', 'queues'], 'expanded' => ['workers' => true], 'hidden' => []]);
		$layout = alarmmanager_dashboard_layout($viewer);

		expect($layout['order'][0])->toBe('queues');
		expect($layout['order'])->not->toContain('workers');
		expect($layout['expanded'])->toBe([]);
	});

	it('saves the posted order and expansion', function () use ($viewer, $post): void {
		expect($post('dashboard_layout', $viewer, ['layout' => '{"order":["queues","overview","queues"],"expanded":{"queues":true,"overview":true}}']))->toBe(['ok' => true]);

		$saved = json_decode($GLOBALS['alarmmanager_test_user_settings']['alarmmanager_dashboard_layout'], true);
		expect($saved['order'])->toBe(['queues', 'overview']);
		expect($saved['expanded'])->toBe(['queues' => true]);
		expect($saved['hidden'])->toBe(['transitions', 'severity', 'source', 'deliveries', 'attempts', 'suppression', 'endpoints']);
		expect(alarmmanager_dashboard_layout($viewer))->toBe(['order' => ['queues', 'overview'], 'expanded' => ['queues' => true]]);
	});

	it('refuses a malformed layout or a card the viewer may not see and keeps the saved one', function () use ($viewer, $post, $save): void {
		$save(['order' => ['queues'], 'expanded' => [], 'hidden' => []]);
		$before = $GLOBALS['alarmmanager_test_user_settings'];

		foreach (['', '{', '[]', '{"order":"queues"}', '{"order":["workers"]}', '{"order":["retired"]}', '{"order":[["queues"]]}', ['order' => ['queues']]] as $layout) {
			expect($post('dashboard_layout', $viewer, ['layout' => $layout]))->toHaveKey('error');
		}

		expect($GLOBALS['alarmmanager_test_user_settings'])->toBe($before);
	});

	it('renders one posted card', function () use ($admin, $viewer, $post): void {
		$result = $post('dashboard_card', $admin, ['card' => 'queues', 'expanded' => '1']);
		expect($result['card'])->toBe('queues');
		expect($result['html'])->toStartWith('<section class="ccCard ccW4 ccCardExpandable ccCardExpanded"');
		expect($post('dashboard_card', $admin, ['card' => 'queues', 'expanded' => '0'])['html'])->toContain('data-expanded="0"');

		foreach (['workers', 'retired', '', ['queues']] as $card) {
			expect(array_keys($post('dashboard_card', $viewer, ['card' => $card])))->toBe(['error']);
		}
	});

	it('saves only an offered refresh interval', function () use ($admin, $post): void {
		expect(alarmmanager_dashboard_refresh_seconds())->toBe(0);

		foreach ([30, 60, 300, 0] as $seconds) {
			expect($post('dashboard_refresh', $admin, ['refresh' => (string) $seconds]))->toBe(['ok' => true]);
			expect(alarmmanager_dashboard_refresh_seconds())->toBe($seconds);
		}

		foreach (['5', '', '-30', '30s', ['30']] as $value) {
			expect($post('dashboard_refresh', $admin, ['refresh' => $value]))->toHaveKey('error');
		}

		$GLOBALS['alarmmanager_test_user_settings']['alarmmanager_dashboard_refresh'] = '1';
		expect(alarmmanager_dashboard_refresh_seconds())->toBe(0);
	});

	it('leaves the report pages without a time window of their own', function (): void {
		// A Received condition bounds Events; an old time range in the address is ignored.
		foreach (['events', 'conditions'] as $tab) {
			$filters = alarmmanager_report_filters(['range' => '999999', 'tab' => $tab, 'until' => 1700000000]);
			expect([$filters['current'], $filters['from'], $filters['to']])->toBe([true, '1970-01-01 00:00:00', '2023-11-14 22:13:20']);
		}
		expect(alarmmanager_report_filters(['range' => 86400])['current'])->toBeFalse();
		expect(fn () => alarmmanager_report_filters(['range' => 0, 'tab' => 'dashboard']))->toThrow(InvalidArgumentException::class);
		expect(fn () => alarmmanager_report_filters(['range' => 0]))->toThrow(InvalidArgumentException::class);

		// Source and Severity are search conditions now; the old request values and the current flag are ignored.
		$filters = alarmmanager_report_filters(['source' => 'thold', 'severity' => 'major', 'current' => '1']);
		expect($filters)->not->toHaveKey('source')->not->toHaveKey('severity');
		expect($filters['current'])->toBeFalse();
	});

	it('reads an emptied number field as no filter', function (): void {
		$filters = alarmmanager_report_filters(['event_id' => '', 'page' => '']);

		expect([$filters['event_id'], $filters['page']])->toBe([0, 1]);
		expect(fn () => alarmmanager_report_filters(['event_id' => 'x']))->toThrow(InvalidArgumentException::class);
	});

	it('refuses GET, a bad CSRF token and an unknown action', function () use ($admin, $post): void {
		$requests = ['dashboard_card' => ['card' => 'queues'], 'dashboard_layout' => ['layout' => '{"order":[]}'], 'dashboard_refresh' => ['refresh' => '30']];

		foreach ($requests as $action => $request) {
			$_SERVER['REQUEST_METHOD'] = 'GET';
			expect(array_keys($post($action, $admin, $request)))->toBe(['error']);

			$_SERVER['REQUEST_METHOD']               = 'POST';
			$GLOBALS['alarmmanager_test_csrf_valid'] = false;
			expect(array_keys($post($action, $admin, $request)))->toBe(['error']);
			$GLOBALS['alarmmanager_test_csrf_valid'] = true;
		}

		expect($post('dashboard_data', $admin, []))->toHaveKey('error');
		expect($GLOBALS['alarmmanager_test_user_settings'])->toBe([]);
	});
});
