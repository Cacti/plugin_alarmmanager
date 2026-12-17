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

use PHPUnit\Framework\Attributes\Group;

#[Group('db')]
final class RemoteTest extends AlarmManagerTestCase {
	private array $connections = [];

	/**
	 * Device commit, sync export/receive, handoff and history reconciliation across three node databases.
	 */
	public function testRemoteDevicePipelineAcrossCollectors(): void {
		self::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Set ALARMMANAGER_TEST_ALLOW_CREATE=1 and a dedicated test-server DSN to run the remote lane.');
		}

		require_once dirname(__DIR__, 2) . '/setup.php';
		require_once dirname(__DIR__, 2) . '/includes/remote.php';
		require_once dirname(__DIR__, 2) . '/includes/queue.php';
		require_once dirname(__DIR__, 2) . '/includes/processor.php';
		require_once dirname(__DIR__, 2) . '/includes/delivery.php';
		$databases                       = [];
		$this->connections               = [];
		$GLOBALS['config']               = ['poller_id' => 1];
		$server                          = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $server;

		try {
			foreach ([1, 2, 3] as $poller) {
				$database           = 'alarmmanager_test_' . bin2hex(random_bytes(6));
				$databases[$poller] = $database;
				$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
				$this->connections[$poller] = alarmmanager_test_connect();
				$this->connections[$poller]->exec("USE `$database`");
				$this->ruse($poller);
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings_user (user_id INT, name VARCHAR(255), value TEXT, PRIMARY KEY (user_id,name)) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE plugin_config (directory VARCHAR(64) PRIMARY KEY,version VARCHAR(32),status INT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO plugin_config VALUES ('alarmmanager','0.7.0',1)");
				$GLOBALS['alarmmanager_test_db']->exec("CREATE TABLE host (id INT PRIMARY KEY,poller_id INT,deleted VARCHAR(2) DEFAULT '',status INT,status_event_count INT DEFAULT 0,status_fail_date DATETIME NULL,status_rec_date DATETIME NULL) ENGINE=InnoDB");
				$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO host (id,poller_id,status) VALUES (42,$poller,3)");

				require_once __DIR__ . '/../fixtures/device_metadata_schema.php';
				alarmmanager_test_device_metadata_schema($GLOBALS['alarmmanager_test_db']);
				$this->assertTrue(plugin_alarmmanager_install(), 'node install');
				$this->assertTrue(plugin_alarmmanager_install(), 'node repeat setup');
				$this->assertTrue(plugin_alarmmanager_upgrade(), 'node upgrade');
				$ids[$poller]  = alarmmanager_node_uuid();
				$keys[$poller] = alarmmanager_secret_key();
			}
			$this->assertSame(3, count(array_unique($ids)), 'independent durable node identities');
			$this->assertNotSame($keys[2], $keys[1], 'remote setup key independent');
			$this->ruse(1);
			$routes = json_decode(file_get_contents(__DIR__ . '/../fixtures/routing-delivery.json'), true);

			foreach ($routes['endpoints'] as &$endpoint) {
				$endpoint['transport']['credential'] = true;
				$endpoint['transport']['ca_bundle']  = null;
			}unset($endpoint);
			alarmmanager_apply_configuration($routes);
			alarmmanager_save_credential(1, ['headers' => ['Authorization' => 'Bearer remote-fixture']]);
			alarmmanager_save_credential(2, ['headers' => ['X-API-Key' => 'remote-fixture']]);
			$grant = alarmmanager_device_grant_validate($this->rgrant(2));
			alarmmanager_transaction(static function () use ($grant): void {alarmmanager_install_device_grant($grant); });
			$bundle = alarmmanager_remote_export_configuration(2, [1, 2]);
			$this->assertSame(2, count($bundle['credentials']), 'selected credentials exported');
			$this->ruse(2);
			alarmmanager_remote_provision($bundle);
			$this->assertTrue(alarmmanager_secret_key() === $keys[2], 'provision preserves local setup key');
			$this->assertTrue(alarmmanager_load_credential(1)['headers']['Authorization'] === 'Bearer remote-fixture', 'remote credentials usable');
			$bad                                                         = $bundle;
			$bad['credentials'][0]['record']['headers']['Authorization'] = "invalid\r\nheader";
			$revision                                                    = (int)db_fetch_cell_prepared('SELECT config_revision FROM plugin_alarmmanager_schema');
			$this->rreject(fn () => alarmmanager_remote_provision($bad), 'invalid provisioning rejected');
			$this->assertSame($revision, (int)db_fetch_cell_prepared('SELECT config_revision FROM plugin_alarmmanager_schema'), 'invalid provisioning no partial config change');
			alarmmanager_remote_provision($bundle);
			$this->assertTrue(alarmmanager_node_uuid() === $ids[2], 'provision preserves node identity');
			$fail = time() - 30;
			$down = $this->rhost('raised', $fail);
			$this->assertTrue(alarmmanager_device_core_commit($down, 3, $this->rwrite($down)), 'confirmed down atomic commit');
			$this->assertSame(1, (int) db_fetch_cell_prepared('SELECT status_rec_date IS NULL FROM host WHERE id = 42'), 'No recovery time on the first down transition');
			$this->assertSame(1, (int)db_fetch_cell_prepared('SELECT status FROM host WHERE id=42'), 'host status persisted');
			$this->assertSame(1, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events'), 'one device event');
			$decision = alarmmanager_device_thold_decision($down, 'raised');
			$this->assertTrue($decision['owned'], 'core/thold duplicate notification fenced');
			$this->assertFalse(alarmmanager_device_core_commit($down, 3, $this->rwrite($down)), 'stale concurrent transition rejected');
			$this->assertSame(1, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events'), 'stale no second event');
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE plugin_alarmmanager_jobs TO jobs_unavailable');
			$up = $this->rhost('recovered', $fail, time());
			$this->assertFalse(alarmmanager_device_core_commit($up, 1, $this->rwrite($up)), 'queue failure rejects status transition');
			$this->assertSame(1, (int)db_fetch_cell_prepared('SELECT status FROM host WHERE id=42'), 'status rolls back with event');
			$GLOBALS['alarmmanager_test_db']->exec('RENAME TABLE jobs_unavailable TO plugin_alarmmanager_jobs');
			$this->connections[1]->exec('UPDATE plugin_config SET status=4'); // Main disabled/unreachable is irrelevant to the local collector pipeline.

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			$sent                                       = [];
			$GLOBALS['alarmmanager_transport_handlers'] = ['restapi'=> static function ($event,$endpoint,$key) use (&$sent) {
				alarmmanager_load_credential((int)$endpoint['id']);
				$sent[] = $endpoint['id'] . ':' . $key;

				return ['outcome'=>'success', 'code'=>'fixture_sent', 'external_reference' => ['id' => 'CASE-' . $endpoint['id'], 'url' => 'https://tickets.example.invalid/case']];
			}, 'webhook'=>static function ($event,$endpoint,$key) use (&$sent) {
				alarmmanager_load_credential((int)$endpoint['id']);
				$sent[] = $endpoint['id'] . ':' . $key;

				return ['outcome'=>'success', 'code'=>'fixture_sent', 'external_reference' => ['id' => 'CASE-' . $endpoint['id'], 'url' => 'https://tickets.example.invalid/case']];
			}];

			while ($claim = alarmmanager_claim_delivery(['restapi', 'webhook'])) {
				alarmmanager_run_delivery($claim);
			}
			$this->assertSame(2, count($sent), 'disconnected local fanout delivered');
			$this->assertSame(2, (int)db_fetch_cell_prepared("SELECT COUNT(*) FROM plugin_alarmmanager_deliveries WHERE status='completed'"), 'remote outcomes durable');
			$remoteEvents = (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_events');
			$this->ruse(1);
			$GLOBALS['alarmmanager_test_db']->exec('UPDATE plugin_config SET status=1');
			$this->ruse(2);
			$body = alarmmanager_sync_export(100);
			$this->assertTrue(is_string($body), 'remote batch created');
			$this->assertTrue(alarmmanager_sync_export(100) === $body, 'unacknowledged exact bytes retained');
			$this->ruse(1);
			$ack = alarmmanager_sync_receive($body, 2);
			$this->assertGreaterThan(0, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history'), 'central history imported');
			$this->assertSame(0, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_jobs'), 'reconciliation creates no processing jobs');
			$this->assertSame(0, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries'), 'reconciliation creates no delivery jobs');
			$reference_archive = alarmmanager_db_row("SELECT definition FROM plugin_alarmmanager_remote_history WHERE entity = 'delivery' ORDER BY entity_id LIMIT 1");
			$this->assertSame('CASE-1', json_decode(json_decode($reference_archive['definition'], true)['external_reference'], true)['id'], 'Signed remote history retains external reference without redispatch');
			$this->rreject(fn () => alarmmanager_sync_normalize(['external_reference' => json_encode(['id' => 'CASE-1', 'url' => 'javascript:alert(1)'])]), 'Invalid remote reference link is rejected');
			$historyCount = (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history');
			$this->assertTrue(alarmmanager_sync_receive($body, 2) === $ack, 'lost ack replay idempotent');
			$this->assertSame($historyCount, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history'), 'replay no history duplicates');
			$mirror   = alarmmanager_db_row("SELECT definition FROM plugin_alarmmanager_remote_history WHERE entity='event' LIMIT 1");
			$original = json_decode($mirror['definition'], true);
			$seed     = alarmmanager_validate_event(json_decode($original['payload'], true));
			$this->assertTrue($seed['event_id'] === json_decode($body, true)['records'][0]['data']['event_id'], 'original event id preserved');
			$this->assertSame(2, $seed['collector_id'], 'original collector retained');
			$this->ruse(2);
			$badAck           = json_decode($ack, true);
			$badAck['digest'] = str_repeat('0', 64);
			$this->rreject(fn () => alarmmanager_sync_acknowledge(json_encode($badAck)), 'wrong ack refused');
			$this->assertTrue(alarmmanager_sync_export(100) === $body, 'wrong ack keeps pending');
			alarmmanager_sync_acknowledge($ack);
			$this->assertNull(alarmmanager_sync_export(100), 'ack advances outbox cursor');
			$this->assertSame(2, count($sent), 'sync never resends successful delivery');
			$up = $this->rhost('recovered', $fail, time());
			$this->assertTrue(alarmmanager_device_core_commit($up, 1, $this->rwrite($up)), 'recovery committed');

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}

			while ($claim = alarmmanager_claim_delivery(['restapi', 'webhook'])) {
				alarmmanager_run_delivery($claim);
			}
			$this->assertSame(4, count($sent), 'recovery delivered locally');
			$newBody = alarmmanager_sync_export(100);
			$this->ruse(1);
			$newAck     = alarmmanager_sync_receive($newBody, 2);
			$finalCount = (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history');
			alarmmanager_sync_receive($body, 2);
			$this->assertSame($finalCount, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history'), 'older batch cannot rewind new history');
			$this->ruse(2);
			alarmmanager_sync_acknowledge($newAck);
			$newFail = $fail + 60;
			$ongoing = $this->rhost('raised', $newFail);
			$this->assertTrue(alarmmanager_device_core_commit($ongoing, 3, $this->rwrite($ongoing)), 'new outage after recovery');
			$this->assertFalse(alarmmanager_device_core_commit($up, 1, $this->rwrite($up)), 'stale old recovery cannot overwrite new outage');

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}

			while ($claim = alarmmanager_claim_delivery(['restapi', 'webhook'])) {
				alarmmanager_run_delivery($claim);
			}
			$ongoingBody = alarmmanager_sync_export(100);
			$this->ruse(1);
			$ongoingAck = alarmmanager_sync_receive($ongoingBody, 2);
			$latest     = alarmmanager_db_row("SELECT definition FROM plugin_alarmmanager_remote_history WHERE device_id=42 AND source='cacti_device' ORDER BY sequence DESC LIMIT 1");
			$seed       = alarmmanager_validate_event(json_decode(json_decode($latest['definition'], true)['payload'], true));
			$this->ruse(2);
			alarmmanager_sync_acknowledge($ongoingAck);
			$fail = $newFail;
			$down = $ongoing;
			// Reassign after lease cutoff; preserve an ongoing episode without requeueing its raise.
			$grantOld             = alarmmanager_device_grant(42);
			$future               = $this->rgrant(3, 'core', 2);
			$future['seed_event'] = $seed;
			$this->rreject(fn () => alarmmanager_device_grant_validate(array_diff_key($future, ['seed_event'=>1])), 'handoff seed required');
			$future = alarmmanager_device_grant_validate($future);
			$this->rreject(fn () => alarmmanager_transaction(fn () => alarmmanager_install_device_grant($future)), 'overlapping reassignment refused');
			$GLOBALS['alarmmanager_test_db']->exec('UPDATE plugin_alarmmanager_device_owners SET valid_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 900 SECOND)');
			$this->connections[1]->exec('UPDATE plugin_alarmmanager_device_owners SET valid_until=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 900 SECOND)');
			$this->assertFalse(alarmmanager_device_event_authorized($seed, 10), 'old collector lease fenced');
			$this->assertTrue(alarmmanager_device_thold_decision($this->rhost('raised', time()), 'raised')['owned'], 'expired source cannot fall back to legacy device sends');
			$this->ruse(1);
			$future               = $this->rgrant(3, 'core', 2);
			$future['seed_event'] = $seed;
			$future               = alarmmanager_device_grant_validate($future);
			alarmmanager_transaction(fn () => alarmmanager_install_device_grant($future));
			$next = alarmmanager_remote_export_configuration(3, [1, 2]);
			$this->ruse(3);
			alarmmanager_remote_provision($next);
			$this->assertSame(1, (int)db_fetch_cell_prepared('SELECT status FROM host WHERE id=42'), 'handoff restores current down state');
			$this->assertSame(0, (int)db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_jobs'), 'handoff seed creates no jobs');
			$this->assertTrue(alarmmanager_device_thold_decision($down, 'raised')['owned'], 'handoff raise remains owned without resend');
			$newUp = $this->rhost('recovered', $fail, time() + 1);
			$this->assertTrue(alarmmanager_device_core_commit($newUp, 1, $this->rwrite($newUp)), 'new collector recovery accepted');

			while ($claim = alarmmanager_claim_processing()) {
				alarmmanager_process_job($claim);
			}
			$this->assertSame(0, (int)db_fetch_cell_prepared('SELECT active FROM plugin_alarmmanager_states LIMIT 1'), 'new collector closes same episode');
			$latest = alarmmanager_db_row('SELECT payload FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1');
			$latest = json_decode($latest['payload'], true);
			$this->assertTrue($latest['episode_id'] === $seed['episode_id'] && $latest['sequence'] > $seed['sequence'], 'identity and order across collectors');
			// Native Cacti dates have second resolution. Separate outages in the same second still need new episodes.
			$this->ruse(3);
			$sameSecond = $fail + 120;
			$one        = $this->rhost('raised', $sameSecond);
			$this->assertTrue(alarmmanager_device_core_commit($one, 3, $this->rwrite($one)), 'same-second first raise');
			$oneEvent = json_decode(db_fetch_cell_prepared('SELECT payload FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1'), true);
			$oneUp    = $this->rhost('recovered', $sameSecond, $sameSecond);
			$this->assertTrue(alarmmanager_device_core_commit($oneUp, 1, $this->rwrite($oneUp)), 'same-second first recovery');
			$this->assertTrue(alarmmanager_device_core_commit($one, 3, $this->rwrite($one)), 'same-second second raise');
			$twoEvent = json_decode(db_fetch_cell_prepared('SELECT payload FROM plugin_alarmmanager_events ORDER BY id DESC LIMIT 1'), true);
			$this->assertTrue($oneEvent['event_id'] !== $twoEvent['event_id'] && $oneEvent['episode_id'] !== $twoEvent['episode_id'], 'durable counters disambiguate timestamp collisions');
			$badMode = alarmmanager_submit(['contract_version'=>1, 'mode'=>'observe', 'event'=>$twoEvent]);
			$this->assertTrue($badMode['status'] === 'failed', 'public device submission respects configured mode');
			$untrusted                                  = $twoEvent;
			$untrusted['context']['ownership_epoch']    = 999;
			$this->assertFalse(alarmmanager_device_event_authorized($untrusted), 'device ownership epoch cannot be overridden');
			// AUTO_INCREMENT allocation order is not commit order. Prefix locking must not skip a late commit.
			$this->ruse(2);
			$concurrentDir = sys_get_temp_dir() . '/alarmmanager_commit_' . bin2hex(random_bytes(6));
			mkdir($concurrentDir, 0700);
			$childFile = $concurrentDir . '/child.php';
			$ready     = $concurrentDir . '/ready';
			$childCode = '<?php require_once(' . var_export(__DIR__ . '/bootstrap.php', true) . '); $alarmmanager_test_db=alarmmanager_test_connect(); $alarmmanager_test_db->exec(' . var_export('USE `' . $databases[2] . '`', true) . "); \$alarmmanager_test_db->beginTransaction(); \$alarmmanager_test_db->exec(\"INSERT INTO plugin_alarmmanager_decisions (event_row_id,rule_id,endpoint_id,reason,created_at) VALUES (1,991,0,'commit-a',UTC_TIMESTAMP(6))\"); file_put_contents(" . var_export($ready, true) . ",'ready'); usleep(500000); \$alarmmanager_test_db->commit();";
			file_put_contents($childFile, $childCode);
			$command = [PHP_BINARY];

			$child = proc_open([...$command, $childFile], [0=>['file', '/dev/null', 'r'], 1=>['file', '/dev/null', 'w'], 2=>['file', $concurrentDir . '/child.log', 'w']], $pipes);

			for ($i = 0; $i < 100 && !is_file($ready); $i++) {
				usleep(10000);
			}
			$this->assertTrue(is_file($ready), 'concurrent source transaction staged');
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id,rule_id,endpoint_id,reason,created_at) VALUES (1,992,0,'commit-b',UTC_TIMESTAMP(6))");
			$concurrentBody = alarmmanager_sync_export(100);
			$records        = json_decode($concurrentBody, true)['records'];
			$reasons        = [];

			foreach ($records as $record) {
				if ($record['entity'] === 'decision') {
					$reasons[] = $record['data']['reason'];
				}
			}
			$this->assertTrue(in_array('commit-a', $reasons, true) && in_array('commit-b', $reasons, true), 'reverse commit order retains both history records');
			$this->assertSame(0, proc_close($child), 'concurrent source committed');

			foreach (glob($concurrentDir . '/*') as $file) {
				unlink($file);
			}
			rmdir($concurrentDir);
			// Measure confirmed transition overhead against native status writes in this disposable DB.
			$this->ruse(3);
			$timings     = [];
			$queryCounts = [];

			for ($i = 0; $i < 40; $i++) {
				$kind    = $i % 2 === 0 ? 'recovered' : 'raised';
				$status  = $kind  === 'raised' ? 1 : 3;
				$current = alarmmanager_db_row('SELECT status, UNIX_TIMESTAMP(status_fail_date) AS fail FROM host WHERE id=42');
				$sample  = $this->rhost($kind, $kind === 'raised' ? time() : (int)$current['fail'], time());
				$q       = $GLOBALS['alarmmanager_test_queries'];
				$start   = hrtime(true);

				if (!alarmmanager_device_core_commit($sample, (int)$current['status'], $this->rwrite($sample))) {
					throw new RuntimeException('measurement_transition');
				}
				$timings[]     = (hrtime(true) - $start) / 1e6;
				$queryCounts[] = $GLOBALS['alarmmanager_test_queries'] - $q;
			}
			sort($timings);
			$native = [];

			for ($i = 0; $i < 40; $i++) {
				$start = hrtime(true);
				$this->rwrite($sample)();
				$native[] = (hrtime(true) - $start) / 1e6;
			}
			$measurement = ['fixture'=>'PHP 8.3.6 / MariaDB 10.11.14 / PDO adapters; no installed poller', 'confirmed_transitions'=>40, 'median_ms'=>$timings[20], 'p95_ms'=>$timings[37], 'queries_per_transition'=>array_sum($queryCounts) / 40, 'native_status_write_mean_ms'=>array_sum($native) / 40, 'php_peak_bytes'=>memory_get_peak_usage(true), 'normal_samples'=>'Source cache fixture verifies one grant lookup per cache window and zero per-sample configuration queries.'];

			if (getenv('ALARMMANAGER_DEVICE_MEASUREMENT')) {
				file_put_contents(getenv('ALARMMANAGER_DEVICE_MEASUREMENT'), json_encode($measurement, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
			}
		} finally {
			unset($GLOBALS['remote_db_cnn_id']);

			foreach ($databases as $database) {
				$server->exec("DROP DATABASE IF EXISTS `$database`");
			}
		}
	}

	public function testNativeCactiConnectionPreservesHistoryAcrossFailures(): void {
		self::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Set ALARMMANAGER_TEST_ALLOW_CREATE=1 and a dedicated test-server DSN to run the remote lane.');
		}
		require_once dirname(__DIR__, 2) . '/setup.php';
		require_once dirname(__DIR__, 2) . '/includes/replication.php';
		require_once dirname(__DIR__, 2) . '/includes/remote.php';
		require_once dirname(__DIR__, 2) . '/includes/ingestion.php';
		require_once dirname(__DIR__, 2) . '/tests/fixtures/device_metadata_schema.php';
		$databases                       = [];
		$this->connections               = [];
		$GLOBALS['config']               = ['poller_id' => 1];
		$server                          = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $server;

		try {
			foreach ([1, 2] as $poller) {
				$database                 = 'alarmmanager_test_' . bin2hex(random_bytes(6));
				$databases[$poller]       = $database;
				$server->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4");
				$this->connections[$poller] = alarmmanager_test_connect();
				$this->connections[$poller]->exec("USE `$database`");
				$this->ruse($poller);
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings (name VARCHAR(255) PRIMARY KEY, value TEXT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE settings_user (user_id INT, name VARCHAR(255), value TEXT, PRIMARY KEY (user_id,name)) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec('CREATE TABLE plugin_config (directory VARCHAR(64) PRIMARY KEY,version VARCHAR(32),status INT) ENGINE=InnoDB');
				$GLOBALS['alarmmanager_test_db']->exec("INSERT INTO plugin_config VALUES ('alarmmanager','0.7.0',1)");
				alarmmanager_test_device_metadata_schema($GLOBALS['alarmmanager_test_db']);
				$this->assertTrue(plugin_alarmmanager_install(), 'node install');
				$nodes[$poller] = (string) $this->connections[$poller]->query('SELECT instance_uuid FROM plugin_alarmmanager_node')->fetchColumn();
			}
			$this->ruse(2);
			$this->assertSame(0, (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_alarmmanager_sync_peers'), 'No collector pairing required.');
			$this->assertTrue(alarmmanager_sync_send(), 'Heartbeat uses Cacti connection without provisioning.');
			$this->assertSame('on', $this->connections[1]->query('SELECT requires_sync FROM poller WHERE id = 2')->fetchColumn(), 'First heartbeat requests full configuration.');
			$this->connections[1]->exec("UPDATE poller SET requires_sync = '' WHERE id = 2");
			$this->connections[2]->exec("INSERT INTO settings_user VALUES (1, 'alarmmanager_replicated_configuration', '{}')");
			$this->assertTrue(alarmmanager_sync_send());
			$this->assertSame('', $this->connections[1]->query('SELECT requires_sync FROM poller WHERE id = 2')->fetchColumn(), 'Configured collectors do not requeue every cycle.');
			$this->assertSame($nodes[2], $this->connections[1]->query('SELECT instance_uuid FROM plugin_alarmmanager_sync_peers WHERE poller_id = 2')->fetchColumn());
			$this->assertNotFalse($this->connections[1]->query('SELECT last_seen FROM plugin_alarmmanager_sync_peers WHERE poller_id = 2')->fetchColumn());

			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (1, 0, 0, 'native-fixture', UTC_TIMESTAMP(6))");
			$body = alarmmanager_sync_export(100);
			$this->assertStringContainsString('native-fixture', $body);
			unset($GLOBALS['remote_db_cnn_id']);
			$this->rreject(fn () => alarmmanager_sync_send(), 'Offline main preserves pending history.');
			$this->assertSame($body, alarmmanager_sync_export(100), 'Exact pending batch survives connection loss.');
			$this->assertSame(0, (int) db_fetch_cell_prepared('SELECT acked FROM plugin_alarmmanager_sync_sender'));

			$GLOBALS['remote_db_cnn_id'] = $this->connections[1];
			$this->connections[1]->exec("UPDATE plugin_config SET status = 4 WHERE directory = 'alarmmanager'");
			$this->rreject(fn () => alarmmanager_sync_send(), 'Disabled main plugin refuses import.');
			$this->assertSame($body, alarmmanager_sync_export(100));
			$this->connections[1]->exec("UPDATE plugin_config SET status = 1 WHERE directory = 'alarmmanager'");

			// Failure after a history write rolls back main and leaves the collector cursor intact.
			$this->connections[1]->exec("CREATE TRIGGER reject_batch BEFORE INSERT ON plugin_alarmmanager_remote_history FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback'");
			$this->rreject(fn () => alarmmanager_sync_send(), 'Main transaction failure preserves pending history.');
			$this->assertSame(0, (int) $this->connections[1]->query('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history')->fetchColumn());
			$this->assertSame($body, alarmmanager_sync_export(100));
			$this->connections[1]->exec('DROP TRIGGER reject_batch');

			// Simulate main committing before the collector receives its acknowledgment.
			$ack = alarmmanager_sync_receive($body, 2, $this->connections[1]);
			$this->assertSame($body, alarmmanager_sync_export(100));
			$this->assertTrue(alarmmanager_sync_send(), 'Reconnect safely replays the committed batch.');
			$this->assertNull(alarmmanager_sync_export(100));
			$this->assertSame(1, (int) $this->connections[1]->query('SELECT COUNT(*) FROM plugin_alarmmanager_remote_history')->fetchColumn());
			$this->assertSame(0, (int) $this->connections[1]->query('SELECT COUNT(*) FROM plugin_alarmmanager_deliveries')->fetchColumn(), 'Mirroring creates no delivery jobs.');
			$this->rreject(fn () => alarmmanager_sync_acknowledge($ack), 'Stale acknowledgment cannot advance another batch.');
			$unknown              = json_decode($body, true);
			$unknown['poller_id'] = 9;
			$this->rreject(fn () => alarmmanager_sync_receive(json_encode($unknown), 9, $this->connections[1]), 'Unknown Cacti poller refused.');
			$wrong                  = json_decode($body, true);
			$wrong['receiver_uuid'] = $nodes[2];
			$this->rreject(fn () => alarmmanager_sync_receive(json_encode($wrong), 2, $this->connections[1]), 'Wrong receiver refused.');
			alarmmanager_db_write("INSERT INTO plugin_alarmmanager_decisions (event_row_id, rule_id, endpoint_id, reason, created_at) VALUES (2, 0, 0, 'receiver-replacement', UTC_TIMESTAMP(6))");
			$previous     = alarmmanager_sync_export();
			$previous_ack = alarmmanager_sync_receive($previous, 2, $this->connections[1]);
			$this->connections[1]->exec("UPDATE plugin_alarmmanager_node SET instance_uuid = '1234567890abcdef1234567890abcdef'");
			$replacement = alarmmanager_sync_export();
			$this->assertSame(json_decode($previous, true)['records'], json_decode($replacement, true)['records']);
			$this->assertSame(json_decode($previous, true)['through'], json_decode($replacement, true)['through']);
			$this->rreject(fn () => alarmmanager_sync_acknowledge($previous_ack), 'The old receiver cannot acknowledge the rebound batch.');
			$this->assertTrue(alarmmanager_sync_send(), 'A replacement receiver can acknowledge the rebound batch.');
			$this->assertNull(alarmmanager_sync_export());
		} finally {
			unset($GLOBALS['remote_db_cnn_id']);

			foreach ($databases as $database) {
				$server->exec("DROP DATABASE IF EXISTS `$database`");
			}
		}
	}

	/**
	 * Throw the label unless the action throws, mirroring the original rejection fixture.
	 */
	private function rreject(callable $action, string $label): void {
		try {
			$action();
		} catch (Throwable $error) {
			$this->assertTrue(true, $label);

			return;
		}

		$this->fail($label);
	}

	/**
	 * Switch the active poller database, configuration and route cache.
	 */
	private function ruse(int $poller): void {
		$GLOBALS['config']               = ['poller_id' => $poller];
		$GLOBALS['alarmmanager_test_db'] = $this->connections[$poller];
		$GLOBALS['remote_db_cnn_id']     = $this->connections[1] ?? null;
		unset($GLOBALS['alarmmanager_route_cache']);
	}

	/**
	 * Fixture device ownership grant.
	 */
	private function rgrant(int $poller, string $owner = 'core', int $epoch = 1): array {
		return ['device_id' => 42, 'deployment_uuid' => str_repeat('d', 32), 'poller_id' => $poller, 'epoch' => $epoch, 'owner' => $owner, 'mode' => 'centralized', 'channels' => ['email', 'script'], 'valid_from' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + 7200)];
	}

	/**
	 * Fixture Cacti host row with status timings.
	 */
	private function rhost(string $kind, int $fail, int $recover = 0): array {
		return ['id'=>42, 'hostname'=>'router.test', 'description'=>'Fixture router', 'status'=>$kind === 'raised' ? 1 : 3, 'status_fail_date'=>$fail, 'status_rec_date'=>$recover];
	}

	/**
	 * Fixture native status write against the host table.
	 */
	private function rwrite(array $host): callable {
		return static function () use ($host): bool { return db_execute_prepared('UPDATE host SET status=?, status_fail_date=FROM_UNIXTIME(?), status_rec_date=FROM_UNIXTIME(NULLIF(?, 0)), status_event_count=0 WHERE id=?', [$host['status'], $host['status_fail_date'], $host['status_rec_date'], $host['id']], false); };
	}
}
