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
 | Static-analysis bootstrap. Loads the supported Cacti installation's     |
 | core definitions so PHPStan sees real helper signatures instead of      |
 | hand-written stubs, mirroring Cacti develop's own .phpstan.neon         |
 | bootstrapFiles list. The Cacti root is resolved from CACTI_PATH or from |
 | the standard plugins/<dir> layout when this repository is checked out   |
 | inside a Cacti installation.                                            |
 +-------------------------------------------------------------------------+
*/

define('PHP_TESTING', true);

// PHP_TESTING alone no longer arms the DB short-circuit in include/global.php;
// the CACTI_TEST_BOOTSTRAP env var must also be set.
putenv('CACTI_TEST_BOOTSTRAP=1');
$_ENV['CACTI_TEST_BOOTSTRAP'] = '1';

$candidate_roots = [];

if (getenv('CACTI_PATH') !== false) {
	$candidate_roots[] = rtrim((string) getenv('CACTI_PATH'), '/');
}

// tests/Helpers -> plugin root (2 levels) -> plugins -> cacti root (4 levels)
$candidate_roots[] = dirname(__DIR__, 4);

$cacti_root = null;

foreach ($candidate_roots as $candidate_root) {
	if (is_file($candidate_root . '/include/global.php') && is_file($candidate_root . '/include/vendor/autoload.php')) {
		$cacti_root = $candidate_root;

		break;
	}
}

if ($cacti_root === null) {
	throw new RuntimeException('PHPStan bootstrap: no Cacti installation found; set CACTI_PATH to a Cacti checkout with a Composer vendor tree.');
}

require_once $cacti_root . '/include/vendor/autoload.php';
require_once $cacti_root . '/include/config.php.dist';
require_once $cacti_root . '/include/global_constants.php';
require_once $cacti_root . '/lib/functions.php';
require_once $cacti_root . '/include/global.php';
require_once $cacti_root . '/include/global_languages.php';
require_once $cacti_root . '/include/global_arrays.php';
require_once $cacti_root . '/include/global_form.php';
require_once $cacti_root . '/include/global_settings.php';

// Intropage's panel registration API is optional at runtime and is not part of
// Cacti core; declare the signatures the plugin calls behind function_exists().
if (!defined('PANEL_SYSTEM')) {
	define('PANEL_SYSTEM', 0);
}

if (!function_exists('intropage_register_panel')) {
	/**
	 * @param array<string, mixed> $panel
	 *
	 * @return true|list<string>
	 */
	function intropage_register_panel(array $panel): bool|array {
		return true;
	}

	/** @return list<array<string, mixed>> */
	function intropage_get_panel_registrations(string $plugin = ''): array {
		return [];
	}

	function intropage_unregister_panel(string $panel_id): bool {
		return true;
	}

	function intropage_unregister_plugin_panels(string $plugin): int {
		return 0;
	}

	function get_panel_lines_count(string $height, int $user_id): int {
		return 5;
	}

	/** @param array<string, mixed> $panel */
	function save_panel_result(array $panel, int $user_id = 0): void {
	}
}
