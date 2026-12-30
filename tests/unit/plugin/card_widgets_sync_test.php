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
*/

/*
 * css/card-widgets.css is a verbatim copy of Cacti core's
 * include/css/card-widgets.css.  Like the rest of the card library it is loaded only when the running core does
 * not ship the file.  The pinned hash is the core file as of
 * Cacti/cacti#9322 and Cacti/cacti#9323;
 * re-sync the file and update the hash together.
 */

describe('Card widgets sync', function (): void {
	/**
	 * Run the asset section of alarmmanager.php against a Cacti tree that does or does not
	 * ship the shared card files, and return the plugin files it loads, in order.
	 *
	 * @param bool   $core_ships Whether the Cacti tree ships the card library.
	 * @param string $tab        The report tab being rendered.
	 *
	 * @return list<string>
	 */
	$assets = static function (bool $core_ships, string $tab = 'dashboard'): array {
		alarmmanager_test_load('includes/web_view.php');
		$plugin = dirname(__DIR__, 3);
		$source = file_get_contents($plugin . '/alarmmanager.php');
		$start  = strpos($source, 'global $config;');
		$end    = strpos($source, 'alarmmanager_web_open($scope, $tab);');

		expect($start)->not->toBeFalse()->and($end)->toBeGreaterThan($start);

		$base  = sys_get_temp_dir() . '/alarmmanager-widgets-' . uniqid('', true);
		$gate  = $base . '/gate.php';
		$files = ['css/cards.css', 'css/card-widgets.css', 'js/cards.js'];

		mkdir($base . '/include/css', 0777, true);
		mkdir($base . '/include/js');
		file_put_contents($gate, '<?php ' . str_replace('__DIR__', var_export($plugin, true), substr($source, $start, $end - $start)));

		foreach ($core_ships ? $files : [] as $file) {
			file_put_contents($base . '/include/' . $file, '');
		}

		$config            = $GLOBALS['config'];
		$GLOBALS['config'] = ['base_path' => $base, 'url_path' => '/cacti/'] + $config;

		try {
			ob_start();

			include $gate;

			preg_match_all('~(?:href|src)="/cacti/plugins/alarmmanager/([^?"]+)\?v=\d+"~', (string) ob_get_clean(), $match);

			return $match[1];
		} finally {
			$GLOBALS['config'] = $config;
			array_map('unlink', array_merge([$gate], $core_ships ? array_map(static fn (string $file): string => $base . '/include/' . $file, $files) : []));
			array_map('rmdir', [$base . '/include/css', $base . '/include/js', $base . '/include', $base]);
		}
	};

	it('has the bundled card widget stylesheet matching the pinned copy of the core file', function (): void {
		$file = dirname(__DIR__, 3) . '/css/card-widgets.css';

		expect(is_file($file))->toBeTrue()
			->and(hash_file('sha256', $file))->toBe('f1b152e70086de7b31ea3e27b6f66b7a199d21d9d29fff38af0bd66d833e6301');
	});

	it('loads the bundled card library before the files that build on it when core does not ship it', function () use ($assets): void {
		expect($assets(false))->toBe(['css/cards.css', 'css/card-widgets.css', 'css/dashboard.css', 'css/modern.css', 'js/dashboard.js', 'js/cards.js', 'js/dashboard_cards.js']);
	});

	it('loads only the plugin files when core ships the card library', function () use ($assets): void {
		expect($assets(true))->toBe(['css/dashboard.css', 'css/modern.css', 'js/dashboard.js', 'js/dashboard_cards.js']);
	});

	it('loads the card scripts on the dashboard only', function () use ($assets): void {
		expect($assets(false, 'events'))->not->toContain('js/cards.js')->not->toContain('js/dashboard_cards.js');
	});
});
