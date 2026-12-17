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
final class SchemaIdentityTest extends AlarmManagerTestCase {
	public function testUpgradePreservesRecordIdentitiesAndAllocatesNewIds(): void {
		self::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Dedicated database create opt-in required.');
		}
		self::alarmmanager_test_load('includes/schema.php');
		self::alarmmanager_test_load('includes/routing.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			$this->assertTrue(alarmmanager_schema_install());
			$db->exec('CREATE TABLE poller (id INT PRIMARY KEY, requires_sync VARCHAR(3), disabled CHAR(2))');
			alarmmanager_apply_configuration(['version' => 1,
				'endpoints'                                => [['id' => 37, 'name' => 'Preserved endpoint', 'type' => 'restapi']],
				'rules'                                    => [['id' => 53, 'name' => 'Preserved rule', 'endpoints' => [37]]]
			]);

			foreach (['endpoints', 'rules'] as $section) {
				$db->exec("ALTER TABLE plugin_alarmmanager_$section MODIFY id INT UNSIGNED NOT NULL");
			}
			$db->exec('CREATE TABLE plugin_alarmmanager_profiles (id INT PRIMARY KEY)');

			foreach (['api_clients', 'audit', 'sync_batches'] as $retired) {
				$db->exec("CREATE TABLE plugin_alarmmanager_$retired (id INT PRIMARY KEY)");
			}
			$db->exec('ALTER TABLE plugin_alarmmanager_rules ADD COLUMN profile_id INT');
			$db->exec('ALTER TABLE plugin_alarmmanager_device_owners ADD COLUMN profile_id INT');
			$db->exec('UPDATE plugin_alarmmanager_schema SET version = 6 WHERE id = 1');
			$this->assertTrue(alarmmanager_schema_install(), 'Upgrade from schema v6');
			$this->assertTrue(alarmmanager_schema_install(), 'Repeated upgrade');
			$this->assertTrue(alarmmanager_schema_ready());
			$this->assertSame(0, (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('plugin_alarmmanager_profiles', 'plugin_alarmmanager_api_clients', 'plugin_alarmmanager_audit', 'plugin_alarmmanager_sync_batches')"), 'Retired tables are dropped');
			$this->assertSame(0, (int) db_fetch_cell_prepared("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('plugin_alarmmanager_rules', 'plugin_alarmmanager_device_owners') AND COLUMN_NAME = 'profile_id'"));
			$this->assertSame('[37]', db_fetch_cell_prepared('SELECT endpoints_json FROM plugin_alarmmanager_rules WHERE id = 53'));

			foreach (['endpoints' => 37, 'rules' => 53] as $section => $id) {
				$this->assertSame($id, (int) db_fetch_cell_prepared("SELECT id FROM plugin_alarmmanager_$section"));
				$this->assertSame('auto_increment', db_fetch_cell_prepared("SELECT EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'id'", ['plugin_alarmmanager_' . $section]));
			}
			$db->exec("INSERT INTO plugin_alarmmanager_endpoints (name, type) VALUES ('Automatic endpoint', 'restapi')");
			$this->assertGreaterThan(37, (int) $db->lastInsertId());
			$db->exec("INSERT INTO plugin_alarmmanager_rules (name, priority, endpoints_json, definition) VALUES ('Automatic rule', 100, '[37]', '{}')");
			$this->assertGreaterThan(53, (int) $db->lastInsertId());
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	}

	public function testUpgradeFromV10AddsZeroTouchSyncColumnsInPlace(): void {
		self::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Dedicated database create opt-in required.');
		}
		self::alarmmanager_test_load('includes/schema.php');
		$db                              = alarmmanager_test_connect();
		$GLOBALS['alarmmanager_test_db'] = $db;
		$name                            = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");

		try {
			$this->assertTrue(alarmmanager_schema_install());
			// A pre-upgrade v10 install: file-era pairs only, no zero-touch columns.
			$db->exec("INSERT INTO plugin_alarmmanager_sync_peers (poller_id, instance_uuid, key_file) VALUES (2, 'legacy-pair-row', 'legacy.key')");
			$db->exec('ALTER TABLE plugin_alarmmanager_sync_peers DROP COLUMN pair_secret, DROP COLUMN allow_http, DROP COLUMN ca_pem');
			$db->exec('UPDATE plugin_alarmmanager_schema SET version = 10 WHERE id = 1');
			$this->assertTrue(alarmmanager_schema_install(), 'Upgrade from schema v10');
			$this->assertTrue(alarmmanager_schema_ready());

			$type = static fn (string $column): string => strtolower((string) db_fetch_cell_prepared('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', ['plugin_alarmmanager_sync_peers', $column]));
			$this->assertSame('varchar(64)', $type('pair_secret'), 're-created pair_secret');
			$this->assertTrue(in_array($type('allow_http'), ['tinyint', 'tinyint(4)'], true), 're-created allow_http');
			$this->assertSame('mediumtext', $type('ca_pem'), 're-created ca_pem');
			$row = $db->query('SELECT * FROM plugin_alarmmanager_sync_peers WHERE poller_id = 2')->fetch(PDO::FETCH_ASSOC);
			$this->assertSame('legacy-pair-row', $row['instance_uuid'], 'Unprovisioned legacy pair preserved on upgrade');
			$this->assertSame('legacy.key', $row['key_file'], 'File-era key reference preserved on upgrade');
			$this->assertNull($row['pair_secret'], 'Legacy row starts unprovisioned; the GUI enables it.');
			$this->assertSame(0, (int) $row['allow_http']);
			$db->exec("INSERT INTO plugin_alarmmanager_sync_peers (poller_id, instance_uuid, key_file) VALUES (3, 'another-pair-row', 'other.key')");
			$this->assertTrue(alarmmanager_schema_install(), 'Repeat upgrade is idempotent');
			$db->exec('CREATE TABLE settings_user (user_id INT, name VARCHAR(255), value TEXT, PRIMARY KEY (user_id, name))');
			$db->exec('DROP TABLE plugin_alarmmanager_remote_history');
			$this->assertFalse(alarmmanager_schema_ready(true));
			$this->assertTrue(alarmmanager_schema_ensure(true));
			$this->assertTrue(alarmmanager_schema_ready(true));
			$db->exec('CREATE TABLE plugin_alarmmanager_profiles (id INT PRIMARY KEY, endpoints_json TEXT)');
			$db->exec("INSERT INTO plugin_alarmmanager_profiles VALUES (1, '[42]')");
			$db->exec('UPDATE plugin_alarmmanager_schema SET version = 11');
			$this->assertFalse(alarmmanager_schema_install(), 'Profile-era routing requires explicit migration.');
			$this->assertSame(11, (int) $db->query('SELECT version FROM plugin_alarmmanager_schema')->fetchColumn());
			$this->assertSame('[42]', $db->query('SELECT endpoints_json FROM plugin_alarmmanager_profiles WHERE id = 1')->fetchColumn());
			$db->exec('DELETE FROM plugin_alarmmanager_profiles');
			$this->assertTrue(alarmmanager_schema_install(), 'An unused legacy profile table can be retired.');
			$this->assertTrue(alarmmanager_schema_ready());
		} finally {
			$db->exec("DROP DATABASE `$name`");
		}
	}
	public function testPruneOutboxPreservesUnacknowledgedRowsAndRevisionAnchors(): void {
		self::requireAlarmManagerTestDb();

		if (getenv('ALARMMANAGER_TEST_ALLOW_CREATE') !== '1') {
			$this->markTestSkipped('Disposable database creation must be enabled.');
		}
		self::alarmmanager_test_load('includes/schema.php');
		self::alarmmanager_test_load('includes/queue.php');
		$db   = $GLOBALS['alarmmanager_test_db'] = alarmmanager_test_connect();
		$name = 'alarmmanager_test_' . bin2hex(random_bytes(6));
		$db->exec("CREATE DATABASE `$name`");
		$db->exec("USE `$name`");
		$before = $GLOBALS['config'];

		try {
			$this->assertTrue(alarmmanager_schema_install());
			$db->exec("INSERT INTO plugin_alarmmanager_decisions (id,event_row_id,rule_id,endpoint_id,reason,created_at)
				VALUES (1,1,0,0,'fixture',UTC_TIMESTAMP(6)), (2,2,0,0,'fixture',UTC_TIMESTAMP(6))");
			$db->exec("INSERT INTO plugin_alarmmanager_sync_outbox (entity,entity_id,created_at)
				VALUES ('decision',1,UTC_TIMESTAMP(6)), ('decision',3,UTC_TIMESTAMP(6))");
			$db->exec('UPDATE plugin_alarmmanager_sync_sender SET acked = 3, pending_end = 4 WHERE id = 1');
			$GLOBALS['config']['poller_id'] = 3;
			alarmmanager_prune_sync_outbox();
			$this->assertSame([2, 3, 4], array_map(intval(...), $db->query('SELECT id FROM plugin_alarmmanager_sync_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
			$db->exec('UPDATE plugin_alarmmanager_sync_sender SET acked = 4, pending_end = 0 WHERE id = 1');
			alarmmanager_prune_sync_outbox();
			$this->assertSame([2, 3], array_map(intval(...), $db->query('SELECT id FROM plugin_alarmmanager_sync_outbox ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
		} finally {
			$GLOBALS['config'] = $before;
			$db->exec("DROP DATABASE `$name`");
		}
	}
}
