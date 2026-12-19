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
 * include/css/card-widgets.css.  It is loaded only when the running core does
 * not ship the file.  The pinned hash is the core file as of
 * Cacti/cacti#9322 and Cacti/cacti#9323;
 * re-sync the file and update the hash together.
 */

describe('Card widgets sync', function (): void {
	/**
	 * Run the card-widgets.css gate from alarmmanager.php against a Cacti tree
	 * that does or does not ship include/css/card-widgets.css, and return what it
	 * prints.
	 *
	 * @param bool $core_ships Whether the Cacti tree ships the stylesheet.
	 *
	 * @return string The printed markup.
	 */
	$cardWidgetsGate = static function (bool $core_ships): string {
		$plugin = dirname(__DIR__, 3);
		$source = file_get_contents($plugin . '/alarmmanager.php');
		$start  = strpos($source, "if (!file_exists(\$config['base_path'] . '/include/css/card-widgets.css')) {");

		expect($start)->not->toBeFalse();

		$block = substr($source, $start, strpos($source, "\n}\n", $start) + 2 - $start);
		$base  = sys_get_temp_dir() . '/alarmmanager-widgets-' . uniqid('', true);
		$gate  = $base . '/gate.php';

		mkdir($base . '/include/css', 0777, true);
		file_put_contents($gate, '<?php ' . str_replace('__DIR__', var_export($plugin, true), $block));

		if ($core_ships) {
			file_put_contents($base . '/include/css/card-widgets.css', '');
		}

		$config = ['base_path' => $base, 'url_path' => '/cacti/'];

		try {
			ob_start();

			include $gate;

			return (string) ob_get_clean();
		} finally {
			if ($core_ships) {
				unlink($base . '/include/css/card-widgets.css');
			}

			unlink($gate);
			rmdir($base . '/include/css');
			rmdir($base . '/include');
			rmdir($base);
		}
	};

	it('has the bundled card widget stylesheet matching the pinned copy of the core file', function (): void {
		$file = dirname(__DIR__, 3) . '/css/card-widgets.css';

		expect(is_file($file))->toBeTrue()
			->and(hash_file('sha256', $file))->toBe('f1b152e70086de7b31ea3e27b6f66b7a199d21d9d29fff38af0bd66d833e6301');
	});

	it('links the bundled copy when core does not ship the stylesheet', function () use ($cardWidgetsGate): void {
		expect($cardWidgetsGate(false))->toContain('href="/cacti/plugins/alarmmanager/css/card-widgets.css?v=');
	});

	it('does not link the bundled copy when core ships the stylesheet', function () use ($cardWidgetsGate): void {
		expect($cardWidgetsGate(true))->toBe('');
	});
});
