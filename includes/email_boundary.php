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
 * that exists as a path, relative ones included, and on newer cores decodes a
 * base64 value first, so a destination could mail any file the poller can
 * read; only attachment data is accepted.
 */
function alarmmanager_email_attachment_is_file(mixed $attachment): bool {
	$data = is_array($attachment) ? ($attachment['attachment'] ?? '') : $attachment;

	if (!is_string($data) || $data === '') {
		return false;
	}
	$candidates = [$data];

	// The same test as Cacti's is_base64_encoded(), without its re-encoding step, so it covers more.
	if (preg_match('/^[a-zA-Z0-9\/\r\n+]*={0,2}$/', $data) && ($decoded = base64_decode($data, true)) !== false) {
		$candidates[] = $decoded;
	}

	foreach ($candidates as $index => $candidate) {
		// A decoded value only matters to Cacti when it names an existing file, so text that begins with '/' stays data.
		if ($candidate !== '' && !str_contains($candidate, "\0") && (($index === 0 && str_starts_with($candidate, '/')) || @file_exists($candidate))) {
			return true;
		}
	}

	return false;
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
