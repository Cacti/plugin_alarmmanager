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
 | Pest configuration and shared test helpers for Alarm Manager.           |
 +-------------------------------------------------------------------------+
*/

if (class_exists(\Pest\Kernel::class, false)) {
	uses(AlarmManagerTestCase::class)->in('unit', 'integration');
	uses()->group('db')->in('integration');
}

if (!function_exists('alarmmanager_test_load')) {
	function alarmmanager_test_load(string $relative_file): void {
		AlarmManagerTestCase::alarmmanager_test_load($relative_file);
	}
}

if (!function_exists('alarmmanager_test_read_source')) {
	function alarmmanager_test_read_source(string $relative_file): string {
		return AlarmManagerTestCase::alarmmanager_test_read_source($relative_file);
	}
}

if (!function_exists('resetAlarmManagerTestState')) {
	function resetAlarmManagerTestState(): void {
		AlarmManagerTestCase::resetAlarmManagerTestState();
	}
}

if (!function_exists('requireAlarmManagerTestDb')) {
	function requireAlarmManagerTestDb(): void {
		AlarmManagerTestCase::requireAlarmManagerTestDb();
	}
}
