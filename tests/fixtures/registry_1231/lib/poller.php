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
 | Stands in for lib/poller.php of Cacti 1.2.29 to 1.2.31: the registry    |
 | functions exist, but register_process() reports nothing and neither     |
 | cacti_process_registry_ensure_table() nor cacti_process_signalable()    |
 | is defined. Recording doubles for TaskLockLegacyCoreTest.               |
 +-------------------------------------------------------------------------+
*/

function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
	$GLOBALS['alarmmanager_task_test']['core_registered'][] = [$tasktype, $taskname, $taskid, $pid, $timeout];
}

function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
	$GLOBALS['alarmmanager_task_test']['unregistered'][] = [$tasktype, $taskname, $taskid, $pid];
}
