<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\ContextChat\Migration;

use Closure;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version005005001Date20261220120000 extends SimpleMigrationStep {
	/**
	 * The queue tables are recreated under shorter names: on Oracle the
	 * auto-increment sequence derived from the table name ("<table>_SEQ")
	 * exceeds the 30 character identifier limit, so lastInsertId() fails.
	 */
	private const RENAMED_QUEUES = [
		'context_chat_action_queue' => 'cc_action_queue',
		'context_chat_content_queue' => 'cc_content_queue',
	];

	private const QUEUE_COLUMNS = [
		'context_chat_action_queue' => ['id', 'type', 'payload', 'locked_at'],
		'context_chat_content_queue' => ['id', 'item_id', 'app_id', 'provider_id', 'title', 'content', 'document_type', 'last_modified', 'users', 'locked_at'],
	];

	public function __construct(
		private IDBConnection $db,
	) {
	}

	/**
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return null|ISchemaWrapper
	 */
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$schemaChanged = false;

		if ($schema->hasTable('context_chat_action_queue') && !$schema->hasTable('cc_action_queue')) {
			$table = $schema->createTable('cc_action_queue');

			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 64,
				'unsigned' => true,
			]);
			$table->addColumn('type', Types::STRING, [
				'notnull' => true,
				'length' => 128,
			]);
			$table->addColumn('payload', Types::TEXT, [
				'notnull' => false,
			]);
			$table->addColumn('locked_at', Types::DATETIME, [
				'notnull' => false,
				'default' => null,
			]);

			$table->setPrimaryKey(['id'], 'cc_aq_id');
			$table->addIndex(['locked_at'], 'cc_aq_lock');
			$schemaChanged = true;
		}

		if ($schema->hasTable('context_chat_content_queue') && !$schema->hasTable('cc_content_queue')) {
			$table = $schema->createTable('cc_content_queue');

			$table->addColumn('id', Types::BIGINT, [
				'autoincrement' => true,
				'notnull' => true,
				'length' => 64,
				'unsigned' => true,
			]);
			$table->addColumn('item_id', Types::STRING, [
				'notnull' => true,
				'length' => 512,
			]);
			$table->addColumn('app_id', Types::STRING, [
				'notnull' => true,
				'length' => 32,
			]);
			$table->addColumn('provider_id', Types::STRING, [
				'notnull' => true,
				'length' => 63,
			]);
			$table->addColumn('title', Types::TEXT, [
				'notnull' => true,
			]);
			$table->addColumn('content', Types::TEXT, [
				'notnull' => true,
			]);
			$table->addColumn('document_type', Types::STRING, [
				'notnull' => true,
				'length' => 512,
			]);
			$table->addColumn('last_modified', Types::DATETIME, [
				'notnull' => true,
			]);
			$table->addColumn('users', Types::TEXT, [
				'notnull' => true,
			]);
			$table->addColumn('locked_at', Types::DATETIME, [
				'notnull' => false,
				'default' => null,
			]);

			$table->setPrimaryKey(['id'], 'cc_cq_id');
			$table->addUniqueIndex(['app_id', 'provider_id', 'item_id'], 'cc_cq_provider');
			$table->addIndex(['locked_at'], 'cc_cq_lock');
			$schemaChanged = true;
		}

		return $schemaChanged ? $schema : null;
	}

	/**
	 * Copies the queued rows into the new tables before dropping the old ones.
	 * A plain schema rename cannot move the Oracle auto-increment objects
	 * ("<table>_SEQ" sequence and "<table>_AI_PK" trigger), which is what this
	 * migration fixes in the first place.
	 *
	 * @param IOutput $output
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 * @param array $options
	 * @return void
	 */
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options) {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$prefix = $this->db->getPrefix();
		$platform = $schema->getDatabasePlatform();

		foreach (self::RENAMED_QUEUES as $old => $new) {
			if (!$schema->hasTable($old) || !$schema->hasTable($new)) {
				continue;
			}
			$columns = implode(', ', self::QUEUE_COLUMNS[$old]);
			// identifiers stay quoted so Oracle sees the lowercase names
			$insert = $platform->quoteIdentifier($prefix . $new);
			$select = $platform->quoteIdentifier($prefix . $old);
			// NOT EXISTS keeps the copy resumable: a retry after an
			// interrupted upgrade only inserts the rows still missing
			$this->db->executeStatement("INSERT INTO {$insert} ({$columns}) SELECT {$columns} FROM {$select} src WHERE NOT EXISTS (SELECT 1 FROM {$insert} dst WHERE dst.id = src.id)");

			if ($platform instanceof PostgreSQLPlatform) {
				// reseed the serial sequence past the ids copied verbatim
				$sequence = $this->db->executeQuery("SELECT pg_get_serial_sequence('{$prefix}{$new}', 'id')")->fetchOne();
				if (is_string($sequence) && $sequence !== '') {
					$this->db->executeStatement("SELECT setval('{$sequence}', (SELECT COALESCE(MAX(id), 1) FROM {$prefix}{$new}))");
				}
			}
		}
	}
}
