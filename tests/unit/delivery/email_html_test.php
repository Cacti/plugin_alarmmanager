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

describe('Email HTML and attachment handling', function (): void {
	$root = '';

	beforeEach(function () use (&$root): void {
		if (!is_executable('/usr/bin/setsid') || !function_exists('posix_getpgid')) {
			$this->markTestSkipped('Subprocess transports need /usr/bin/setsid and the posix extension.');
		}
		alarmmanager_test_load('includes/transports.php');
		alarmmanager_test_load('includes/mapping.php');
		$root = sys_get_temp_dir() . '/alarmmanager_mail_' . bin2hex(random_bytes(5));
		mkdir($root . '/plugins/alarmmanager/includes', 0700, true);
		// A stand-in for the mail child: record what the transport hands it and report success.
		file_put_contents($root . '/plugins/alarmmanager/includes/mail_child.php', '<?php file_put_contents(__DIR__ . "/../../../captured.json", stream_get_contents(STDIN)); echo json_encode(["outcome" => "success", "code" => "email_sent"]);');
	});

	afterEach(function () use (&$root): void {
		if ($root === '') {
			return;
		}

		foreach (['/captured.json', '/plugins/alarmmanager/includes/mail_child.php'] as $file) {
			if (is_file($root . $file)) {
				unlink($root . $file);
			}
		}
		@rmdir($root . '/plugins/alarmmanager/includes');
		@rmdir($root . '/plugins/alarmmanager');
		@rmdir($root . '/plugins');
		@rmdir($root);
		$root = '';
		unset($GLOBALS['alarmmanager_test_query_handler']);
	});

	/** @return array<string, mixed> The message the transport handed to the mail child. */
	$send = static function (bool $html) use (&$root): array {
		$before                         = $GLOBALS['config'];
		$event                          = alarmmanager_validate_event(json_decode(file_get_contents(__DIR__ . '/../../../examples/event.json'), true));
		$event['device']['description'] = '<img src=x onerror=1>';
		$definition                     = ['to' => [['email' => 'one@example.test', 'name' => 'One']], 'from' => [['email' => 'alarm@example.test', 'name' => 'Alarm']], 'html' => $html,
			'mapping'                              => ['default' => [['to' => 'subject', 'source' => 'device.description'], ['to' => 'body', 'template' => '<b>Device</b> {{device.description}}']]], 'attachments' => []];
		$GLOBALS['alarmmanager_test_query_handler'] = static fn () => [['definition' => json_encode($definition)]];
		$GLOBALS['config']['base_path']             = $root;

		try {
			$result = alarmmanager_email_transport($event, ['id' => 1, 'type' => 'email', 'timeout_seconds' => 5], str_repeat('6', 64));
		} finally {
			$GLOBALS['config'] = $before;
		}
		expect($result)->toBe(['outcome' => 'success', 'code' => 'email_sent']);

		return json_decode(file_get_contents($root . '/captured.json'), true);
	};

	it('encodes event values in the body only for HTML email', function () use ($send): void {
		$message = $send(true);
		expect($message['html'])->toBeTrue();
		expect($message['body'])->toBe('<b>Device</b> &lt;img src=x onerror=1&gt;');
		expect($message['subject'])->toBe('<img src=x onerror=1>');
	});

	it('leaves plain text email unchanged', function () use ($send): void {
		$message = $send(false);
		expect($message['html'])->toBeFalse();
		expect($message['body'])->toBe('<b>Device</b> <img src=x onerror=1>');
	});

	it('refuses attachments that name a file at every step', function () use (&$root): void {
		alarmmanager_test_load('includes/email_boundary.php');
		$directory = $root . '/cwd';
		mkdir($directory);
		file_put_contents($directory . '/secret.php', 'x');
		$cwd = (string) getcwd();
		chdir($directory);

		try {
			// Cacti's mailer would attach a relative path too, resolved in the child's working directory.
			expect(alarmmanager_email_attachment_is_file(['attachment' => 'secret.php']))->toBeTrue();
			expect(alarmmanager_email_attachment_is_file('/nonexistent/but/absolute'))->toBeTrue();
			// Cacti's send_mail() decodes base64 values before looking for a file.
			expect(alarmmanager_email_attachment_is_file(base64_encode('/etc/passwd')))->toBeTrue();
			expect(alarmmanager_email_attachment_is_file(['attachment' => base64_encode('secret.php')]))->toBeTrue();
			expect(alarmmanager_email_attachment_is_file(['attachment' => base64_encode('report text')]))->toBeFalse();
			expect(alarmmanager_email_attachment_is_file(['attachment' => base64_encode('/var/log/syslog: a pasted log line')]))->toBeFalse();
			expect(alarmmanager_email_attachment_is_file(''))->toBeFalse();
			expect(alarmmanager_email_attachment_is_file(['attachment' => 42]))->toBeFalse();
			expect(alarmmanager_email_attachment_is_file(['attachment' => 'fixture content']))->toBeFalse();
			expect(alarmmanager_email_attachment_is_file(['attachment' => "PNG\0data"]))->toBeFalse();

			if (!function_exists('send_mail')) {
				function send_mail(...$arguments) {
					$GLOBALS['alarmmanager_test_mailed'] = $arguments;

					return '';
				}
			}
			unset($GLOBALS['alarmmanager_test_mailed']);
			$message = ['to' => 'ops@example.test', 'from' => 'alarm@example.test', 'subject' => 's', 'body' => 'b', 'attachments' => [['attachment' => 'secret.php']], 'html' => false, 'idempotency' => 'i'];
			expect(alarmmanager_email_send($message))->toBe(['outcome' => 'failure', 'code' => 'email_attachment_invalid']);
			expect($GLOBALS)->not->toHaveKey('alarmmanager_test_mailed');

			$definition = ['to' => [['email' => 'one@example.test', 'name' => 'One']], 'from' => [['email' => 'alarm@example.test', 'name' => 'Alarm']], 'html' => false,
				'mapping'          => ['default' => [['to' => 'subject', 'template' => 's'], ['to' => 'body', 'template' => 'b']]], 'attachments' => [['attachment' => '/etc/hostname']]];

			expect(static fn () => alarmmanager_transport_configuration('email', $definition))->toThrow(InvalidArgumentException::class, 'invalid_attachment');

			$encodedDefinition = ['attachments' => [['attachment' => base64_encode('/etc/passwd')]]] + $definition;
			expect(static fn () => alarmmanager_transport_configuration('email', $encodedDefinition))->toThrow(InvalidArgumentException::class, 'invalid_attachment');

			// A relative name is resolved like Cacti's mailer would, from the working directory.
			$definition['attachments'] = [['attachment' => 'secret.php']];
			expect(static fn () => alarmmanager_transport_configuration('email', $definition))->toThrow(InvalidArgumentException::class, 'invalid_attachment');

			$definition['attachments'] = [['attachment' => 'fixture content', 'filename' => 'note.txt']];
			expect(alarmmanager_transport_configuration('email', $definition)['attachments'][0]['attachment'])->toBe('fixture content');
		} finally {
			chdir($cwd);
			unlink($directory . '/secret.php');
			rmdir($directory);
		}
	});
});
