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
 | Stands in for lib/poller.php without cacti_process_registry_ensure_     |
 | table(): Cacti 1.2.29 to 1.2.31, or 1.3.0 with its host-aware registry. |
 | register_process() is recorded as a write and wins when the insert     |
 | would; unregister_process(), which matches a holder by pid alone, must  |
 | not be used.                                                            |
 +-------------------------------------------------------------------------+
*/

function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
	$GLOBALS['alarmmanager_task_test']['writes'][] = ['register_process', [$tasktype, $taskname, $taskid, $pid, $timeout]];

	return $GLOBALS['alarmmanager_task_test']['inserted'] > 0;
}

function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
	throw new LogicException('unregister_process() used');
}
