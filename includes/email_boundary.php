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
/**
 * Whether an attachment value names a file. Cacti's mailer attaches any value
 * that exists as a path, relative ones included, so a destination could mail
 * any file the poller can read; only attachment data is accepted.
 */
function alarmmanager_email_attachment_is_file(mixed $attachment): bool {
	$data = is_array($attachment) ? ($attachment['attachment'] ?? '') : $attachment;

	return is_string($data) && $data !== '' && !str_contains($data, "\0") && (str_starts_with($data, '/') || @file_exists($data));
}

/** Called inside the disposable Cacti child. Preserve the native mailer arguments. */
function alarmmanager_email_send(array $message): array {
	if (!function_exists('send_mail')) {
		return ['outcome' => 'failure', 'code' => 'cacti_mailer_unavailable'];
	}

	// Checked here, in the process and working directory that send_mail() resolves paths in.
	foreach ($message['attachments'] as $attachment) {
		if (alarmmanager_email_attachment_is_file($attachment)) {
			return ['outcome' => 'failure', 'code' => 'email_attachment_invalid'];
		}
	}
	$error = send_mail($message['to'], $message['from'], $message['subject'], $message['body'], $message['attachments'], ['X-AlarmManager-Idempotency-Key' => $message['idempotency']], $message['html']);

	return ['outcome' => $error === '' ? 'success' : 'retry', 'code' => $error === '' ? 'email_sent' : 'email_failed'];
}
