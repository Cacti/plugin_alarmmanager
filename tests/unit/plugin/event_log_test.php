<?php
// SPDX-License-Identifier: GPL-2.0-or-later

describe('Event log', function (): void {
	$sampleEvent = static fn (): array => [
		'occurred_at'  => '2026-10-27 03:00:00',
		'event_id'     => 42,
		'source'       => 'poller',
		'transition'   => 'raised',
		'severity'     => 'critical',
		'episode_id'   => 'ep-1',
		'alarm_key'    => 'disk',
		'resource_id'  => 'sda1',
		'collector_id' => 1,
		'summary'      => 'disk /var 92%',
		'device'       => ['id' => 7, 'hostname' => 'core01', 'description' => 'Core switch', 'location' => 'Rack 7']
	];

	/** @return callable(string, array<mixed>=): array<int, array<string, string>> */
	$withEventLog = static fn (array $event_log): callable => static fn ($sql, $params = []) => str_contains($sql, 'configuration_history')
		? [['definition' => json_encode(['event_log' => $event_log])]] : [];

	it('maps fixed fields and fills missing ones with null', function () use ($sampleEvent): void {
		alarmmanager_test_load('includes/eventlog.php');
		$record = alarmmanager_event_log_record($sampleEvent());
		expect($record['occurred_at'])->toBe('2026-10-27 03:00:00');
		expect($record['event_id'])->toBe(42);
		expect($record['transition'])->toBe('raised');
		expect($record['severity'])->toBe('critical');
		expect($record['episode_id'])->toBe('ep-1');
		expect($record['alarm_key'])->toBe('disk');
		expect($record['device'])->toBe(['id' => 7, 'hostname' => 'core01', 'description' => 'Core switch', 'location' => 'Rack 7']);
		expect($record['logged_at'])->toMatch('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D');
		expect(alarmmanager_event_log_record([]))->toBe([
			'logged_at'    => $record['logged_at'],
			'occurred_at'  => null,
			'event_id'     => null,
			'source'       => null,
			'transition'   => null,
			'severity'     => null,
			'episode_id'   => null,
			'alarm_key'    => null,
			'resource_id'  => null,
			'collector_id' => null,
			'summary'      => null,
			'device'       => ['id' => null, 'hostname' => null, 'description' => null, 'location' => null]
		]);
	});

	it('validates paths by rejecting unsafe targets and accepting a good one', function (): void {
		alarmmanager_test_load('includes/eventlog.php');

		foreach (['relative/events.jsonl', '/nonexistent-am-test-root-xyz/events.jsonl'] as $bad) {
			expect(static function () use ($bad): void {
				alarmmanager_event_log_path_validate($bad);
			})->toThrow(RuntimeException::class, 'invalid_event_log_path');
		}
		$plugin_root = dirname(__DIR__, 3);

		expect(static function () use ($plugin_root): void {
			alarmmanager_event_log_path_validate($plugin_root . '/includes/should-not-be-writable.jsonl');
		})->toThrow(RuntimeException::class, 'invalid_event_log_path');

		$directory = sys_get_temp_dir() . '/am-eventlog-test-' . bin2hex(random_bytes(8));
		mkdir($directory);

		try {
			$real = $directory . '/real.jsonl';
			file_put_contents($real, '');
			$link = $directory . '/link.jsonl';
			symlink($real, $link);

			expect(static function () use ($link): void {
				alarmmanager_event_log_path_validate($link);
			})->toThrow(RuntimeException::class, 'invalid_event_log_path');

			// A trailing separator makes is_link() follow a symlink-to-file, so it must be rejected.
			$linkdir = $directory . '/linkdir';
			symlink($real, $linkdir);

			foreach ([$linkdir . '/', $directory . '/'] as $trailing) {
				expect(static function () use ($trailing): void {
					alarmmanager_event_log_path_validate($trailing);
				})->toThrow(RuntimeException::class, 'invalid_event_log_path');
			}

			// An existing non-regular target (here a directory) would block or corrupt an append.
			mkdir($directory . '/nested');

			expect(static function () use ($directory): void {
				alarmmanager_event_log_path_validate($directory . '/nested');
			})->toThrow(RuntimeException::class, 'invalid_event_log_path');

			// The forbidden Cacti root is the running base_path, not the plugin's ancestors.
			$before_base                    = $GLOBALS['config']['base_path'] ?? null;
			$GLOBALS['config']['base_path'] = $directory;

			try {
				expect(static function () use ($directory): void {
					alarmmanager_event_log_path_validate($directory . '/inside-web-root.jsonl');
				})->toThrow(RuntimeException::class, 'invalid_event_log_path');
			} finally {
				$GLOBALS['config']['base_path'] = $before_base;
			}
			expect(alarmmanager_event_log_path_validate($directory . '/events.jsonl'))->toBe($directory . '/events.jsonl');
		} finally {
			foreach (glob($directory . '/*') ?: [] as $entry) {
				if (is_dir($entry) && !is_link($entry)) {
					rmdir($entry);
				} else {
					unlink($entry);
				}
			}
			rmdir($directory);
		}
	});

	it('writes nothing when disabled', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => false, 'target' => 'cacti_log']);
		alarmmanager_event_log_write($sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'])->toBe([]);
	});

	it('writes one tagged JSON line to cacti_log', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_log_modules']   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'cacti_log']);
		alarmmanager_event_log_write($sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'])->toHaveCount(1);
		expect($GLOBALS['alarmmanager_test_log_modules'][0])->toBe('ALARMMANAGER-EVENT');
		$decoded = json_decode($GLOBALS['alarmmanager_test_log'][0], true, 16, JSON_THROW_ON_ERROR);
		expect($decoded['alarm_key'])->toBe('disk');
	});

	it('appends JSON lines to a file target and rotates past the size limit', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/eventlog.php');
		$directory = sys_get_temp_dir() . '/am-eventlog-test-' . bin2hex(random_bytes(8));
		mkdir($directory);
		$path = $directory . '/events.jsonl';

		try {
			$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'file', 'path' => $path, 'max_bytes' => 1048576]);
			alarmmanager_event_log_write($sampleEvent());
			alarmmanager_event_log_write($sampleEvent());
			$lines = array_filter(explode("\n", (string) file_get_contents($path)));
			expect($lines)->toHaveCount(2);

			foreach ($lines as $line) {
				expect(json_decode($line, true, 16, JSON_THROW_ON_ERROR)['alarm_key'])->toBe('disk');
			}
			expect(file_exists($path . '.1'))->toBeFalse();

			// A limit smaller than one line forces every write to rotate the previous content out.
			$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'file', 'path' => $path, 'max_bytes' => 10]);
			alarmmanager_event_log_write($sampleEvent());
			expect($path . '.1')->toBeFile();
			expect(array_filter(explode("\n", (string) file_get_contents($path))))->toHaveCount(1);
		} finally {
			array_map('unlink', glob($directory . '/*'));
			rmdir($directory);
		}
	});

	it('swallows write failures and never stops alarm processing', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_log_modules']   = [];
		$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'file', 'path' => '/nonexistent-am-test-root-xyz/events.jsonl', 'max_bytes' => 1048576]);
		alarmmanager_event_log_write($sampleEvent());
		expect($GLOBALS['alarmmanager_test_log_modules'])->toBe(['Alarm Manager']);
		expect($GLOBALS['alarmmanager_test_log'][0])->toContain('Event log write skipped');
	});

	it('swallows non-string paths the same way as unsafe ones', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'file', 'path' => null, 'max_bytes' => 1048576]);
		alarmmanager_event_log_write($sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'][0])->toContain('event_log_path_unset');
	});

	it('rejects an existing non-regular target before opening', function () use ($sampleEvent, $withEventLog): void {
		if (!file_exists('/dev/full')) {
			$this->markTestSkipped('/dev/full is required to exercise a non-regular target.');
		}
		alarmmanager_test_load('includes/eventlog.php');
		$GLOBALS['alarmmanager_test_log']           = [];
		// /dev/full is a character device: a valid path that is not a regular file. Opening it
		// for append could block or discard data, so validation must reject it up front rather
		// than letting the writer touch it while holding the event-log lock.
		$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'file', 'path' => '/dev/full', 'max_bytes' => 1048576]);
		alarmmanager_event_log_write($sampleEvent());
		expect($GLOBALS['alarmmanager_test_log'][0])->toContain('invalid_event_log_path');
	});

	it('raises write failed on a short write at the primitive', function (): void {
		alarmmanager_test_load('includes/eventlog.php');

		if (!in_array('amshortwrite', stream_get_wrappers(), true)) {
			stream_wrapper_register('amshortwrite', AlarmManagerShortWriteStream::class);
		}

		// The stream reports one byte short on every write without raising a warning, so the
		// write primitive must detect the partial write and raise event_log_write_failed.
		try {
			expect(static function (): void {
				alarmmanager_event_log_append('amshortwrite://log', 'one line', 1048576);
			})->toThrow(RuntimeException::class, 'event_log_write_failed');
		} finally {
			stream_wrapper_unregister('amshortwrite');
		}
	});

	it('reports rotation failure and skips the append', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/eventlog.php');
		$directory = sys_get_temp_dir() . '/am-eventlog-rotate-' . bin2hex(random_bytes(8));
		mkdir($directory);

		try {
			$path = $directory . '/events.jsonl';
			file_put_contents($path, str_repeat('x', 4096));
			// An unreplaceable backup (a non-empty directory where path.1 would go) makes rename()
			// fail, so rotation must raise rather than keep appending past the size limit.
			mkdir($path . '.1');
			file_put_contents($path . '.1/blocker', 'x');
			$GLOBALS['alarmmanager_test_log']           = [];
			$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'file', 'path' => $path, 'max_bytes' => 1024]);
			alarmmanager_event_log_write($sampleEvent());
			expect($GLOBALS['alarmmanager_test_log'][0])->toContain('event_log_rotate_failed');
			expect(filesize($path))->toBe(4096);
		} finally {
			if (is_file($path . '.1/blocker')) {
				unlink($path . '.1/blocker');
			}

			if (is_dir($path . '.1')) {
				rmdir($path . '.1');
			}

			foreach (glob($directory . '/*') ?: [] as $entry) {
				if (is_dir($entry) && !is_link($entry)) {
					rmdir($entry);
				} else {
					unlink($entry);
				}
			}
			rmdir($directory);
		}
	});

	it('logs every event in route_event regardless of disposition or rule match', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/processor.php');
		$GLOBALS['alarmmanager_test_log']             = [];
		$GLOBALS['alarmmanager_test_log_modules']     = [];
		$GLOBALS['alarmmanager_test_execute_handler'] = static fn ($sql, $params = []): bool => true;
		$GLOBALS['alarmmanager_test_query_handler']   = $withEventLog(['enabled' => true, 'target' => 'cacti_log']);
		// Archived/historical events return immediately after this call, so this also
		// confirms logging happens independently of rule matching and routing disposition.
		alarmmanager_route_event(['id' => 1, 'mode' => 'historical_only'], $sampleEvent(), [], 'applied');
		alarmmanager_route_event(['id' => 2, 'mode' => 'observe'], $sampleEvent(), [], 'ignored_episode');
		expect($GLOBALS['alarmmanager_test_log_modules'])->toContain('ALARMMANAGER-EVENT');
	});

	it('validates event_log configuration with file and cacti_log targets', function (): void {
		alarmmanager_test_load('includes/routing.php');
		expect(alarmmanager_configuration(['version' => 1])['event_log'])
			->toBe(['enabled' => false, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800]);
		expect(alarmmanager_configuration(['version' => 1, 'event_log' => ['enabled' => true, 'target' => 'cacti_log']])['event_log'])
			->toBe(['enabled' => true, 'target' => 'cacti_log', 'path' => null, 'max_bytes' => 52428800]);
		expect(alarmmanager_configuration(['version' => 1, 'event_log' => ['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 10485760]])['event_log'])
			->toBe(['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 10485760]);

		foreach ([['target' => 'file'], ['target' => 'file', 'path' => 'relative.jsonl'], ['target' => 'file', 'path' => " /var/log/x\n.jsonl"]] as $bad) {
			expect(static function () use ($bad): void {
				alarmmanager_configuration(['version' => 1, 'event_log' => $bad]);
			})->toThrow(InvalidArgumentException::class, 'invalid_event_log_path');
		}

		foreach (['not-an-array', ['target' => 'syslog']] as $bad) {
			expect(static function () use ($bad): void {
				alarmmanager_configuration(['version' => 1, 'event_log' => $bad]);
			})->toThrow(InvalidArgumentException::class, 'invalid_event_log');
		}

		expect(static function (): void {
			alarmmanager_configuration(['version' => 1, 'event_log' => ['max_bytes' => 999]]);
		})->toThrow(InvalidArgumentException::class);
	});

	it('preserves event_log configuration across a JSON round trip', function (): void {
		alarmmanager_test_load('includes/routing.php');
		$configured = alarmmanager_configuration(['version' => 1, 'event_log' => ['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 2097152]]);
		$stored     = json_decode(json_encode($configured, JSON_THROW_ON_ERROR), true);
		expect(alarmmanager_configuration($stored)['event_log'])->toBe($configured['event_log']);
	});

	it('saves event_log settings into configuration history via admin action', function (): void {
		alarmmanager_test_load('includes/admin.php');
		$before = [$_SESSION ?? [], $_SERVER['REQUEST_METHOD'] ?? null, $GLOBALS['alarmmanager_test_config_options'] ?? [], $GLOBALS['alarmmanager_test_allowed_realms'] ?? []];

		try {
			$_SESSION['sess_user_id']                     = 1;
			$_SERVER['REQUEST_METHOD']                    = 'POST';
			$GLOBALS['alarmmanager_test_config_options']  = ['auth_method' => 1];
			$GLOBALS['alarmmanager_test_allowed_realms']  = [1, 101];
			$GLOBALS['alarmmanager_test_csrf_valid']      = true;
			$writes                                       = [];
			$GLOBALS['alarmmanager_test_execute_handler'] = static function ($sql, $params) use (&$writes) {
				$writes[] = [$sql, $params];

				return true;
			};
			$GLOBALS['alarmmanager_test_cell_handler']  = static fn ($sql) => str_contains($sql, 'config_revision') ? 2 : 0;
			$GLOBALS['alarmmanager_test_query_handler'] = static function ($sql) {
				if (str_contains($sql, 'plugin_realms')) {
					return [['id' => 1]];
				}

				if (str_contains($sql, 'plugin_alarmmanager_schema') && !str_contains($sql, 'configuration_history')) {
					return [['config_revision' => 1]];
				}

				if (str_contains($sql, 'configuration_history')) {
					return [['definition' => json_encode(['version' => 1, 'endpoints' => [], 'rules' => []])]];
				}

				return [];
			};
			expect(alarmmanager_admin_action(['action' => 'event_log_save', 'revision' => 1,
				'event_log_enabled'                       => 'yes', 'event_log_target' => 'file', 'event_log_path' => '/var/log/alarmmanager/events.jsonl', 'event_log_max_mb' => '25']))->toBe('Configuration saved.');
			$history = array_values(array_filter($writes, static fn ($write): bool => str_contains($write[0], 'configuration_history')));
			expect($history)->not->toBeEmpty();
			$saved = json_decode(end($history)[1][1], true, 16, JSON_THROW_ON_ERROR);
			expect($saved['event_log'])->toBe(['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 26214400]);
		} finally {
			[$_SESSION, $_SERVER['REQUEST_METHOD'], $GLOBALS['alarmmanager_test_config_options'], $GLOBALS['alarmmanager_test_allowed_realms']] = $before;
			unset($GLOBALS['alarmmanager_test_csrf_valid']);
		}
	});

	it('renders an event_log form on the configuration page with file-only fields grouped', function (): void {
		alarmmanager_test_load('includes/admin_view.php');

		if (!function_exists('csrf_get_tokens')) {
			function csrf_get_tokens() {
				return 'unit-test';
			}
		}
		ob_start();

		try {
			alarmmanager_admin_markup(['revision' => 1, 'configuration' => ['version' => 1, 'endpoints' => [], 'rules' => [],
				'event_log'                                                              => ['enabled' => true, 'target' => 'file', 'path' => '/var/log/alarmmanager/events.jsonl', 'max_bytes' => 10485760]]], 'configuration');
			$html = ob_get_contents();
		} finally {
			ob_end_clean();
		}
		$document = new DOMDocument();
		$document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
		$xpath = new DOMXPath($document);
		expect($xpath->query('//form[input[@name="action" and @value="event_log_save"]]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//input[@name="event_log_enabled" and @checked]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//select[@name="event_log_target"]/option[@value="file" and @selected]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//*[@data-event-log-targets="file"]//input[@name="event_log_path" and @value="/var/log/alarmmanager/events.jsonl"]')->length)->toBe(1);
		expect($xpath->query('//form[input[@value="event_log_save"]]//*[@data-event-log-targets="file"]//input[@name="event_log_max_mb" and @value="10"]')->length)->toBe(1);
	});

	it('throws RuntimeException when append open fails', function (): void {
		alarmmanager_test_load('includes/eventlog.php');
		// A directory at the log's name: its lock can be created, the log cannot be opened for append.
		$directory = sys_get_temp_dir() . '/am-open-fail-' . bin2hex(random_bytes(4));
		mkdir($directory . '/events.jsonl', 0700, true);

		try {
			expect(static function () use ($directory): void {
				alarmmanager_event_log_append($directory . '/events.jsonl', '{"ok":true}', 1024);
			})->toThrow(RuntimeException::class, 'event_log_open_failed');
		} finally {
			unlink($directory . '/events.jsonl.lock');
			rmdir($directory . '/events.jsonl');
			rmdir($directory);
		}
	});

	it('refuses a handle that is not the file at the path', function (): void {
		alarmmanager_test_load('includes/eventlog.php');

		if (!in_array('amswapped', stream_get_wrappers(), true)) {
			stream_wrapper_register('amswapped', AlarmManagerSwappedStream::class);
		}

		try {
			expect(static function (): void {
				alarmmanager_event_log_append('amswapped://log', 'one line', 1048576);
			})->toThrow(RuntimeException::class, 'event_log_open_failed');
		} finally {
			stream_wrapper_unregister('amswapped');
		}
	});

	it('rejects filenames a server would execute', function (): void {
		alarmmanager_test_load('includes/eventlog.php');

		foreach (['events.php', 'events.PHTML', 'events.phar', '.htaccess', '.user.ini'] as $name) {
			expect(static function () use ($name): void {
				alarmmanager_event_log_path_validate(sys_get_temp_dir() . '/' . $name);
			})->toThrow(RuntimeException::class, 'invalid_event_log_path');
		}
	});

	it('hex-escapes markup from event text in file lines', function () use ($sampleEvent, $withEventLog): void {
		alarmmanager_test_load('includes/eventlog.php');
		$directory = sys_get_temp_dir() . '/am-eventlog-tag-' . bin2hex(random_bytes(8));
		mkdir($directory);
		$path             = $directory . '/events.jsonl';
		$event            = $sampleEvent();
		$summary          = '<?php system($_GET["c"]); ?> & <script>';
		$event['summary'] = $summary;

		try {
			$GLOBALS['alarmmanager_test_query_handler'] = $withEventLog(['enabled' => true, 'target' => 'file', 'path' => $path, 'max_bytes' => 1048576]);
			alarmmanager_event_log_write($event);
			$line = (string) file_get_contents($path);

			expect($line)->not->toContain('<');
			expect($line)->not->toContain('&');
			expect(json_decode($line, true, 16, JSON_THROW_ON_ERROR)['summary'])->toBe($summary);
		} finally {
			array_map('unlink', glob($directory . '/*'));
			rmdir($directory);
		}
	});

	it('verifies that the opened handle is still the regular file at the path', function (): void {
		alarmmanager_test_load('includes/eventlog.php');
		$directory = sys_get_temp_dir() . '/am-eventlog-swap-' . bin2hex(random_bytes(8));
		mkdir($directory);
		$path  = $directory . '/events.jsonl';
		$other = $directory . '/elsewhere';
		touch($path);
		touch($other);
		$handle = fopen($path, 'ab');

		try {
			expect(alarmmanager_event_log_opened_is_path($handle, $path))->toBeTrue();

			// A link put in place of the checked name after the open is refused.
			unlink($path);
			symlink($other, $path);
			expect(alarmmanager_event_log_opened_is_path($handle, $path))->toBeFalse();
		} finally {
			fclose($handle);
			array_map('unlink', glob($directory . '/*'));
			rmdir($directory);
		}
	});

	it('shares one lock beside the log across writers and refuses links', function (): void {
		alarmmanager_test_load('includes/eventlog.php');
		$directory = sys_get_temp_dir() . '/am-eventlog-lock-' . bin2hex(random_bytes(8));
		mkdir($directory);
		$path = $directory . '/events.jsonl';

		try {
			// Writers under any account that can write the log share this lock.
			alarmmanager_event_log_append($path, 'first', 1048576);
			expect($path . '.lock')->toBeFile();
			expect(fileperms($path . '.lock') & 0777)->toBe(0660);

			// A FIFO at the lock's name is refused at once instead of blocking the writer.
			unlink($path . '.lock');
			posix_mkfifo($path . '.lock', 0600);

			expect(static function () use ($path): void {
				alarmmanager_event_log_append($path, 'fifo', 1048576);
			})->toThrow(RuntimeException::class, 'event_log_lock_failed');

			// A link planted at the lock's name is refused and creates nothing where it points.
			unlink($path . '.lock');
			symlink($directory . '/elsewhere', $path . '.lock');

			expect(static function () use ($path): void {
				alarmmanager_event_log_append($path, 'second', 1048576);
			})->toThrow(RuntimeException::class, 'event_log_lock_failed');
			expect(file_exists($directory . '/elsewhere'))->toBeFalse();

			// A link to an existing file is opened read-only, then refused by the inode check.
			touch($directory . '/elsewhere');

			expect(static function () use ($path): void {
				alarmmanager_event_log_append($path, 'third', 1048576);
			})->toThrow(RuntimeException::class, 'event_log_lock_failed');
			expect(file_get_contents($path))->toBe("first\n");
			expect(filesize($directory . '/elsewhere'))->toBe(0);
		} finally {
			foreach ([$path, $path . '.lock', $directory . '/elsewhere'] as $file) {
				if (is_file($file) || is_link($file)) {
					unlink($file);
				}
			}
			rmdir($directory);
		}
	});
});

/** Test double: a writable stream that always reports one byte short, with no warning. */
final class AlarmManagerShortWriteStream {
	/** @var resource */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
		return true;
	}

	public function stream_write(string $data): int {
		return max(0, strlen($data) - 1);
	}

	public function stream_lock(int $operation): bool {
		return true;
	}

	public function stream_eof(): bool {
		return true;
	}

	public function stream_close(): void {
	}

	/** @return array<int|string, int> */
	public function url_stat(string $path, int $flags): array {
		return ['mode' => 0100644, 'size' => 0, 'dev' => 1, 'ino' => 1];
	}

	/** @return array<int|string, int> */
	public function stream_stat(): array {
		return ['mode' => 0100644, 'size' => 0, 'dev' => 1, 'ino' => 1];
	}
}

/** Test double: the opened stream is a different file (inode) from the one the path now names. */
final class AlarmManagerSwappedStream {
	/** @var resource */
	public $context;

	public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
		return true;
	}

	public function stream_write(string $data): int {
		return strlen($data);
	}

	public function stream_lock(int $operation): bool {
		return true;
	}

	public function stream_eof(): bool {
		return true;
	}

	public function stream_close(): void {
	}

	/** @return array<int|string, int> The lock file keeps its identity; only the log was swapped. */
	public function url_stat(string $path, int $flags): array {
		return ['mode' => 0100644, 'size' => 0, 'dev' => 1, 'ino' => str_ends_with($path, '.lock') ? 1 : 2];
	}

	/** @return array<int|string, int> */
	public function stream_stat(): array {
		return ['mode' => 0100644, 'size' => 0, 'dev' => 1, 'ino' => 1];
	}
}
